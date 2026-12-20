<?php

namespace App\Mcp\Tools;

use App\Models\User;
use App\Workspace\RepositoryGateway;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('Get a bounded, redacted diff for a Git range or a synchronized GitLab merge request.')]
#[IsReadOnly]
final class GetDiff extends GatewayTool
{
    protected string $name = 'get_diff';

    public function handle(Request $request): Response|ResponseFactory
    {
        return $this->respond(fn (User $user, RepositoryGateway $gateway) => $gateway->getDiff($user, (int) $request->get('repository_id'), $request->all()));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'repository_id' => $schema->integer()->required()->min(1),
            'base' => $schema->string()->nullable()->max(200),
            'head' => $schema->string()->nullable()->max(200),
            'merge_request_iid' => $schema->integer()->nullable()->min(1)->description('Use GitLab merge request refs instead of base/head.'),
            'max_files' => $schema->integer()->min(1)->max(100)->default(50),
        ];
    }
}
