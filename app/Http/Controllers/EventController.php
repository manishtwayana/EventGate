<?php

namespace App\Http\Controllers;

use App\Enums\EventStatus;
use App\Models\Event;
use App\Models\Source;
use App\Models\Workspace;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class EventController extends Controller
{
    private const PER_PAGE = 25;

    public function index(Request $request, int $workspace): Response
    {
        [$current, $workspaces] = $this->resolveWorkspace($request, $workspace);

        $filters = $request->validate([
            'source' => ['nullable', 'uuid'],
            'status' => ['nullable', Rule::enum(EventStatus::class)],
        ]);

        $sources = Source::where('workspace_id', $current['id'])
            ->orderBy('name')
            ->get(['id', 'name']);

        // The list never loads payloads, headers or raw bodies, so it stays fast
        // even when individual events are large.
        $page = Event::query()
            ->whereIn('source_id', $sources->pluck('id'))
            ->when($filters['source'] ?? null, fn ($query, $id) => $query->where('source_id', $id))
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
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
                'type'            => $this->eventType($record->payload),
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

    private function eventType(array $payload): ?string
    {
        foreach (['type', 'event', 'action'] as $key) {
            if (isset($payload[$key]) && is_string($payload[$key])) {
                return $payload[$key];
            }
        }

        return null;
    }
}
