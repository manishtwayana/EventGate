<?php

use App\Http\Controllers\Api\IngestController;
use Illuminate\Support\Facades\Route;

Route::post('/v1/ingest/{sourceUuid}', IngestController::class)
    ->whereUuid('sourceUuid')
    ->middleware('throttle:ingest')
    ->name('ingest');

?>