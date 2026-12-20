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

#[Description('Get repository details, effective review policy, role, GitLab connection metadata, AI availability, and issue/run metrics.')]
#[IsReadOnly]
final class GetRepository extends GatewayTool
{
    protected string $name = 'get_repository';

    public function handle(Request $request): Response|ResponseFactory
    {
        return $this->respond(fn (User $user, RepositoryGateway $gateway) => $gateway->getRepository($user, (int) $request->get('repository_id')));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'repository_id' => $schema->integer()->required()->min(1)->description('Repository ID from list_repositories.'),
        ];
    }
}
