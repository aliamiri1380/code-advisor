<?php

use App\Http\Middleware\AuditApiRequest;
use App\Http\Middleware\AuthenticateApiKey;
use App\Mcp\Servers\CodeAdvisorServer;
use Laravel\Mcp\Facades\Mcp;

$route = Mcp::web('/mcp', CodeAdvisorServer::class);
$route->middleware([
    AuthenticateApiKey::class,
    'throttle:mcp',
    AuditApiRequest::class,
]);
