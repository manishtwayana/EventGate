<?php

use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DestinationController;
use App\Http\Controllers\EventController;
use App\Http\Controllers\SourceController;
use Illuminate\Support\Facades\Route;

Route::inertia('/', 'welcome')->name('home');

Route::middleware(['auth'])->group(function () {
    Route::get('dashboard', DashboardController::class)->name('dashboard');
    Route::get('sources', [DashboardController::class, 'sources'])->name('sources');

    Route::prefix('workspaces/{workspace}')
        ->where(['workspace' => '[0-9]+'])
        ->group(function () {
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
