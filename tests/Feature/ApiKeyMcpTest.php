<?php

namespace Tests\Feature;

use App\Models\User;
use App\Reviews\RunReview;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Tests\Support\GitFixture;
use Tests\TestCase;

final class ApiKeyMcpTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $email): User
    {
        return User::query()->create(['name' => 'User', 'email' => $email, 'password' => 'test-password-123']);
    }

    private function sessionUser(string $email = 'owner@example.test'): User
    {
        $this->postJson('/api/session/register', ['name' => 'Owner', 'email' => $email, 'password' => 'test-password-123'])->assertCreated();
        return User::query()->where('email', $email)->firstOrFail();
    }

    private function key(User $user, string $scope = 'read'): array
    {
        $this->actingAs($user);
        $response = $this->postJson('/api/api-keys', [
            'name' => ucfirst($scope).' key', 'scope' => $scope, 'expires_at' => now()->addDays(10)->toDateString(),
        ])->assertCreated();
        return [$response->json('token'), $response->json('key.id')];
    }

    private function mcp(string $token, string $method, array $params = [], array $headers = [])
    {
        return $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params], ['X-API-Key' => $token] + $headers);
    }

    private function callTool(string $token, string $name, array $arguments = [])
    {
        return $this->mcp($token, 'tools/call', ['name' => $name, 'arguments' => $arguments]);
    }

    public function test_api_keys_are_session_managed_read_once_expiring_and_revocable(): void
    {
        $this->getJson('/api/api-keys')->assertUnauthorized();
        $owner = $this->sessionUser();
        $other = $this->user('other@example.test');
        $this->postJson('/api/api-keys', ['name' => 'No expiry', 'scope' => 'read'])->assertUnprocessable();
        $this->postJson('/api/api-keys', ['name' => 'Past', 'scope' => 'read', 'expires_at' => now()->subDay()->toDateString()])->assertUnprocessable();
        $this->postJson('/api/api-keys', ['name' => 'Bad scope', 'scope' => 'admin', 'expires_at' => now()->addDay()->toDateString()])->assertUnprocessable();
        $created = $this->postJson('/api/api-keys', ['name' => 'Agent', 'scope' => 'write', 'expires_at' => now()->addDays(5)->toDateString()])->assertCreated();
        $token = $created->json('token');
        $id = $created->json('key.id');
        $this->assertMatchesRegularExpression('/\A[1-9][0-9]*\|ca_[A-Za-z0-9]+\z/', $token);
        $this->assertSame(['read', 'write'], $created->json('key.abilities'));
        $this->assertStringContainsString('no-store', (string) $created->headers->get('Cache-Control'));
        $list = $this->getJson('/api/api-keys')->assertOk()->assertJsonCount(1)->assertJsonMissing(['token' => $token]);
        $this->assertArrayNotHasKey('token', $list->json('0'));
        $this->actingAs($other)->deleteJson("/api/api-keys/$id")->assertNotFound();
        $this->actingAs($owner);
        $this->deleteJson("/api/api-keys/$id")->assertNoContent();
        $this->getJson('/api/api-keys')->assertJsonCount(0);
        $this->getJson('/api/v1/repositories', ['X-API-Key' => $token])->assertUnauthorized();
        $expired = $owner->createToken('Expired', ['read'], now()->subMinute())->plainTextToken;
        $this->getJson('/api/v1/repositories', ['X-API-Key' => $expired])->assertUnauthorized();
    }

    public function test_api_keys_are_not_accepted_on_session_routes(): void
    {
        $owner = $this->user('sessiononly@example.test');
        $this->actingAs($owner)->postJson('/api/organizations', ['name' => 'Org'])->assertCreated();
        $token = $owner->createToken('Agent', ['read', 'write'], now()->addDay())->plainTextToken;
        auth()->forgetGuards();
        $this->app['auth']->shouldUse('web');
        $this->getJson('/api/organizations', ['X-API-Key' => $token])->assertUnauthorized();
        $this->getJson('/api/api-keys', ['Authorization' => 'Bearer '.$token])->assertUnauthorized();
    }

    public function test_headers_conflicts_query_tokens_and_expiry_are_enforced_with_audit_logs(): void
    {
        $owner = $this->sessionUser();
        $org = $this->actingAs($owner)->postJson('/api/organizations', ['name' => 'Org'])->assertCreated()->json('id');
        $repo = $this->actingAs($owner)->postJson("/api/organizations/$org/repositories", ['name' => 'Repo', 'target' => 'main'])->assertCreated()->json('id');
        [$token] = $this->key($owner);
        $this->getJson('/api/v1/repositories', ['X-API-Key' => $token])->assertOk()->assertJsonPath('repositories.0.id', $repo);
        $this->getJson('/api/v1/repositories', ['API-Key' => $token])->assertOk();
        $this->getJson('/api/v1/repositories', ['Authorization' => 'Bearer '.$token])->assertOk();
        $this->getJson('/api/v1/repositories', ['X-API-Key' => $token, 'API-Key' => $token])->assertOk();
        $this->getJson('/api/v1/repositories', ['X-API-Key' => $token, 'API-Key' => 'ca_other'])->assertUnauthorized();
        $this->getJson('/api/v1/repositories?api_key='.$token)->assertUnauthorized();
        $this->getJson('/api/v1/repositories', ['Authorization' => 'Basic abc'])->assertUnauthorized();
        $this->getJson('/api/v1/repositories')->assertUnauthorized();
        [$expired] = $this->key($owner);
        $owner->tokens()->whereKey(explode('|', $expired)[0])->update(['expires_at' => now()->subMinute()]);
        $this->getJson('/api/v1/repositories', ['X-API-Key' => $expired])->assertUnauthorized();
        $this->assertDatabaseHas('api_audit_logs', ['action' => 'api.auth', 'outcome' => 'denied']);
        $this->assertDatabaseHas('api_audit_logs', ['action' => 'api.request', 'outcome' => 'success', 'personal_access_token_id' => explode('|', $token)[0]]);
    }

    public function test_mcp_tools_are_scoped_redacted_bounded_and_scope_gated(): void
    {
        $git = GitFixture::create();
        try {
            $owner = $this->sessionUser();
            $member = $this->user('viewer@example.test');
            $outsider = $this->user('outsider@example.test');
            $org = $this->actingAs($owner)->postJson('/api/organizations', ['name' => 'Org'])->assertCreated()->json('id');
            $repo = $this->actingAs($owner)->postJson("/api/organizations/$org/repositories", ['name' => 'Repo', 'target' => 'main'])->assertCreated()->json('id');
            $this->artisan('codeadvisor:attach', ['repository' => $repo, 'path' => $git])->assertSuccessful();
            $this->actingAs($owner)->postJson("/api/organizations/$org/repositories/$repo/members", ['email' => $member->email, 'role' => 'viewer'])->assertCreated();
            $foreignOrg = $this->actingAs($outsider)->postJson('/api/organizations', ['name' => 'Other'])->assertCreated()->json('id');
            $foreignRepo = $this->actingAs($outsider)->postJson("/api/organizations/$foreignOrg/repositories", ['name' => 'Secret', 'target' => 'main'])->assertCreated()->json('id');

            [$readToken, $readId] = $this->key($owner, 'read');
            $tools = collect($this->mcp($readToken, 'tools/list')->assertOk()->json('result.tools'))->pluck('name');
            $this->assertTrue($tools->contains('read_file'));
            $this->assertFalse($tools->contains('start_review'));
            $this->assertFalse($tools->contains('update_issue'));

            $list = $this->callTool($readToken, 'list_repositories')->assertOk()->json('result.structuredContent.repositories');
            $this->assertSame([$repo], array_column($list, 'id'));
            $this->assertNotContains($foreignRepo, array_column($list, 'id'));
            $this->assertTrue($this->callTool($readToken, 'get_repository', ['repository_id' => $foreignRepo])->assertOk()->json('result.isError'));

            $file = $this->callTool($readToken, 'read_file', ['repository_id' => $repo, 'path' => 'example.env', 'ref' => 'change'])->assertOk();
            $this->assertFalse($file->json('result.isError'));
            $text = $file->json('result.structuredContent.lines.0.text');
            $this->assertStringContainsString('[redacted credential]', $text);
            $this->assertStringNotContainsString(GitFixture::FAKE_SECRET, json_encode($file->json(), JSON_THROW_ON_ERROR));
            $this->assertTrue($this->callTool($readToken, 'read_file', ['repository_id' => $repo, 'path' => '../secret'])->assertOk()->json('result.isError'));
            $this->assertTrue($this->callTool($readToken, 'read_file', ['repository_id' => $repo, 'path' => 'example.env', 'ref' => 'change', 'start_line' => 1, 'end_line' => 401])->assertOk()->json('result.isError'));

            $files = $this->callTool($readToken, 'list_files', ['repository_id' => $repo, 'limit' => 1])->assertOk()->json('result.structuredContent');
            $this->assertCount(1, $files['files']);
            $this->assertTrue($files['truncated']);
            $diff = $this->callTool($readToken, 'get_diff', ['repository_id' => $repo, 'base' => 'main', 'head' => 'change'])->assertOk()->json('result.structuredContent');
            $this->assertStringNotContainsString(GitFixture::FAKE_SECRET, json_encode($diff, JSON_THROW_ON_ERROR));
            $this->assertSame(2, $diff['total_files']);
            $symbol = $this->callTool($readToken, 'find_symbol', ['repository_id' => $repo, 'symbol' => 'Checkout'])->assertOk()->json('result.structuredContent');
            $this->assertContains('Checkout.php', $symbol['references']);
            $index = $this->callTool($readToken, 'repository_index', ['repository_id' => $repo])->assertOk()->json('result.structuredContent');
            $this->assertSame(2, $index['files']);
            $runs = $this->callTool($readToken, 'list_review_runs', ['repository_id' => $repo])->assertOk()->json('result.structuredContent');
            $this->assertSame([], $runs['runs']);

            Bus::fake([RunReview::class]);
            $this->assertSame(-32602, $this->callTool($readToken, 'start_review', ['repository_id' => $repo, 'ai' => false, 'security' => true])->assertStatus(400)->json('error.code'));
            [$writeToken, $writeId] = $this->key($owner, 'write');
            $writeTools = collect($this->mcp($writeToken, 'tools/list')->assertOk()->json('result.tools'))->pluck('name');
            $this->assertTrue($writeTools->contains('start_review'));
            $started = $this->callTool($writeToken, 'start_review', ['repository_id' => $repo, 'ai' => false, 'security' => true])->assertOk();
            $this->assertFalse($started->json('result.isError'));
            $this->assertSame('queued', $started->json('result.structuredContent.status'));
            $this->assertDatabaseHas('review_runs', ['repository_id' => $repo, 'status' => 'queued']);
            $this->assertSame($repo, (int) $this->callTool($writeToken, 'start_review', ['repository_id' => $repo, 'ai' => false, 'security' => true])->assertOk()->json('result.structuredContent.repository_id') ?? 0);

            [$viewerToken] = $this->key($member, 'write');
            $this->assertTrue($this->callTool($viewerToken, 'start_review', ['repository_id' => $repo, 'ai' => false, 'security' => true])->assertOk()->json('result.isError'));
            $this->assertTrue($this->callTool($viewerToken, 'update_issue', ['repository_id' => $repo, 'issue_id' => 1, 'action' => 'resolved', 'reason' => 'Fixed'])->assertOk()->json('result.isError'));

            $this->getJson("/api/v1/repositories/$repo/file?path=example.env&ref=change", ['X-API-Key' => $readToken])->assertOk()
                ->assertJsonPath('lines.0.text', 'GITLAB_TOKEN=[redacted credential]');
            $this->postJson("/api/v1/repositories/$repo/runs", ['ai' => false, 'security' => true], ['X-API-Key' => $readToken])->assertForbidden();
            $this->postJson("/api/v1/repositories/$repo/runs", ['ai' => false, 'security' => true], ['X-API-Key' => $viewerToken])->assertForbidden();
            $this->postJson("/api/v1/repositories/$repo/runs", ['ai' => false, 'security' => true], ['X-API-Key' => $writeToken])->assertAccepted();
            $this->getJson("/api/v1/repositories/$foreignRepo", ['X-API-Key' => $readToken])->assertNotFound();
            $this->assertDatabaseHas('api_audit_logs', ['action' => 'mcp.request', 'outcome' => 'success', 'personal_access_token_id' => $readId]);
        } finally {
            GitFixture::remove($git);
        }
    }

    public function test_mcp_rate_limit_is_configurable_per_key(): void
    {
        config(['codeadvisor.mcp_rate_limit' => 2]);
        $owner = $this->sessionUser();
        [$token] = $this->key($owner);
        $this->mcp($token, 'tools/list')->assertOk();
        $this->mcp($token, 'tools/list')->assertOk();
        $this->mcp($token, 'tools/list')->assertStatus(429);
        [$other] = $this->key($owner);
        $this->mcp($other, 'tools/list')->assertOk();
    }
}
