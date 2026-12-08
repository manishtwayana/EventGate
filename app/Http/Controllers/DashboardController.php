<?php

namespace App\Http\Controllers;

use App\Support\CurrentWorkspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    /** /dashboard: the events page of the user's current workspace. */
    public function __invoke(Request $request): RedirectResponse
    {
        return redirect()->route('workspaces.events.index', CurrentWorkspace::for($request));
    }

    /** /sources: the sources page of the user's current workspace. */
    public function sources(Request $request): RedirectResponse
    {
        return redirect()->route('workspaces.sources.index', CurrentWorkspace::for($request));
    }
}
