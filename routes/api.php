<?php

use App\Http\Controllers\ApiV1Controller;
use App\Http\Controllers\GitLabController;
use App\Http\Controllers\ManagedCliController;
use App\Http\Middleware\AuditApiRequest;
use App\Http\Middleware\AuthenticateApiKey;
use Illuminate\Support\Facades\Route;

Route::post('/gitlab/webhooks/{binding}', [GitLabController::class, 'webhook'])->whereUuid('binding')->middleware('throttle:240,1');

Route::prefix('/cli/repositories/{repository}')->whereNumber('repository')->middleware('throttle:60,1')->group(function (): void {
    Route::get('/', [ManagedCliController::class, 'binding']);
    Route::get('/results/{run}', [ManagedCliController::class, 'result'])->whereUuid('run');
    Route::get('/history', [ManagedCliController::class, 'history']);
    Route::post('/ai', [ManagedCliController::class, 'ai'])->middleware('throttle:24,1,managed-cli-ai');
    Route::post('/runs', [ManagedCliController::class, 'sync']);
});

Route::prefix('v1')->middleware([AuthenticateApiKey::class, 'throttle:mcp', AuditApiRequest::class])->group(function (): void {
    Route::get('/repositories', [ApiV1Controller::class, 'repositories']);
    Route::prefix('/repositories/{repository}')->whereNumber('repository')->group(function (): void {
        Route::get('/', [ApiV1Controller::class, 'repository']);
        Route::get('/files', [ApiV1Controller::class, 'files']);
        Route::get('/file', [ApiV1Controller::class, 'file']);
        Route::get('/diff', [ApiV1Controller::class, 'diff']);
        Route::get('/index', [ApiV1Controller::class, 'index']);
        Route::get('/symbols', [ApiV1Controller::class, 'symbols']);
        Route::get('/runs', [ApiV1Controller::class, 'runs']);
        Route::get('/runs/{run}/prior-findings', [ApiV1Controller::class, 'priorFindings'])->whereUuid('run');
        Route::get('/runs/{run}', [ApiV1Controller::class, 'run'])->whereUuid('run');
        Route::post('/runs', [ApiV1Controller::class, 'startRun']);
        Route::get('/issues', [ApiV1Controller::class, 'issues']);
        Route::get('/issues/{issue}', [ApiV1Controller::class, 'issue'])->whereNumber('issue');
        Route::patch('/issues/{issue}', [ApiV1Controller::class, 'updateIssue'])->whereNumber('issue');
        Route::get('/merge-requests', [ApiV1Controller::class, 'mergeRequests']);
        Route::get('/merge-requests/{iid}', [ApiV1Controller::class, 'mergeRequest'])->whereNumber('iid');
        Route::post('/merge-requests/{iid}/comments', [ApiV1Controller::class, 'comment'])->whereNumber('iid');
    });
});
