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

#[Description('Get earlier verified AI findings that still apply to a review run.')]
#[IsReadOnly]
final class PriorFindings extends GatewayTool
{
    protected string $name = 'prior_findings';

    public function handle(Request $request): Response|ResponseFactory
    {
        return $this->respond(fn (User $user, RepositoryGateway $gateway) => ['findings' => $gateway->priorFindings($user, (int) $request->get('repository_id'), (string) $request->get('run_id'))]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'repository_id' => $schema->integer()->required()->min(1),
            'run_id' => $schema->string()->required()->description('Review run UUID.'),
        ];
    }
}
