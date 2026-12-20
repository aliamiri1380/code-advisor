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

#[Description('List files in a repository revision at the requested Git ref (defaults to the repository target branch).')]
#[IsReadOnly]
final class ListFiles extends GatewayTool
{
    protected string $name = 'list_files';

    public function handle(Request $request): Response|ResponseFactory
    {
        return $this->respond(fn (User $user, RepositoryGateway $gateway) => $gateway->listFiles($user, (int) $request->get('repository_id'), $request->all()));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'repository_id' => $schema->integer()->required()->min(1),
            'ref' => $schema->string()->nullable()->max(200)->description('Git branch, tag, or commit; defaults to the target branch.'),
            'prefix' => $schema->string()->nullable()->max(500)->description('Optional repository-relative path prefix.'),
            'limit' => $schema->integer()->min(1)->max(500)->default(200),
            'offset' => $schema->integer()->min(0)->max(100000)->default(0),
        ];
    }
}
