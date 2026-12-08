<?php

use App\Http\Controllers\DashboardController;
use App\Http\Controllers\EventController;
use Illuminate\Support\Facades\Route;

Route::inertia('/', 'welcome')->name('home');

Route::middleware(['auth'])->group(function () {
    Route::get('dashboard', DashboardController::class)->name('dashboard');

    Route::prefix('workspaces/{workspace}')
        ->where(['workspace' => '[0-9]+'])
        ->group(function () {
            Route::get('events', [EventController::class, 'index'])->name('workspaces.events.index');
            Route::get('events/{event}', [EventController::class, 'show'])->name('workspaces.events.show');
            Route::post('events/{event}/replay', [EventController::class, 'replay'])
                ->middleware('throttle:20,1')
                ->name('workspaces.events.replay');
        });
});

require __DIR__.'/settings.php';
