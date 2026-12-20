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

#[Description('List synchronized GitLab merge requests for a repository.')]
#[IsReadOnly]
final class ListMergeRequests extends GatewayTool
{
    protected string $name = 'list_merge_requests';

    public function handle(Request $request): Response|ResponseFactory
    {
        return $this->respond(fn (User $user, RepositoryGateway $gateway) => $gateway->listMergeRequests($user, (int) $request->get('repository_id'), $request->all()));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'repository_id' => $schema->integer()->required()->min(1),
            'state' => $schema->string()->nullable()->enum(['opened', 'closed', 'merged']),
            'limit' => $schema->integer()->min(1)->max(100)->default(30),
            'offset' => $schema->integer()->min(0)->max(10000)->default(0),
        ];
    }
}
