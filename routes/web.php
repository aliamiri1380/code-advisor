<?php

use App\Http\Controllers\AiProviderController;
use App\Http\Controllers\ApiKeyController;
use App\Http\Controllers\AnalyticsController;
use App\Http\Controllers\DiscussionController;
use App\Http\Controllers\GitLabController;
use App\Http\Controllers\LandingController;
use App\Http\Controllers\ManagedCliController;
use App\Http\Controllers\MemberController;
use App\Http\Controllers\SessionController;
use App\Http\Controllers\WorkspaceController;
use Illuminate\Support\Facades\Route;
use Inertia\Middleware as InertiaMiddleware;

Route::get('/', [LandingController::class, 'show'])->middleware(InertiaMiddleware::class)->name('home');
Route::get('/robots.txt', [LandingController::class, 'robots']);
Route::get('/sitemap.xml', [LandingController::class, 'sitemap']);
Route::view('/workspace', 'workspace')->name('workspace');
Route::pattern('organization', '[0-9]+');
Route::pattern('team', '[0-9]+');
Route::pattern('repository', '[0-9]+');
Route::pattern('issue', '[0-9]+');
Route::pattern('iid', '[0-9]+');
Route::pattern('member', '[0-9]+');
Route::pattern('note', '[0-9]+');
Route::pattern('apiKey', '[0-9]+');

$members = function (): void {
    Route::get('/members', [MemberController::class, 'index']);
    Route::post('/members', [MemberController::class, 'store']);
    Route::delete('/members/{member}', [MemberController::class, 'destroy']);
};

Route::prefix('api')->group(function () use ($members): void {
    Route::get('/session', [SessionController::class, 'show']);
    Route::middleware('throttle:12,1')->prefix('session')->group(function (): void {
        Route::post('/register', [SessionController::class, 'register']);
        Route::post('/login', [SessionController::class, 'login']);
    });

    Route::middleware('auth')->group(function () use ($members): void {
        Route::post('/session/logout', [SessionController::class, 'logout']);
        Route::get('/api-keys', [ApiKeyController::class, 'index']);
        Route::post('/api-keys', [ApiKeyController::class, 'store'])->middleware('throttle:12,1');
        Route::delete('/api-keys/{apiKey}', [ApiKeyController::class, 'destroy']);
        Route::get('/organizations', [WorkspaceController::class, 'index']);
        Route::post('/organizations', [WorkspaceController::class, 'createOrganization']);
        Route::prefix('organizations/{organization}')->group(function () use ($members): void {
            $members();
            Route::get('/analytics', [AnalyticsController::class, 'show']);
            Route::patch('/settings', [WorkspaceController::class, 'updateOrganization']);
            Route::put('/ai-provider', [AiProviderController::class, 'update']);
            Route::delete('/ai-provider', [AiProviderController::class, 'destroy']);
            Route::post('/teams', [WorkspaceController::class, 'createTeam']);
            Route::patch('/teams/{team}/settings', [WorkspaceController::class, 'updateTeam']);
            Route::prefix('teams/{team}')->group($members);
            Route::post('/repositories', [WorkspaceController::class, 'createRepository']);
            Route::prefix('repositories/{repository}')->group(function () use ($members): void {
                $members();
                Route::get('/', [WorkspaceController::class, 'showRepository']);
                Route::delete('/', [WorkspaceController::class, 'deleteRepository']);
                Route::get('/analytics', [AnalyticsController::class, 'show']);
                Route::patch('/settings', [WorkspaceController::class, 'updateRepository']);
                Route::post('/runs', [WorkspaceController::class, 'startRun'])->middleware('throttle:12,1');
                Route::get('/runs/{run}/prior-findings', [WorkspaceController::class, 'priorFindings'])->whereUuid('run');
                Route::patch('/issues/{issue}', [WorkspaceController::class, 'updateIssue']);
                Route::get('/issues/{issue}', [WorkspaceController::class, 'showIssue']);
                Route::post('/gitlab', [GitLabController::class, 'connect'])->middleware('throttle:12,1,gitlab-connect');
                Route::delete('/gitlab', [GitLabController::class, 'disconnect']);
                Route::get('/merge-requests', [GitLabController::class, 'mergeRequests']);
                Route::get('/merge-requests/{iid}', [GitLabController::class, 'mergeRequest']);
                Route::patch('/merge-requests/{iid}/notes/{note}', [DiscussionController::class, 'update']);
                Route::get('/cli-tokens', [ManagedCliController::class, 'tokens']);
                Route::post('/cli-tokens', [ManagedCliController::class, 'createToken']);
                Route::delete('/cli-tokens/{token}', [ManagedCliController::class, 'revokeToken'])->whereUuid('token');
            });
        });
    });
});
