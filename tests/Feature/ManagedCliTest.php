<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class ManagedCliTest extends TestCase
{
    use RefreshDatabase;

    public function test_managed_tokens_scope_sync_and_recheck_destinations(): void
    {
        $this->postJson('/api/session/register', [
            'name' => 'CLI owner', 'email' => 'cli@example.test', 'password' => 'test-password-for-cli',
        ])->assertCreated();
        $org = $this->postJson('/api/organizations', ['name' => 'CLI'])->assertCreated()->json('id');
        $repo = $this->postJson("/api/organizations/$org/repositories", ['name' => 'Local', 'target' => 'main'])->assertCreated()->json('id');
        $url = "/api/organizations/$org/repositories/$repo";
        $token = $this->postJson("$url/cli-tokens", ['name' => 'Laptop'])->assertCreated()->json('token');
        $headers = ['Authorization' => 'Bearer '.$token];
        $api = "/api/cli/repositories/$repo";
        $this->getJson($api, $headers)->assertOk()->assertJsonPath('target', 'main');
        $this->getJson("$api/history", $headers)->assertOk()->assertJsonCount(0);
        $this->getJson('/api/cli/repositories/'.($repo + 1), $headers)->assertNotFound();
        $contextError = 'Context incomplete: The batch follow-up limit was reached before checking the legacy grant migration. '
            .'Missing evidence (model): The role assignment contract is needed to decide whether existing admins retain access after deployment. '
            .'The per-request input budget also prevented reading the requested contract range. '
            .'Missing evidence (model): The deploy order is unknown.';
        $payload = ['client_run_id' => 'f7c73e3d-a154-40da-a60f-08f806c62cea', 'snapshot' => 'commit', 'result' => [
            'base' => str_repeat('a', 40), 'head' => str_repeat('b', 40), 'stages' => ['ai' => 'partial', 'security' => 'completed'],
            'summary' => 'Local review', 'context' => ['files' => 1, 'changed' => 1, 'references' => [], 'omitted' => 0,
                'scanners' => ['credentials', 'gitleaks'],
                'scanner_status' => ['gitleaks' => ['status' => 'completed', 'findings' => 1, 'scanned' => 1, 'error' => null]],
                'changed_sent' => 1, 'changed_reviewed' => 1, 'change_batches' => 2, 'reviewed_batches' => 2, 'concluded_batches' => 1,
                'ai_requests' => 3, 'verification_requests' => 0, 'verification_pending' => 0, 'context_followups' => 1,
                'context_pending' => 2], 'errors' => ['ai' => $contextError],
            'findings' => [[
                'source' => 'security', 'rule' => 'gitlab-token', 'severity' => 'high', 'path' => 'example.env', 'line' => 1,
                'title' => 'Credential', 'description' => 'Remove this credential', 'evidence' => 'TOKEN=[redacted credential]',
            ]],
        ]];
        $id = $this->postJson("$api/runs", $payload, $headers)->assertCreated()->json('id');
        $this->postJson("$api/runs", $payload, $headers)->assertOk()->assertJsonPath('id', $id);
        $this->assertDatabaseCount('review_runs', 1);
        $this->getJson("$api/results/$id", $headers)->assertOk()->assertJsonPath('trigger', 'cli')->assertJsonPath('verified', false)
            ->assertJsonPath('result.context.reviewed_batches', 2)->assertJsonPath('result.context.context_pending', 2)
            ->assertJsonPath('result.context.concluded_batches', 1)->assertJsonPath('result.errors.ai', $contextError)
            ->assertJsonPath('result.context.scanner_status.gitleaks.status', 'completed');
        $this->getJson($url)->assertJsonCount(1, 'runs')->assertJsonPath('metrics.total', 1);
        $this->getJson("$api/history", $headers)->assertOk()->assertJsonPath('0.title', 'Credential');
        $this->patchJson("$url/settings", ['cli_allowed' => false])->assertOk();
        $this->getJson($api, $headers)->assertForbidden();
        $this->getJson("$api/results/$id", $headers)->assertForbidden();
    }
}
