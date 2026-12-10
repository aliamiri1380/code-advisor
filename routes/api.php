<?php

use App\Http\Controllers\GitLabController;
use App\Http\Controllers\ManagedCliController;
use Illuminate\Support\Facades\Route;

Route::post('/gitlab/webhooks/{binding}', [GitLabController::class, 'webhook'])->whereUuid('binding')->middleware('throttle:240,1');

Route::prefix('/cli/repositories/{repository}')->whereNumber('repository')->middleware('throttle:60,1')->group(function (): void {
    Route::get('/', [ManagedCliController::class, 'binding']);
    Route::get('/results/{run}', [ManagedCliController::class, 'result'])->whereUuid('run');
    Route::get('/history', [ManagedCliController::class, 'history']);
    Route::post('/ai', [ManagedCliController::class, 'ai'])->middleware('throttle:24,1,managed-cli-ai');
    Route::post('/runs', [ManagedCliController::class, 'sync']);
});
