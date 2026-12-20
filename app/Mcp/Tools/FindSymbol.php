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

#[Description('Find indexed declarations and references for a symbol in a repository revision.')]
#[IsReadOnly]
final class FindSymbol extends GatewayTool
{
    protected string $name = 'find_symbol';

    public function handle(Request $request): Response|ResponseFactory
    {
        return $this->respond(fn (User $user, RepositoryGateway $gateway) => $gateway->findSymbol($user, (int) $request->get('repository_id'), $request->all()));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'repository_id' => $schema->integer()->required()->min(1),
            'symbol' => $schema->string()->required()->max(128)->description('Symbol name such as a class, function, or identifier.'),
            'ref' => $schema->string()->nullable()->max(200),
            'limit' => $schema->integer()->min(1)->max(100)->default(50),
        ];
    }
}
