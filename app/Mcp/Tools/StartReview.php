<?php

namespace App\Mcp\Tools;

use App\Models\User;
use App\Workspace\RepositoryGateway;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Description('Queue a CodeAdvisor review run for a repository. Requires a read+write API key and reviewer or admin role. Returns a run ID only when dashboard delivery is enabled.')]
#[IsOpenWorld]
final class StartReview extends WriteTool
{
    protected string $name = 'start_review';

    public function handle(Request $request): Response|ResponseFactory
    {
        return $this->respond(fn (User $user, RepositoryGateway $gateway) => $gateway->startRun($user, (int) $request->get('repository_id'), $request->all()));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'repository_id' => $schema->integer()->required()->min(1),
            'head' => $schema->string()->nullable()->max(200)->description('Branch or commit to review; defaults to HEAD.'),
            'ai' => $schema->boolean()->required(),
            'security' => $schema->boolean()->required(),
        ];
    }
}
