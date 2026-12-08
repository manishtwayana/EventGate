<?php

namespace App\Http\Controllers;

use App\Enums\EventStatus;
use App\Events\EventStatusChanged;
use App\Jobs\DeliverWebhookJob;
use App\Models\DeliveryAttempt;
use App\Models\Destination;
use App\Models\Event;
use App\Models\Source;
use App\Models\Workspace;
use App\Support\PayloadSearch;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

class EventController extends Controller
{
    private const PER_PAGE = 25;

    public function index(Request $request, int $workspace): Response
    {
        [$current, $workspaces] = $this->resolveWorkspace($request, $workspace);

        $filters = $request->validate([
            'source' => ['nullable', 'uuid'],
            'status' => ['nullable', Rule::enum(EventStatus::class)],
            'q'      => ['nullable', 'string', 'max:500'],
        ]);

        $sources = Source::where('workspace_id', $current['id'])
            ->orderBy('name')
            ->get(['id', 'name']);

        // The list never loads payloads, headers or raw bodies, so it stays fast
        // even when individual events are large.
        $query = Event::query()
            ->whereIn('source_id', $sources->pluck('id'))
            ->when($filters['source'] ?? null, fn ($q, $id) => $q->where('source_id', $id))
            ->when($filters['status'] ?? null, fn ($q, $status) => $q->where('status', $status));

        if (filled($filters['q'] ?? null)) {
            try {
                PayloadSearch::apply($query, $filters['q']);
            } catch (InvalidArgumentException $e) {
                throw ValidationException::withMessages(['q' => $e->getMessage()]);
            }
        }

        $page = $query
            ->selectRaw("events.id, events.source_id, events.idempotency_key, events.status, events.received_at, coalesce(payload->>'type', payload->>'event', payload->>'action') as event_type")
            ->withCount('deliveryAttempts')
            ->orderByDesc('id')
            ->cursorPaginate(self::PER_PAGE)
            ->withQueryString();

        $sourceNames = $sources->pluck('name', 'id');

        $events = $page->getCollection()->map(fn (Event $event) => [
            'id'              => $event->id,
            'status'          => $event->status->value,
            'type'            => $event->event_type,
            'source_id'       => $event->source_id,
            'source_name'     => $sourceNames[$event->source_id] ?? 'Unknown',
            'idempotency_key' => $event->idempotency_key,
            'received_at'     => $event->received_at->toIso8601String(),
            'attempts'        => $event->delivery_attempts_count,
        ])->values();

        return Inertia::render('events/index', [
            'workspace'  => $current,
            'workspaces' => $workspaces,
            'sources'    => $sources->map(fn (Source $source) => [
                'id'   => $source->id,
                'name' => $source->name,
            ])->values(),
            'filters'    => [
                'source' => $filters['source'] ?? null,
                'status' => $filters['status'] ?? null,
                'q'      => $filters['q'] ?? null,
            ],
            'events'     => $events,
            'nextCursor' => $page->nextCursor()?->encode(),
            'prevCursor' => $page->previousCursor()?->encode(),
        ]);
    }

    public function show(Request $request, int $workspace, string $event): Response
    {
        [$current] = $this->resolveWorkspace($request, $workspace);

        $record = Event::query()
            ->whereIn('source_id', Source::where('workspace_id', $current['id'])->select('id'))
            ->with([
                'source:id,name',
                'deliveryAttempts' => fn ($query) => $query->orderBy('id'),
                'deliveryAttempts.destination:id,name,target_url',
            ])
            ->findOrFail($event);

        return Inertia::render('events/show', [
            'workspace' => $current,
            'event'     => [
                'id'              => $record->id,
                'status'          => $record->status->value,
                'type'            => $record->type(),
                'source'          => ['id' => $record->source->id, 'name' => $record->source->name],
                'idempotency_key' => $record->idempotency_key,
                'received_at'     => $record->received_at->toIso8601String(),
                'headers'         => $record->headers,
                'payload'         => $record->payload,
                'raw_body'        => $record->raw_body,
                'attempts'        => $record->deliveryAttempts->map(fn ($attempt) => [
                    'id'               => $attempt->id,
                    'attempt_number'   => $attempt->attempt_number,
                    'destination_name' => $attempt->destination?->name,
                    // Query strings can carry tokens, so only scheme, host and path are shown.
                    'destination_url'  => $attempt->destination
                        ? Str::before($attempt->destination->target_url, '?')
                        : null,
                    'status_code'      => $attempt->response_status_code,
                    'latency_ms'       => $attempt->latency_ms,
                    'error'            => $attempt->error_message,
                    'response_body'    => $attempt->response_body,
                    'attempted_at'     => $attempt->attempted_at->toIso8601String(),
                ])->values(),
            ],
        ]);
    }

    /**
     * Re-send a failed event to the destinations that never received it.
     */
    public function replay(Request $request, int $workspace, string $event): RedirectResponse
    {
        [$current] = $this->resolveWorkspace($request, $workspace);

        $record = Event::query()
            ->whereIn('source_id', Source::where('workspace_id', $current['id'])->select('id'))
            ->findOrFail($event);

        if ($record->status !== EventStatus::Failed) {
            throw ValidationException::withMessages(['replay' => 'Only failed events can be replayed.']);
        }

        // Destinations that already answered with 2xx must not receive it again
        $succeeded = DeliveryAttempt::where('event_id', $record->id)
            ->whereBetween('response_status_code', [200, 299])
            ->pluck('destination_id');

        $destinationIds = Destination::where('source_id', $record->source_id)
            ->whereNotIn('id', $succeeded)
            ->pluck('id');

        if ($destinationIds->isEmpty()) {
            throw ValidationException::withMessages(['replay' => 'This event has no destination left to deliver to.']);
        }

        // Atomic claim: when two requests race, only one can move the event out of "failed"
        $claimed = Event::whereKey($record->id)
            ->where('status', EventStatus::Failed->value)
            ->update(['status' => EventStatus::Retrying->value]);

        if ($claimed === 0) {
            throw ValidationException::withMessages(['replay' => 'This event is already being replayed.']);
        }

        foreach ($destinationIds as $destinationId) {
            // Continue the numbering, but give the replay a fresh retry budget
            $used = (int) DeliveryAttempt::where('event_id', $record->id)
                ->where('destination_id', $destinationId)
                ->max('attempt_number');

            DeliverWebhookJob::dispatch($record->id, $destinationId, 1, $used)
                ->onQueue('deliveries');
        }

        EventStatusChanged::dispatch($record->fresh());   // live update for open dashboards

        return redirect()->route('workspaces.events.show', [
            'workspace' => $current['id'],
            'event'     => $record->id,
        ]);
    }

    /**
     * Resolve the workspace through the user's own memberships. A workspace the user
     * does not belong to returns 404 (not 403), so its existence is not revealed.
     *
     * @return array{0: array{id: int, name: string}, 1: Collection}
     */
    private function resolveWorkspace(Request $request, int $workspaceId): array
    {
        $workspaces = $request->user()->workspaces()
            ->orderBy('workspaces.name')
            ->get(['workspaces.id', 'workspaces.name'])
            ->map(fn (Workspace $workspace) => [
                'id'   => $workspace->id,
                'name' => $workspace->name,
            ])
            ->values();

        $current = $workspaces->firstWhere('id', $workspaceId);

        abort_if($current === null, 404);

        return [$current, $workspaces];
    }
}
