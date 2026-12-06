<?php

use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('App.Models.User.{id}', function ($user, $id) {
    return (string) $user->id === (string) $id;
});

Broadcast::channel('workspace.{workspaceId}', function ($user, int $workspaceId) {
    return \App\Models\Workspace::whereKey($workspaceId)
        ->whereHas('members', fn ($q) => $q->where('users.id', $user->id))
        ->exists();
});
