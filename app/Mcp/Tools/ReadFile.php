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

#[Description('Read up to 400 redacted text lines from a repository file at a Git ref. Paths must be repository-relative. Secrets are redacted and binary or key files are refused.')]
#[IsReadOnly]
final class ReadFile extends GatewayTool
{
    protected string $name = 'read_file';

    public function handle(Request $request): Response|ResponseFactory
    {
        return $this->respond(fn (User $user, RepositoryGateway $gateway) => $gateway->readFile($user, (int) $request->get('repository_id'), $request->all()));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'repository_id' => $schema->integer()->required()->min(1),
            'path' => $schema->string()->required()->max(500)->description('Repository-relative path, for example src/app.php.'),
            'ref' => $schema->string()->nullable()->max(200),
            'start_line' => $schema->integer()->min(1),
            'end_line' => $schema->integer()->min(1),
        ];
    }
}
