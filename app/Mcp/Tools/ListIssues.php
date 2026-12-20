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

#[Description('List dashboard-visible issues for a repository, optionally filtered by status.')]
#[IsReadOnly]
final class ListIssues extends GatewayTool
{
    protected string $name = 'list_issues';

    public function handle(Request $request): Response|ResponseFactory
    {
        return $this->respond(fn (User $user, RepositoryGateway $gateway) => $gateway->listIssues($user, (int) $request->get('repository_id'), $request->all()));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'repository_id' => $schema->integer()->required()->min(1),
            'status' => $schema->string()->nullable()->enum(['open', 'under_investigation', 'reintroduced', 'resolved', 'dismissed', 'accepted_risk']),
            'limit' => $schema->integer()->min(1)->max(100)->default(50),
            'offset' => $schema->integer()->min(0)->max(10000)->default(0),
        ];
    }
}
