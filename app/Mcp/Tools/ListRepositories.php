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

#[Description('List repositories and organizations the API key owner can access, including role and delivery capabilities.')]
#[IsReadOnly]
final class ListRepositories extends GatewayTool
{
    protected string $name = 'list_repositories';

    public function handle(Request $request): Response|ResponseFactory
    {
        return $this->respond(fn (User $user, RepositoryGateway $gateway) => ['repositories' => $gateway->repositories($user)]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
        ];
    }
}
