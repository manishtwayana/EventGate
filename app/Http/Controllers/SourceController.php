<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ResolvesWorkspace;
use App\Models\Destination;
use App\Models\Event;
use App\Models\Source;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class SourceController extends Controller
{
    use ResolvesWorkspace;

    public function index(Request $request, int $workspace): Response
    {
        [$current] = $this->resolveWorkspace($request, $workspace);

        $sources = Source::where('workspace_id', $current['id'])
            ->withCount('destinations')
            ->orderBy('name')
            ->get()
            ->map(fn (Source $source) => [
                'id'                 => $source->id,
                'name'               => $source->name,
                'is_active'          => $source->is_active,
                'has_secret'         => $source->hasSigningSecret(),
                'ingest_url'         => $source->ingestUrl(),
                'destinations_count' => $source->destinations_count,
            ])
            ->values();

        return Inertia::render('sources/index', [
            'workspace' => $current,
            'can_manage' => $this->canManage($current),
            'sources'   => $sources,
        ]);
    }

    public function create(Request $request, int $workspace): Response
    {
        [$current] = $this->resolveWorkspace($request, $workspace);
        $this->authorizeManage($current);

        return Inertia::render('sources/create', ['workspace' => $current]);
    }

    public function store(Request $request, int $workspace): RedirectResponse
    {
        [$current] = $this->resolveWorkspace($request, $workspace);
        $this->authorizeManage($current);

        $data = $request->validate($this->rules());

        $secret = filled($data['signing_secret'] ?? null) ? $data['signing_secret'] : null;
        $header = filled($data['signature_header'] ?? null) ? $data['signature_header'] : null;

        $this->assertHeaderGoesWithSecret($secret !== null, $header);

        $source = Source::create([
            'workspace_id'     => $current['id'],
            'name'             => $data['name'],
            'signature_header' => $header,
            'signing_secret'   => $secret,
            'is_active'        => $data['is_active'],
        ]);

        return redirect()->route('workspaces.sources.show', [$current['id'], $source->id]);
    }

    public function show(Request $request, int $workspace, string $source): Response
    {
        [$current] = $this->resolveWorkspace($request, $workspace);
        $record = $this->findSource($current['id'], $source);

        // Signing secrets and header values are write-only: they are never sent to the browser.
        return Inertia::render('sources/show', [
            'workspace'    => $current,
            'can_manage'   => $this->canManage($current),
            'source'       => [
                'id'               => $record->id,
                'name'             => $record->name,
                'is_active'        => $record->is_active,
                'signature_header' => $record->signature_header,
                'has_secret'       => $record->hasSigningSecret(),
                'ingest_url'       => $record->ingestUrl(),
                'events_count'     => Event::where('source_id', $record->id)->count(),
            ],
            'destinations' => $record->destinations()
                ->orderBy('name')
                ->get()
                ->map(fn (Destination $destination) => [
                    'id'                    => $destination->id,
                    'name'                  => $destination->name,
                    'target_url'            => $destination->target_url,
                    'rate_limit_per_minute' => $destination->rate_limit_per_minute,
                    'max_retries'           => $destination->max_retries,
                    'header_names'          => array_keys($destination->custom_headers ?? []),
                ])
                ->values(),
        ]);
    }

    public function update(Request $request, int $workspace, string $source): RedirectResponse
    {
        [$current] = $this->resolveWorkspace($request, $workspace);
        $this->authorizeManage($current);
        $record = $this->findSource($current['id'], $source);

        $data = $request->validate($this->rules() + ['clear_secret' => ['sometimes', 'boolean']]);

        $changes = [
            'name'             => $data['name'],
            'signature_header' => filled($data['signature_header'] ?? null) ? $data['signature_header'] : null,
            'is_active'        => $data['is_active'],
        ];

        // A blank secret field means "keep the current secret"
        if ($request->boolean('clear_secret')) {
            $changes['signing_secret'] = null;
        } elseif (filled($data['signing_secret'] ?? null)) {
            $changes['signing_secret'] = $data['signing_secret'];
        }

        $willHaveSecret = array_key_exists('signing_secret', $changes)
            ? $changes['signing_secret'] !== null
            : $record->hasSigningSecret();

        $this->assertHeaderGoesWithSecret($willHaveSecret, $changes['signature_header']);

        $record->update($changes);

        return back();
    }

    public function destroy(Request $request, int $workspace, string $source): RedirectResponse
    {
        [$current] = $this->resolveWorkspace($request, $workspace);
        $this->authorizeManage($current);
        $record = $this->findSource($current['id'], $source);

        // Deleting a source also deletes its events and delivery history
        $request->validate(['confirm' => ['required', Rule::in([$record->name])]], [
            'confirm.in' => 'Type the source name exactly to confirm.',
        ]);

        $record->delete();

        return redirect()->route('workspaces.sources.index', $current['id']);
    }

    private function rules(): array
    {
        return [
            'name'             => ['required', 'string', 'max:100'],
            'signature_header' => ['nullable', 'string', 'max:100', 'regex:/^[A-Za-z0-9-]+$/'],
            'signing_secret'   => ['nullable', 'string', 'min:8', 'max:255'],
            'is_active'        => ['required', 'boolean'],
        ];
    }

    private function assertHeaderGoesWithSecret(bool $hasSecret, ?string $header): void
    {
        if ($hasSecret && $header === null) {
            throw ValidationException::withMessages([
                'signature_header' => 'Name the header that carries the signature, for example X-Hub-Signature-256.',
            ]);
        }
    }
}
