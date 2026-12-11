<?php

namespace Tests\Feature;

use App\Models\User;
use App\Network\PublicDns;
use App\Reviews\ProviderRegistry;
use App\Reviews\RunReview;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\Support\GitFixture;
use Tests\TestCase;

final class AiProviderTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_workspace_admins_can_manage_a_workspace_key_and_no_response_discloses_it(): void
    {
        $owner = $this->user('owner');
        $member = $this->user('repository-admin');
        $outsider = $this->user('outsider');
        $this->actingAs($owner);
        $organization = $this->postJson('/api/organizations', ['name' => 'Checkout'])->assertCreated()->json('id');
        $root = "/api/organizations/$organization";
        $repository = $this->postJson("$root/repositories", ['name' => 'API', 'target' => 'main'])->assertCreated()->json('id');
        $repo = "$root/repositories/$repository";
        $key = 'sk-project-fixture-only';
        $settings = ['provider' => 'openai', 'model' => 'gpt-4.1-mini', 'api_key' => $key];

        $this->putJson("$root/ai-provider", ['provider' => 'other', 'model' => "model\nname", 'api_key' => "key\r\nother"])
            ->assertUnprocessable()->assertJsonValidationErrors(['provider', 'model', 'api_key']);
        $this->putJson("$root/ai-provider", $settings)->assertOk()->assertExactJson(['provider' => 'openai', 'model' => 'gpt-4.1-mini']);
        $stored = DB::table('organizations')->where('id', $organization)->value('ai_api_key');
        $this->assertStringNotContainsString($key, $stored);
        $this->assertSame($key, Crypt::decryptString($stored));
        $this->getJson('/api/organizations')->assertOk()->assertJsonPath('0.ai_provider', 'openai')->assertDontSee($key, false)->assertDontSee($stored, false);
        $this->getJson($repo)->assertOk()->assertJsonPath('ai_available', true)->assertDontSee($key, false)->assertDontSee($stored, false);

        $this->postJson("$repo/members", ['email' => $member->email, 'role' => 'admin'])->assertSuccessful();
        $this->actingAs($member)->getJson($repo)->assertOk()->assertDontSee($key, false);
        $this->putJson("$root/ai-provider", $settings)->assertForbidden();
        $this->deleteJson("$root/ai-provider")->assertForbidden();
        $this->actingAs($outsider)->putJson("$root/ai-provider", $settings)->assertNotFound();
        $this->deleteJson("$root/ai-provider")->assertNotFound();
        $this->assertSame($stored, DB::table('organizations')->where('id', $organization)->value('ai_api_key'));
        $otherOrg = $this->postJson('/api/organizations', ['name' => 'Another workspace'])->assertCreated()->json('id');
        $otherRepo = $this->postJson("/api/organizations/$otherOrg/repositories", ['name' => 'API', 'target' => 'main'])->assertCreated()->json('id');
        $this->getJson("/api/organizations/$otherOrg/repositories/$otherRepo")->assertOk()->assertJsonPath('ai_available', false)->assertDontSee($key, false);
    }

    public function test_workspace_reviews_use_the_saved_compatible_endpoint_and_recheck_its_addresses(): void
    {
        $this->actingAs($this->user('owner'));
        $org = $this->postJson('/api/organizations', ['name' => 'Checkout'])->assertCreated()->json('id');
        $root = "/api/organizations/$org";
        $repository = $this->postJson("$root/repositories", ['name' => 'API', 'target' => 'main'])->assertCreated()->json('id');
        $this->mock(PublicDns::class)->shouldReceive('addresses')->with('models.example.test')
            ->andReturn(['93.184.215.14'], ['93.184.215.14', '2606:4700::1111'], ['93.184.215.14'], ['10.0.0.5']);

        $key = 'fixture-gateway-key';
        $baseUrl = 'https://models.example.test:8443/openai/v1';
        $this->putJson("$root/ai-provider", [
            'provider' => 'openai', 'model' => 'vendor/review-model', 'api_key' => $key,
            'base_url' => 'HTTPS://MODELS.example.test:8443/openai/v1/',
        ])->assertOk()->assertJsonPath('base_url', $baseUrl)->assertDontSee($key, false);
        $this->getJson('/api/organizations')->assertOk()->assertJsonPath('0.ai_base_url', $baseUrl)->assertDontSee($key, false);

        $requests = [];
        $handler = HandlerStack::create(new MockHandler([new Response(200, [], json_encode([
            'choices' => [['finish_reason' => 'stop', 'message' => ['content' => '{"summary":"Review from gateway","findings":[]}']]],
            'usage' => ['prompt_tokens' => 26, 'completion_tokens' => 10],
        ], JSON_THROW_ON_ERROR)), new Response(429, [], $key)]));
        $handler->push(Middleware::history($requests));
        $this->app->instance(ProviderRegistry::class, new ProviderRegistry(new Client(['handler' => $handler])));

        $token = $this->postJson("$root/repositories/$repository/cli-tokens", ['name' => 'CLI'])->assertCreated()->json('token');
        $auth = ['Authorization' => 'Bearer '.$token];
        $context = ['changed' => [['path' => 'Checkout.php', 'diff' => '+return 0;']], 'references' => [], 'file_count' => 1];
        $this->postJson("/api/cli/repositories/$repository/ai", $context, $auth)->assertOk()->assertJsonPath('summary', 'Review from gateway');
        $this->postJson("/api/cli/repositories/$repository/ai", $context, $auth)->assertStatus(502)
            ->assertSee('HTTP 429')->assertDontSee($key, false);
        $this->postJson("/api/cli/repositories/$repository/ai", $context, $auth)->assertStatus(502)->assertDontSee($key, false);
        $this->assertCount(2, $requests);
        $request = $requests[0]['request'];
        $this->assertSame($baseUrl.'/chat/completions', (string) $request->getUri());
        $this->assertSame('Bearer '.$key, $request->getHeaderLine('Authorization'));
        $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('vendor/review-model', $body['model']);
        $this->assertSame(2000, $body['max_tokens']);
        $this->assertFalse($requests[0]['options']['allow_redirects']);
        $this->assertTrue($requests[0]['options']['verify']);
        $this->assertSame('', $requests[0]['options']['curl'][CURLOPT_PROXY]);
        $this->assertSame(['models.example.test:8443:93.184.215.14,[2606:4700::1111]'], $requests[0]['options']['curl'][CURLOPT_RESOLVE]);
    }

    public function test_custom_base_urls_require_a_public_https_hostname_and_are_cleared_on_removal(): void
    {
        $this->actingAs($this->user('owner'));
        $org = $this->postJson('/api/organizations', ['name' => 'Checkout'])->assertCreated()->json('id');
        $url = "/api/organizations/$org/ai-provider";
        $settings = ['provider' => 'openai', 'model' => 'review-model', 'api_key' => 'fixture-key'];
        $dns = $this->mock(PublicDns::class);
        $dns->shouldReceive('addresses')->with('models.example.test')->andReturn(['93.184.215.14']);
        $dns->shouldReceive('addresses')->with('private.example.test')->andReturn(['93.184.215.14', 'fd00::5']);

        foreach (['http://models.example.test', 'https://localhost/v1', 'https://127.0.0.1/v1',
            'https://user@models.example.test/v1', 'https://models.example.test/v1?key=secret',
            'https://models.example.test/v1#fragment', 'private.example.test'] as $baseUrl) {
            $this->putJson($url, $settings + ['base_url' => $baseUrl])->assertUnprocessable()->assertInvalid('base_url');
        }
        $this->putJson($url, $settings + ['base_url' => 'models.example.test'])->assertOk()
            ->assertJsonPath('base_url', 'https://models.example.test/v1');
        $this->putJson($url, ['provider' => 'anthropic', 'base_url' => 'models.example.test'] + $settings)
            ->assertUnprocessable()->assertInvalid('base_url');
        $this->deleteJson($url)->assertNoContent();
        $this->assertDatabaseHas('organizations', ['id' => $org, 'ai_base_url' => null, 'ai_api_key' => null]);
    }

    public function test_queued_reviews_and_managed_cli_use_only_the_current_permitted_workspace_key(): void
    {
        config(['codeadvisor.ai' => ['base_url' => 'https://api.openai.com/v1', 'model' => 'operator-model', 'key' => 'operator-key']]);
        $this->actingAs($this->user('owner'));
        $org = $this->postJson('/api/organizations', ['name' => 'Checkout'])->assertCreated()->json('id');
        $root = "/api/organizations/$org";
        $repository = $this->postJson("$root/repositories", ['name' => 'API', 'target' => 'main'])->assertCreated()->json('id');
        $repo = "$root/repositories/$repository";
        $this->getJson($repo)->assertOk()->assertJsonPath('ai_available', false);

        $anthropicReview = json_encode(['summary' => 'Review from Claude', 'findings' => []], JSON_THROW_ON_ERROR);
        $claude = new Response(200, [], json_encode([
            'type' => 'message', 'role' => 'assistant', 'model' => 'claude-haiku-4-5-20251001', 'stop_reason' => 'end_turn',
            'content' => [['type' => 'text', 'text' => $anthropicReview]], 'usage' => ['input_tokens' => 24, 'output_tokens' => 8],
        ], JSON_THROW_ON_ERROR));
        $openAi = new Response(200, [], json_encode([
            'choices' => [['finish_reason' => 'stop', 'message' => ['content' => '{"summary":"Review from OpenAI","findings":[]}']]],
            'usage' => ['prompt_tokens' => 26, 'completion_tokens' => 10],
        ], JSON_THROW_ON_ERROR));
        $lookup = ['context_request' => ['path' => 'receipt.php', 'start_line' => 3, 'end_line' => 3], 'notes' => [[
            'path' => 'Checkout.php', 'line' => 2, 'evidence' => 'return 0;', 'note' => 'Check where the total is printed.',
        ]], 'summary' => 'Need the caller.', 'findings' => []];
        $ask = new Response(200, [], json_encode(['stop_reason' => 'end_turn', 'content' => [
            ['type' => 'text', 'text' => json_encode($lookup, JSON_THROW_ON_ERROR)],
        ]], JSON_THROW_ON_ERROR));
        $requests = [];
        $handler = HandlerStack::create(new MockHandler([$openAi, $ask, $claude, $claude, $ask, new Response(401, [], 'sk-ant-rotated-fixture')]));
        $handler->push(Middleware::history($requests));
        $registry = new ProviderRegistry(new Client(['handler' => $handler]));
        $this->app->instance(ProviderRegistry::class, $registry);

        $git = GitFixture::create();
        try {
            $this->artisan('codeadvisor:attach', ['repository' => $repository, 'path' => $git])->assertSuccessful();
            Bus::fake([RunReview::class]);
            $queue = fn () => $this->postJson("$repo/runs", ['ai' => true, 'security' => true])->assertAccepted()->json('id');
            $run = fn ($id) => Bus::dispatched(RunReview::class, fn (RunReview $job) => $job->runId === $id)->sole()->handle($registry);

            $this->putJson("$root/ai-provider", ['provider' => 'openai', 'model' => 'gpt-4.1-mini', 'api_key' => 'sk-openai-fixture'])->assertOk();
            $run($queue());
            $this->getJson($repo)->assertOk()->assertJsonPath('runs.0.result.summary', 'Review from OpenAI')
                ->assertJsonPath('runs.0.result.usage.input_tokens', 26)->assertDontSee('sk-openai-fixture', false);
            $request = $requests[0]['request'];
            $this->assertSame('https://api.openai.com/v1/chat/completions', (string) $request->getUri());
            $this->assertSame('Bearer sk-openai-fixture', $request->getHeaderLine('Authorization'));
            $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame(2000, $body['max_completion_tokens']);
            $this->assertArrayNotHasKey('temperature', $body);
            $this->assertStringContainsString('context_request', $body['messages'][0]['content']);

            $queued = $queue();
            $this->putJson("$root/ai-provider", ['provider' => 'anthropic', 'model' => 'claude-haiku-4-5', 'api_key' => 'sk-ant-rotated-fixture'])->assertOk();
            $run($queued);
            $this->getJson($repo)->assertOk()->assertJsonPath('runs.0.result.summary', 'Review from Claude')
                ->assertJsonPath('runs.0.result.context.context_followups', 1)
                ->assertJsonPath('runs.0.result.usage.output_tokens', 8)->assertDontSee('sk-ant-rotated-fixture', false);
            $request = $requests[1]['request'];
            $this->assertSame('https://api.anthropic.com/v1/messages', (string) $request->getUri());
            $this->assertSame('sk-ant-rotated-fixture', $request->getHeaderLine('x-api-key'));
            $this->assertSame('', $request->getHeaderLine('Authorization'));
            $this->assertSame('2026-10-21', $request->getHeaderLine('anthropic-version'));
            $this->assertFalse($requests[1]['options']['allow_redirects']);
            $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame('claude-haiku-4-5', $body['model']);
            $this->assertSame(2000, $body['max_tokens']);
            $this->assertSame('json_schema', $body['output_config']['format']['type']);
            $schema = $body['output_config']['format']['schema']['properties'];
            $this->assertArrayHasKey('from_path', $schema['context_request']['properties']);
            $this->assertContains('base', $schema['context_request']['properties']['snapshot']['enum']);
            $this->assertContains('base', $schema['notes']['items']['properties']['snapshot']['enum']);
            $this->assertStringContainsString('Checkout.php', $body['messages'][0]['content']);
            $this->assertStringNotContainsString(GitFixture::FAKE_SECRET, $body['messages'][0]['content']);
            $followup = json_decode((string) $requests[2]['request']->getBody(), true, flags: JSON_THROW_ON_ERROR);
            $followup = json_decode($followup['messages'][0]['content'], true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame(['path' => 'receipt.php', 'start_line' => 3, 'text' => 'echo (new Checkout())->total();'], $followup['references'][0]);
            $this->assertSame($lookup['notes'], $followup['evidence_notes']);

            $token = $this->postJson("$repo/cli-tokens", ['name' => 'CLI'])->assertCreated()->json('token');
            $cli = "/api/cli/repositories/$repository";
            $auth = ['Authorization' => 'Bearer '.$token];
            $context = ['changed' => [['path' => 'Checkout.php', 'diff' => '+return 0;']], 'references' => [], 'file_count' => 1];
            $this->getJson($cli, $auth)->assertOk()->assertJsonPath('ai_available', true);
            $this->postJson("$cli/ai", $context, $auth)->assertOk()->assertJsonPath('summary', 'Review from Claude')->assertDontSee('sk-ant-rotated-fixture', false);
            $legacy = json_decode((string) $requests[3]['request']->getBody(), true, flags: JSON_THROW_ON_ERROR);
            $this->assertArrayNotHasKey('context_request', $legacy['output_config']['format']['schema']['properties']);
            $baseNote = ['path' => 'Checkout.php', 'line' => 2, 'evidence' => 'return 20;', 'note' => 'Check the prior total.', 'snapshot' => 'base'];
            $verification = ['review_pass' => 'verify', 'can_request_context' => true, 'evidence_notes' => [...$lookup['notes'], $baseNote],
                'references' => [['path' => 'receipt.php', 'start_line' => 4, 'text' => str_repeat("\n    print \$total;\n", 300)],
                    ['path' => 'Checkout.php', 'start_line' => 2, 'text' => 'return 20;', 'snapshot' => 'base']],
                'candidates' => [['path' => 'Checkout.php', 'line' => 2, 'title' => 'Receipt total', 'description' => 'The caller prints zero.',
                    'severity' => 'medium', 'evidence' => 'return 0;']]] + $context;
            $this->postJson("$cli/ai", ['review_pass' => 'discover'] + $verification, $auth)->assertUnprocessable();
            $this->postJson("$cli/ai", $verification, $auth)->assertOk()->assertJsonPath('context_request', $lookup['context_request'])
                ->assertJsonPath('notes', $lookup['notes'])->assertDontSee('sk-ant-rotated-fixture', false);
            $verificationBody = json_decode((string) $requests[4]['request']->getBody(), true, flags: JSON_THROW_ON_ERROR);
            $this->assertStringContainsString('Independently check', $verificationBody['system']);
            $this->assertStringContainsString('context_request', $verificationBody['system']);
            $verificationContext = json_decode($verificationBody['messages'][0]['content'], true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame($verification['references'], $verificationContext['references']);
            $this->assertSame($verification['candidates'], $verificationContext['candidates']);
            $this->assertSame($verification['evidence_notes'], $verificationContext['evidence_notes']);
            $this->postJson("$cli/ai", $context, $auth)->assertStatus(502)->assertSee('HTTP 401')->assertDontSee('sk-ant-rotated-fixture', false);

            $this->travel(1)->minutes();
            $this->patchJson("$root/settings", ['allowed_profiles' => ['restricted']])->assertOk();
            $this->getJson($repo)->assertOk()->assertJsonPath('ai_available', false);
            $this->postJson("$cli/ai", $context, $auth)->assertConflict();
            $this->patchJson("$root/settings", ['allowed_profiles' => null])->assertOk();

            $queued = $queue();
            $this->deleteJson("$root/ai-provider")->assertNoContent();
            $run($queued);
            $this->getJson($repo)->assertOk()->assertJsonPath('ai_available', false)
                ->assertJsonPath('runs.0.result.stages.ai', 'unavailable')->assertJsonPath('runs.0.result.stages.security', 'completed');
            $this->assertDatabaseHas('organizations', ['id' => $org, 'ai_api_key' => null]);
            $this->assertCount(6, $requests);
        } finally {
            GitFixture::remove($git);
        }
    }

    private function user(string $name): User
    {
        return User::query()->create(['name' => $name, 'email' => "$name@example.test", 'password' => 'fixture-password']);
    }
}
