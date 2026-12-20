<?php

namespace App\Http\Middleware;

use App\Models\ApiAuditLog;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

final class AuthenticateApiKey
{
    public function handle(Request $request, Closure $next): Response
    {
        foreach (['api_key', 'api-key', 'access_token', 'token'] as $parameter) {
            if ($request->query->has($parameter)) {
                return $this->deny($request, 401, 'API keys must be sent in a request header, not the query string.', 'query_token');
            }
        }

        $values = [];
        foreach (['X-API-Key', 'API-Key'] as $header) {
            $value = $request->headers->get($header);
            if (is_string($value) && trim($value) !== '') {
                $values[] = trim($value);
            }
        }
        $authorization = $request->headers->get('Authorization');
        if (is_string($authorization) && trim($authorization) !== '') {
            if (preg_match('/\ABearer[ \t]+(\S+)\z/i', trim($authorization), $match)) {
                $values[] = $match[1];
            } else {
                return $this->deny($request, 401, 'Unsupported authorization scheme.', 'invalid_authorization');
            }
        }
        $values = array_values(array_unique($values));
        if ($values === []) {
            return $this->deny($request, 401, 'A CodeAdvisor API key is required.', 'missing_key');
        }
        if (count($values) > 1) {
            return $this->deny($request, 401, 'Conflicting API credentials were provided.', 'conflicting_keys');
        }
        if (strlen($values[0]) > 300 || ! preg_match('/\A(?:[1-9][0-9]*\|)?ca_[A-Za-z0-9]+\z/', $values[0])) {
            return $this->deny($request, 401, 'The API key is invalid or expired.', 'invalid_key');
        }

        $token = PersonalAccessToken::findToken($values[0]);
        if (! $token || ! $token->tokenable instanceof User) {
            return $this->deny($request, 401, 'The API key is invalid or expired.', 'invalid_key');
        }
        if ($token->expires_at !== null && $token->expires_at->isPast()) {
            return $this->deny($request, 401, 'The API key is invalid or expired.', 'expired_key', $token);
        }
        if (! $token->can('read')) {
            return $this->deny($request, 403, 'This API key does not have read access.', 'missing_ability', $token);
        }

        $user = $token->tokenable->withAccessToken($token);
        Auth::guard('sanctum')->setUser($user);
        Auth::shouldUse('sanctum');
        $request->attributes->set('api_token', $token);
        $request->setUserResolver(fn () => $user);
        $token->forceFill(['last_used_at' => now()])->saveQuietly();

        return $next($request);
    }

    private function deny(Request $request, int $status, string $message, string $reason, ?PersonalAccessToken $token = null): Response
    {
        ApiAuditLog::record(
            $token?->tokenable instanceof User ? (int) $token->tokenable_id : null,
            $token?->id,
            'api.auth',
            'denied',
            $status,
            null,
            ['reason' => $reason],
        );

        return response()->json(['message' => $message], $status);
    }
}
