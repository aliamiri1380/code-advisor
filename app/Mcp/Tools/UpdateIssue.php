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

#[Description('Update an issue lifecycle state (acknowledge, open, resolved, dismissed, accepted_risk, under_investigation). Requires a read+write API key and reviewer or admin role; resolved/dismissed/accepted_risk need a reason.')]
#[IsOpenWorld]
final class UpdateIssue extends WriteTool
{
    protected string $name = 'update_issue';

    public function handle(Request $request): Response|ResponseFactory
    {
        return $this->respond(fn (User $user, RepositoryGateway $gateway) => $gateway->updateIssue($user, (int) $request->get('repository_id'), (int) $request->get('issue_id'), $request->all()));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'repository_id' => $schema->integer()->required()->min(1),
            'issue_id' => $schema->integer()->required()->min(1),
            'action' => $schema->string()->required()->enum(['acknowledge', 'open', 'resolved', 'dismissed', 'accepted_risk', 'under_investigation']),
            'reason' => $schema->string()->nullable()->max(500)->description('Required for resolved, dismissed, and accepted_risk.'),
        ];
    }
}
