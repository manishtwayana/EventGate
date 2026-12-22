<?php

use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DestinationController;
use App\Http\Controllers\EventController;
use App\Http\Controllers\InvitationController;
use App\Http\Controllers\MemberController;
use App\Http\Controllers\SourceController;
use App\Http\Controllers\WorkspaceController;
use Illuminate\Support\Facades\Route;

Route::inertia('/', 'welcome')->name('home');

// Invitation links work for guests too: they are sent on to log in or register
Route::get('invitations/{token}', [InvitationController::class, 'show'])
    ->whereAlphaNumeric('token')
    ->middleware('throttle:30,1')
    ->name('invitations.show');

Route::middleware(['auth'])->group(function () {
    Route::get('dashboard', DashboardController::class)->name('dashboard');
    Route::get('sources', [DashboardController::class, 'sources'])->name('sources');

    Route::post('invitations/{token}/accept', [InvitationController::class, 'accept'])
        ->whereAlphaNumeric('token')
        ->middleware('throttle:30,1')
        ->name('invitations.accept');

    Route::get('workspaces/create', [WorkspaceController::class, 'create'])->name('workspaces.create');
    Route::post('workspaces', [WorkspaceController::class, 'store'])->name('workspaces.store');

    Route::prefix('workspaces/{workspace}')
        ->where(['workspace' => '[0-9]+'])
        ->group(function () {
            Route::get('settings', [WorkspaceController::class, 'settings'])->name('workspaces.settings');
            Route::put('/', [WorkspaceController::class, 'update'])->name('workspaces.update');
            Route::delete('/', [WorkspaceController::class, 'destroy'])->name('workspaces.destroy');
            Route::post('leave', [WorkspaceController::class, 'leave'])->name('workspaces.leave');

            Route::put('members/{user}', [MemberController::class, 'update'])
                ->whereNumber('user')
                ->name('workspaces.members.update');
            Route::delete('members/{user}', [MemberController::class, 'destroy'])
                ->whereNumber('user')
                ->name('workspaces.members.destroy');

            Route::post('invitations', [InvitationController::class, 'store'])->name('workspaces.invitations.store');
            Route::delete('invitations/{invitation}', [InvitationController::class, 'destroy'])
                ->whereAlphaNumeric('invitation')
                ->name('workspaces.invitations.destroy');

            Route::get('events', [EventController::class, 'index'])->name('workspaces.events.index');
            Route::get('events/{event}', [EventController::class, 'show'])->name('workspaces.events.show');
            Route::post('events/{event}/replay', [EventController::class, 'replay'])
                ->middleware('throttle:20,1')
                ->name('workspaces.events.replay');

            Route::get('sources', [SourceController::class, 'index'])->name('workspaces.sources.index');
            Route::get('sources/create', [SourceController::class, 'create'])->name('workspaces.sources.create');
            Route::post('sources', [SourceController::class, 'store'])->name('workspaces.sources.store');
            Route::get('sources/{source}', [SourceController::class, 'show'])->whereUuid('source')->name('workspaces.sources.show');
            Route::put('sources/{source}', [SourceController::class, 'update'])->whereUuid('source')->name('workspaces.sources.update');
            Route::delete('sources/{source}', [SourceController::class, 'destroy'])->whereUuid('source')->name('workspaces.sources.destroy');

            Route::post('sources/{source}/destinations', [DestinationController::class, 'store'])
                ->whereUuid('source')
                ->name('workspaces.destinations.store');
            Route::put('sources/{source}/destinations/{destination}', [DestinationController::class, 'update'])
                ->whereUuid(['source', 'destination'])
                ->name('workspaces.destinations.update');
            Route::delete('sources/{source}/destinations/{destination}', [DestinationController::class, 'destroy'])
                ->whereUuid(['source', 'destination'])
                ->name('workspaces.destinations.destroy');
        });
});

require __DIR__.'/settings.php';
