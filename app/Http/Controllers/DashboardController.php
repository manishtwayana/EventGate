<?php

namespace App\Http\Controllers;

use App\Models\Workspace;
use App\Models\WorkspaceInvitation;
use App\Support\CurrentWorkspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    /**
     * /dashboard: the events page of the user's current workspace. This is also where people
     * land after logging in or registering, so a pending invitation is accepted here.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $joined = $this->acceptPendingInvitation($request);

        return redirect()->route(
            'workspaces.events.index',
            $joined ?? CurrentWorkspace::for($request)
        );
    }

    /** /sources: the sources page of the user's current workspace. */
    public function sources(Request $request): RedirectResponse
    {
        return redirect()->route('workspaces.sources.index', CurrentWorkspace::for($request));
    }

    private function acceptPendingInvitation(Request $request): ?Workspace
    {
        // pull() forgets the token whether or not it is still valid
        $token = $request->session()->pull('pending_invitation');

        $workspace = WorkspaceInvitation::findValid($token)?->acceptFor($request->user());

        if ($workspace !== null) {
            CurrentWorkspace::remember($request, $workspace->id);
        }

        return $workspace;
    }
}
