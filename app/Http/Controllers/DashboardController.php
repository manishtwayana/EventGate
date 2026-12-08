<?php

namespace App\Http\Controllers;

use App\Models\Workspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class DashboardController extends Controller
{
    /**
     * Send the user to their first workspace, creating a default one on first visit.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $user = $request->user();

        $workspace = $user->workspaces()->orderBy('workspaces.id')->first();

        if ($workspace === null) {
            // The Workspace model adds the owner as a member automatically.
            $workspace = Workspace::create([
                'name'     => 'My workspace',
                'slug'     => 'workspace-' . Str::lower(Str::random(8)),
                'owner_id' => $user->id,
            ]);
        }

        return redirect()->route('workspaces.events.index', $workspace);
    }
}
