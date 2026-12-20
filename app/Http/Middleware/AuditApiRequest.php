<?php

namespace App\Http\Middleware;

use App\Models\ApiAuditLog;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

final class AuditApiRequest
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $token = $request->attributes->get('api_token');
        $token = $token instanceof PersonalAccessToken ? $token : $request->user()?->currentAccessToken();
        $user = $request->user();
        $status = $response->getStatusCode();
        $metadata = ['http_method' => $request->method()];
        foreach ($request->route()?->parameters() ?? [] as $key => $value) {
            if (in_array($key, ['repository', 'iid', 'run', 'issue'], true) && (is_int($value) || ctype_digit((string) $value))) {
                $metadata[$key] = (int) $value;
            }
        }
        if ($request->is('mcp')) {
            $body = json_decode((string) $request->getContent(), true);
            if (is_array($body)) {
                if (is_string($body['method'] ?? null)) {
                    $metadata['mcp_method'] = mb_substr($body['method'], 0, 60);
                }
                $tool = $body['params']['name'] ?? null;
                if (is_string($tool)) {
                    $metadata['tool'] = mb_substr($tool, 0, 80);
                }
                $repository = $body['params']['arguments']['repository_id'] ?? null;
                if (is_int($repository) || (is_string($repository) && ctype_digit($repository))) {
                    $metadata['repository_id'] = (int) $repository;
                }
            }
        }
        $repositoryId = $metadata['repository_id'] ?? (isset($metadata['repository']) ? (int) $metadata['repository'] : null);
        $action = $request->is('mcp') ? 'mcp.request' : 'api.request';
        $outcome = $status < 400 ? 'success' : ($status < 500 ? 'denied' : 'error');

        try {
            ApiAuditLog::record(
                $user instanceof User ? (int) $user->id : null,
                $token instanceof PersonalAccessToken ? (int) $token->id : null,
                $action,
                $outcome,
                $status,
                $repositoryId,
                $metadata,
            );
        } catch (\Throwable) {
            // Audit logging must never break an otherwise valid response.
        }

        return $response;
    }
}
