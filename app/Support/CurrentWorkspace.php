<?php

namespace App\Support;

use App\Models\Workspace;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Remembers which workspace the user last opened, so shortcuts such as /dashboard
 * and /sources land in the workspace they were just working in.
 */
final class CurrentWorkspace
{
    private const SESSION_KEY = 'current_workspace';

    public static function remember(Request $request, int $workspaceId): void
    {
        $request->session()->put(self::SESSION_KEY, $workspaceId);
    }

    /**
     * The last opened workspace (if the user is still a member), otherwise their first one.
     * A user without any workspace gets a default one on first use.
     */
    public static function for(Request $request): Workspace
    {
        $user = $request->user();
        $remembered = $request->session()->get(self::SESSION_KEY);

        $workspace = $remembered
            ? $user->workspaces()->where('workspaces.id', $remembered)->first()
            : null;

        $workspace ??= $user->workspaces()->orderBy('workspaces.id')->first();

        // The Workspace model adds the owner as a member automatically.
        return $workspace ?? Workspace::create([
            'name'     => 'My workspace',
            'slug'     => 'workspace-' . Str::lower(Str::random(8)),
            'owner_id' => $user->id,
        ]);
    }
}
