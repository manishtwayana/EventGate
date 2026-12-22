<?php

namespace App\Http\Controllers;

use App\Enums\WorkspaceRole;
use App\Http\Controllers\Concerns\ResolvesWorkspace;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceInvitation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class WorkspaceController extends Controller
{
    use ResolvesWorkspace;

    public function create(): Response
    {
        return Inertia::render('workspaces/create');
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:100']]);

        // The Workspace model adds the creator as its owner member.
        $workspace = Workspace::create([
            'name'     => $data['name'],
            'slug'     => Str::slug($data['name']) . '-' . Str::lower(Str::random(6)),
            'owner_id' => $request->user()->id,
        ]);

        \App\Support\CurrentWorkspace::remember($request, $workspace->id);

        return redirect()->route('workspaces.sources.index', $workspace);
    }

    /** The "Members" tab: workspace name, members, invitations and leaving or deleting. */
    public function settings(Request $request, int $workspace): Response
    {
        [$current] = $this->resolveWorkspace($request, $workspace);

        $viewer = WorkspaceRole::from($current['role']);
        $viewerId = $request->user()->id;
        $record = Workspace::findOrFail($current['id']);

        $members = $record->members()
            ->orderBy('users.name')
            ->get(['users.id', 'users.name', 'users.email'])
            ->map(function (User $member) use ($viewer, $viewerId) {
                $role = WorkspaceRole::from($member->pivot->role);
                $isYou = $member->id === $viewerId;

                return [
                    'id'              => $member->id,
                    'name'            => $member->name,
                    'email'           => $member->email,
                    'role'            => $role->value,
                    'is_you'          => $isYou,
                    // only owners change roles, and never an owner's
                    'can_change_role' => $viewer === WorkspaceRole::Owner && $role !== WorkspaceRole::Owner,
                    // owners remove anyone but themselves; admins remove plain members
                    'can_remove'      => ! $isYou
                        && $role !== WorkspaceRole::Owner
                        && ($viewer === WorkspaceRole::Owner
                            || ($viewer === WorkspaceRole::Admin && $role === WorkspaceRole::Member)),
                ];
            })
            ->values();

        $invitations = $viewer->canManageMembers()
            ? $record->invitations()
                ->whereNull('accepted_at')
                ->where('expires_at', '>', now())
                ->with('inviter:id,name')
                ->orderBy('created_at')
                ->get()
                ->map(fn (WorkspaceInvitation $invitation) => [
                    'id'         => $invitation->id,
                    'email'      => $invitation->email,
                    'role'       => $invitation->role,
                    'expires_at' => $invitation->expires_at->toIso8601String(),
                    'invited_by' => $invitation->inviter?->name,
                ])
                ->values()
            : collect();

        return Inertia::render('workspaces/settings', [
            'workspace'          => $current,
            'members'            => $members,
            'invitations'        => $invitations,
            'permissions'        => [
                'manage_members'  => $viewer->canManageMembers(),
                'owner'           => $viewer === WorkspaceRole::Owner,
                'leave'           => $viewer !== WorkspaceRole::Owner,
                'invitable_roles' => match ($viewer) {
                    WorkspaceRole::Owner  => ['admin', 'member'],
                    WorkspaceRole::Admin  => ['member'],
                    default               => [],
                },
            ],
            // flashed by InvitationController::store and shown exactly once
            'new_invitation_url' => $request->session()->get('invitation_url'),
        ]);
    }

    public function update(Request $request, int $workspace): RedirectResponse
    {
        [$current] = $this->resolveWorkspace($request, $workspace);
        $this->authorizeOwner($current);

        $data = $request->validate(['name' => ['required', 'string', 'max:100']]);

        Workspace::findOrFail($current['id'])->update(['name' => $data['name']]);

        return back();
    }

    public function destroy(Request $request, int $workspace): RedirectResponse
    {
        [$current] = $this->resolveWorkspace($request, $workspace);
        $this->authorizeOwner($current);

        // Deleting a workspace removes its sources, events, destinations and invitations
        $request->validate(['confirm' => ['required', Rule::in([$current['name']])]], [
            'confirm.in' => 'Type the workspace name exactly to confirm.',
        ]);

        Workspace::findOrFail($current['id'])->delete();

        $request->session()->forget('current_workspace');

        return redirect()->route('dashboard');
    }

    public function leave(Request $request, int $workspace): RedirectResponse
    {
        [$current] = $this->resolveWorkspace($request, $workspace);

        abort_if(
            WorkspaceRole::from($current['role']) === WorkspaceRole::Owner,
            403,
            'The owner cannot leave the workspace. Delete it instead.'
        );

        Workspace::findOrFail($current['id'])->members()->detach($request->user()->id);

        $request->session()->forget('current_workspace');

        return redirect()->route('dashboard');
    }

    private function authorizeOwner(array $workspace): void
    {
        abort_unless(WorkspaceRole::from($workspace['role']) === WorkspaceRole::Owner, 403, 'Only the owner can do this.');
    }
}
