<?php

namespace App\Http\Controllers;

use App\Enums\WorkspaceRole;
use App\Http\Controllers\Concerns\ResolvesWorkspace;
use App\Models\Workspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class MemberController extends Controller
{
    use ResolvesWorkspace;

    /** Change a member's role. Owners only, and never an owner's role. */
    public function update(Request $request, int $workspace, int $user): RedirectResponse
    {
        [$current] = $this->resolveWorkspace($request, $workspace);

        abort_unless(WorkspaceRole::from($current['role']) === WorkspaceRole::Owner, 403, 'Only the owner can change roles.');

        $data = $request->validate(['role' => ['required', Rule::in(['admin', 'member'])]]);

        $membership = $this->membership($current['id'], $user);

        abort_if($membership->role === WorkspaceRole::Owner->value, 403, "The owner's role cannot be changed.");

        Workspace::findOrFail($current['id'])->members()->updateExistingPivot($user, ['role' => $data['role']]);

        return back();
    }

    /** Remove a member. Owners remove anyone else; admins remove plain members. */
    public function destroy(Request $request, int $workspace, int $user): RedirectResponse
    {
        [$current] = $this->resolveWorkspace($request, $workspace);

        $viewer = WorkspaceRole::from($current['role']);
        abort_unless($viewer->canManageMembers(), 403, 'Only owners and admins can remove members.');

        $membership = $this->membership($current['id'], $user);
        $target = WorkspaceRole::from($membership->role);

        abort_if($user === $request->user()->id, 403, 'Use "Leave workspace" to remove yourself.');
        abort_if($target === WorkspaceRole::Owner, 403, 'The owner cannot be removed.');
        abort_if($viewer === WorkspaceRole::Admin && $target !== WorkspaceRole::Member, 403, 'Admins can only remove members.');

        Workspace::findOrFail($current['id'])->members()->detach($user);

        return back();
    }

    private function membership(int $workspaceId, int $userId): object
    {
        $membership = DB::table('workspace_user')
            ->where('workspace_id', $workspaceId)
            ->where('user_id', $userId)
            ->first();

        abort_if($membership === null, 404);

        return $membership;
    }
}
