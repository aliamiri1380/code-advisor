<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

final class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        RateLimiter::for('mcp', function (Request $request): Limit {
            $token = $request->attributes->get('api_token');
            $key = $token?->id ? 'token:'.$token->id : 'ip:'.$request->ip();
            $limit = max(1, min(10000, (int) config('codeadvisor.mcp_rate_limit', 200)));

            return Limit::perMinute($limit)->by($key);
        });
    }
}
