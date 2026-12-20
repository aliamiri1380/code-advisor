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

#[Description('Post a redacted comment to an open GitLab merge request using the repository server-side comment credential. Requires a read+write API key, reviewer or admin role, and GitLab delivery enabled by policy.')]
#[IsOpenWorld]
final class PostMergeRequestComment extends WriteTool
{
    protected string $name = 'post_merge_request_comment';

    public function handle(Request $request): Response|ResponseFactory
    {
        return $this->respond(fn (User $user, RepositoryGateway $gateway) => $gateway->postMergeRequestComment($user, (int) $request->get('repository_id'), (int) $request->get('iid'), $request->all()));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'repository_id' => $schema->integer()->required()->min(1),
            'iid' => $schema->integer()->required()->min(1),
            'body' => $schema->string()->required()->max(4000)->description('Plain-text comment; secrets are redacted.'),
        ];
    }
}
