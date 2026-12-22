<?php

namespace App\Http\Controllers;

use App\Enums\WorkspaceRole;
use App\Http\Controllers\Concerns\ResolvesWorkspace;
use App\Models\User;
use App\Models\WorkspaceInvitation;
use App\Support\CurrentWorkspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class InvitationController extends Controller
{
    use ResolvesWorkspace;

    private const MAX_PENDING = 50;

    /** Create an invitation link. Owners invite admins or members; admins invite members. */
    public function store(Request $request, int $workspace): RedirectResponse
    {
        [$current] = $this->resolveWorkspace($request, $workspace);

        $viewer = WorkspaceRole::from($current['role']);
        abort_unless($viewer->canManageMembers(), 403, 'Only owners and admins can invite people.');

        $data = $request->validate([
            'email' => ['required', 'email:rfc', 'max:255'],
            'role'  => ['required', Rule::in($viewer === WorkspaceRole::Owner ? ['admin', 'member'] : ['member'])],
        ]);

        $email = strtolower($data['email']);

        $alreadyMember = User::query()
            ->whereRaw('lower(email) = ?', [$email])
            ->whereHas('workspaces', fn ($query) => $query->where('workspaces.id', $current['id']))
            ->exists();

        if ($alreadyMember) {
            throw ValidationException::withMessages(['email' => 'That person is already a member of this workspace.']);
        }

        $open = WorkspaceInvitation::where('workspace_id', $current['id'])
            ->whereNull('accepted_at')
            ->where('expires_at', '>', now());

        // inviting the same address again replaces the earlier link
        (clone $open)->whereRaw('lower(email) = ?', [$email])->delete();

        if ((clone $open)->count() >= self::MAX_PENDING) {
            throw ValidationException::withMessages([
                'email' => 'Too many open invitations. Revoke some before sending more.',
            ]);
        }

        [, $token] = WorkspaceInvitation::issue(
            \App\Models\Workspace::findOrFail($current['id']),
            $email,
            WorkspaceRole::from($data['role']),
            $request->user(),
        );

        // The link exists only in this flash message: the database keeps just its hash
        return redirect()
            ->route('workspaces.settings', $current['id'])
            ->with('invitation_url', route('invitations.show', $token));
    }

    public function destroy(Request $request, int $workspace, string $invitation): RedirectResponse
    {
        [$current] = $this->resolveWorkspace($request, $workspace);

        abort_unless(WorkspaceRole::from($current['role'])->canManageMembers(), 403, 'Only owners and admins can revoke invitations.');

        WorkspaceInvitation::where('workspace_id', $current['id'])->findOrFail($invitation)->delete();

        return back();
    }

    /** The page behind an invitation link. Guests are sent on to log in or register. */
    public function show(Request $request, string $token): Response
    {
        $invitation = WorkspaceInvitation::findValid($token);

        // One answer for unknown, expired and used links, so nothing is revealed about them
        if ($invitation === null) {
            return Inertia::render('auth/invitation', ['status' => 'invalid']);
        }

        $user = $request->user();

        if ($user === null) {
            // Logging in or registering ends at /dashboard, which accepts this invitation
            $request->session()->put('pending_invitation', $token);
        }

        $workspace = $invitation->workspace;
        $isMember = $user !== null
            && $user->workspaces()->where('workspaces.id', $workspace->id)->exists();

        return Inertia::render('auth/invitation', [
            'status'        => $isMember ? 'member' : 'valid',
            'workspace'     => $workspace->name,
            'workspace_id'  => $isMember ? $workspace->id : null,
            'role'          => $invitation->role,
            'token'         => $token,
            'authenticated' => $user !== null,
            'can_register'  => config('gateway.registration') !== 'closed',
        ]);
    }

    public function accept(Request $request, string $token): RedirectResponse
    {
        $workspace = WorkspaceInvitation::findValid($token)?->acceptFor($request->user());

        abort_if($workspace === null, 404);

        CurrentWorkspace::remember($request, $workspace->id);
        $request->session()->forget('pending_invitation');

        return redirect()->route('workspaces.events.index', $workspace);
    }
}
