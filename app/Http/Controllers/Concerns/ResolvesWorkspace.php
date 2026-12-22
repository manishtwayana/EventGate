<?php

namespace App\Http\Controllers\Concerns;

use App\Enums\WorkspaceRole;
use App\Models\Source;
use App\Models\Workspace;
use App\Support\CurrentWorkspace;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

trait ResolvesWorkspace
{
    /**
     * Resolve the workspace through the user's own memberships. A workspace the user
     * does not belong to returns 404 (not 403), so its existence is not revealed.
     * The returned workspace carries the user's role in it.
     *
     * @return array{0: array{id: int, name: string, role: string}, 1: Collection}
     */
    private function resolveWorkspace(Request $request, int $workspaceId): array
    {
        $workspaces = $request->user()->workspaces()
            ->orderBy('workspaces.name')
            ->get(['workspaces.id', 'workspaces.name'])
            ->map(fn (Workspace $workspace) => [
                'id'   => $workspace->id,
                'name' => $workspace->name,
                'role' => $workspace->pivot->role,
            ])
            ->values();

        $current = $workspaces->firstWhere('id', $workspaceId);

        abort_if($current === null, 404);

        CurrentWorkspace::remember($request, $workspaceId);

        return [$current, $workspaces];
    }

    /** A source of this workspace, or 404 (also for sources of other workspaces). */
    private function findSource(int $workspaceId, string $sourceId): Source
    {
        return Source::where('workspace_id', $workspaceId)->findOrFail($sourceId);
    }

    /** Members of the workspace who may not edit sources and destinations get a 403. */
    private function authorizeManage(array $workspace): void
    {
        abort_unless($this->canManage($workspace), 403, 'Only workspace owners and admins can do this.');
    }

    private function canManage(array $workspace): bool
    {
        return WorkspaceRole::from($workspace['role'])->canManageSources();
    }
}
