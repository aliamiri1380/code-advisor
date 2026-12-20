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

#[Description('Get a synchronized GitLab merge request with its review runs, findings metrics, and non-bot discussion notes.')]
#[IsReadOnly]
final class GetMergeRequest extends GatewayTool
{
    protected string $name = 'get_merge_request';

    public function handle(Request $request): Response|ResponseFactory
    {
        return $this->respond(fn (User $user, RepositoryGateway $gateway) => $gateway->getMergeRequest($user, (int) $request->get('repository_id'), (int) $request->get('iid')));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'repository_id' => $schema->integer()->required()->min(1),
            'iid' => $schema->integer()->required()->min(1)->description('GitLab merge request IID.'),
        ];
    }
}
