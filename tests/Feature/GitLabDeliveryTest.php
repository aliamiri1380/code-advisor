<?php

namespace Tests\Feature;

use App\GitLab\PublishReview;
use App\Models\Repository;
use App\Models\ReviewRun;
use App\Models\User;
use App\Network\PublicDns;
use App\Reviews\ProviderRegistry;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;
use RuntimeException;
use Tests\Support\GitFixture;
use Tests\TestCase;

final class GitLabDeliveryTest extends TestCase
{
    use RefreshDatabase;

    public function test_stage_policy_history_and_all_destination_combinations(): void
    {
        $path = GitFixture::create();
        try {
            $base = GitFixture::git($path, 'rev-parse', 'main');
            $head = GitFixture::git($path, 'rev-parse', 'HEAD');
            $writes = [];
            $failing = false;
            $inflightPolicyChange = null;
            $remoteHeads = [];
            $posted = [];
            $writeThenFail = false;
            $origins = ['https://gitlab.com', 'https://gitlab.example.test'];
            $this->mock(PublicDns::class)->shouldReceive('addresses')->andReturn(['93.184.215.14']);
            config(['codeadvisor.allow_shared_ai' => true]);
            config(['codeadvisor.ai_profiles' => ['review' => [
                'key' => 'model-key', 'base_url' => 'https://model.example.test/v1', 'model' => 'fixture-reviewer',
            ]]]);
            $contexts = [];
            $missingContext = false;
            $model = new Client(['handler' => function (RequestInterface $request) use (&$contexts, &$missingContext) {
                $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
                $contexts[] = json_decode($body['messages'][1]['content'], true, flags: JSON_THROW_ON_ERROR);
                $content = json_encode($missingContext ? ['summary' => 'Need the contract.', 'findings' => [],
                    'context_request' => ['path' => 'missing-contract.php']] : ['summary' => 'AI: full receipt regression', 'findings' => [[
                    'path' => 'Checkout.php', 'line' => 2, 'title' => 'Receipt always uses zero', 'description' => 'The unchanged receipt calls total(), which now returns zero.',
                    'severity' => 'high', 'evidence' => 'return 0;',
                ]]], JSON_THROW_ON_ERROR);

                return Create::promiseFor(new Response(200, [], json_encode(['choices' => [['message' => ['content' => $content]]]], JSON_THROW_ON_ERROR)));
            }]);
            $this->app->instance(ProviderRegistry::class, new ProviderRegistry($model));
            Http::preventStrayRequests();
            Http::fake(function (Request $request) use ($base, $head, &$writes, &$failing, &$inflightPolicyChange, &$remoteHeads, &$posted, &$writeThenFail) {
                $route = parse_url($request->url(), PHP_URL_PATH);
                $host = parse_url($request->url(), PHP_URL_HOST);
                $project = '/api/v4/projects/42';
                if ($route === $project) {
                    return Http::response(['id' => 42, 'path_with_namespace' => 'teams/'.($host === 'gitlab.com' ? 'frontend' : 'backend'), 'default_branch' => 'main']);
                }
                if ($route === '/api/v4/user') {
                    return Http::response(['id' => 91]);
                }
                if ($route === "$project/merge_requests") {
                    return Http::response([]);
                }
                if ($route === "$project/members/all/17") {
                    return Http::response(['access_level' => 30]);
                }
                preg_match('~^'.$project.'/merge_requests/(\d+)(.*)$~', $route, $parts);
                $iid = (int) ($parts[1] ?? 0);

                return match ([$request->method(), $parts[2] ?? '']) {
                    ['GET', ''] => Http::response([
                        'iid' => $iid, 'title' => 'Checkout update', 'state' => 'opened', 'target_branch' => 'main', 'labels' => [],
                        'diff_refs' => ['base_sha' => $base, 'start_sha' => $base, 'head_sha' => $remoteHeads[$iid] ?? $head],
                    ]),
                    ['GET', '/discussions'] => Http::response([['id' => 'receipt', 'notes' => [[
                        'id' => 52, 'body' => 'Use the full checkout total in receipt.php.', 'author' => ['id' => 17, 'name' => 'Reviewer'],
                        'position' => ['new_path' => 'Checkout.php', 'new_line' => 2],
                    ]]], ...($posted[$iid] ?? [])]),
                    ['GET', '/diffs'] => (function () use (&$inflightPolicyChange) {
                        if ($inflightPolicyChange) {
                            $inflightPolicyChange();
                        }

                        return Http::response([
                            ['old_path' => 'Checkout.php', 'new_path' => 'Checkout.php', 'diff' => "@@ -2 +2 @@\n-old\n+new\n"],
                            ['old_path' => 'example.env', 'new_path' => 'example.env', 'diff' => "@@ -0,0 +1 @@\n+redacted\n"],
                        ]);
                    })(),
                    ['POST', '/discussions'] => (function () use ($request, $iid, $base, &$writes, &$failing, &$posted, &$writeThenFail, &$remoteHeads) {
                        $writes[] = $request->data();
                        if ($writeThenFail) {
                            $writeThenFail = false;
                            $posted[$iid][] = ['id' => 'saved', 'notes' => [['id' => 7000, 'author' => ['id' => 91], 'body' => $request['body']]]];

                            return Http::response([], 502);
                        }
                        if ($iid === 123) {
                            $remoteHeads[$iid] = $base;
                        }

                        return Http::response(['id' => 'publication'], $failing ? 403 : 201);
                    })(),
                    default => Http::response(['error' => $route], 404),
                };
            });
            $this->actingAs(User::query()->create(['name' => 'Owner', 'email' => 'delivery@example.test', 'password' => 'delivery-test-password']));
            $org = $this->postJson('/api/organizations', ['name' => 'Product'])->assertCreated()->json('id');
            $root = "/api/organizations/$org";
            $this->patchJson("$root/settings", ['ai_profile' => 'review', 'allowed_profiles' => ['review'], 'locked_fields' => ['ai_profile']])->assertOk();
            foreach (['Frontend', 'Backend'] as $index => $name) {
                $team = $this->postJson("$root/teams", ['name' => $name])->assertCreated()->json('id');
                $repo = $this->postJson("$root/repositories", ['name' => $name, 'target' => 'main', 'team_id' => $team])->assertCreated()->json('id');
                $url = "$root/repositories/$repo";
                $this->patchJson("$root/teams/$team/settings", $index ? ['automatic_ai' => false, 'scanners' => ['transport']] : ['automatic_security' => false])->assertOk();
                $binding = $this->postJson("$url/gitlab", [
                    'origin' => $origins[$index], 'project_id' => 42, 'read_token' => 'fixture-read', 'write_token' => 'fixture-write',
                ])->assertCreated()->json();
                $this->artisan('codeadvisor:attach', ['repository' => $repo, 'path' => $path])->assertSuccessful();
                $this->getJson($url)->assertOk()->assertJsonPath('policy.sources.automatic_'.($index ? 'ai' : 'security'), 'team')
                    ->assertJsonPath('policy.sources.ai_profile', 'organization');
                $projects[] = [$url, $repo, $binding];
            }
            [[$url, $repo, $binding], [$backendUrl, $backend, $backendBinding]] = $projects;
            $token = $this->postJson("$url/cli-tokens", ['name' => 'CLI'])->assertCreated()->json('token');
            $auth = ['Authorization' => 'Bearer '.$token];
            $this->patchJson("$url/settings", ['gitlab' => true, 'gitlab_security' => false])->assertOk();
            $this->deliver($binding, 10, $head);
            $this->deliver($backendBinding, 10, $head);
            $this->getJson("$backendUrl/merge-requests/10")->assertOk()
                ->assertJsonPath('runs.0.result.stages.ai', 'skipped')->assertJsonPath('runs.0.result.context.scanners', ['transport']);
            $this->getJson("$url/merge-requests/10")->assertOk()->assertJsonPath('runs.0.result.stages.security', 'skipped');
            $this->assertCount(2, $writes);
            $this->assertArrayNotHasKey('position', $writes[0]);
            $this->assertStringContainsString('Full diff read for 2/2 changed files · 1/1 batches returned a final review', $writes[0]['body']);
            $this->assertStringContainsString('Receipt always uses zero', $writes[1]['body']);
            $this->assertSame(2, $writes[1]['position']['new_line']);
            $id = $this->getJson($url)->json('issues.0.id');
            $this->patchJson("$url/issues/$id", ['action' => 'acknowledge', 'reason' => 'Cleanup agreed by the checkout team.'])->assertOk();
            $note = $this->getJson("$url/merge-requests/10")->json('notes.0.id');
            $this->patchJson("$url/merge-requests/10/notes/$note", ['decision' => 'The approved receipt contract uses the full total.', 'issue_id' => $id])->assertOk();
            $this->patchJson("$url/settings", ['gitlab_inline' => false])->assertOk();
            $this->deliver($binding, 11, $head);
            $this->assertCount(3, $writes);
            $this->assertArrayNotHasKey('position', $writes[2]);
            $this->assertStringNotContainsString('Security:', $writes[2]['body']);
            $this->assertSame('verify', $contexts[1]['review_pass']);
            $this->assertSame('discover', $contexts[2]['review_pass']);
            $this->assertContains('receipt.php', array_column($contexts[2]['references'], 'path'));
            $memory = json_encode($contexts[2]['history'], JSON_THROW_ON_ERROR);
            $this->assertStringContainsString('Receipt always uses zero', $memory);
            $this->assertStringContainsString('Use the full checkout total in receipt.php.', $memory);
            $this->assertStringContainsString('Cleanup agreed by the checkout team.', $memory);
            $this->assertStringContainsString('The approved receipt contract uses the full total.', $memory);
            $review = $this->getJson("$url/merge-requests/11")->assertOk()->json('runs.0.result');
            $this->assertSame($id, $review['findings'][0]['issue_id']);
            $this->assertLessThanOrEqual(12000, $review['context']['tokens_upper_bound']);

            for ($bits = 0; $bits < 8; $bits++) {
                $dashboard = (bool) ($bits & 1);
                $gitlab = (bool) ($bits & 2);
                $cli = (bool) ($bits & 4);
                $iid = 100 + $bits;
                $this->patchJson("$url/settings", compact('dashboard', 'gitlab', 'cli'))->assertOk();
                $before = count($writes);
                $this->deliver($binding, $iid, $head);
                $run = ReviewRun::query()->where('repository_id', $repo)->latest('id')->firstOrFail();
                $this->getJson("$url/merge-requests/$iid")->assertOk()->assertJsonCount((int) $dashboard, 'runs');
                $this->getJson("/api/cli/repositories/$repo/results/{$run->id}", $auth)->assertStatus($cli ? 200 : 404);
                $this->assertSame($gitlab ? 'published' : 'skipped', $run->gitlab_status);
                $this->assertCount($before + (int) $gitlab, $writes);
            }

            $failing = true;
            $this->deliver($binding, 120, $head);
            $this->getJson("$url/merge-requests/120")->assertOk()->assertJsonPath('runs.0.gitlab_status', 'failed')->assertJsonPath('runs.0.status', 'completed');
            $this->getJson("$url/analytics")->assertOk()->assertJsonPath('counts.total', 1)->assertJsonPath('counts.known', 1);

            $this->patchJson("$url/settings", ['gitlab_inline' => true])->assertOk();
            $failing = false;
            $before = count($writes);
            $inflightPolicyChange = function () use ($repo): void {
                $record = Repository::query()->findOrFail($repo);
                $record->update(['settings' => array_replace($record->settings, ['gitlab' => false])]);
            };
            $this->deliver($binding, 121, $head);
            $this->getJson("$url/merge-requests/121")->assertOk()->assertJsonPath('runs.0.gitlab_status', 'skipped');
            $this->assertCount($before, $writes);

            $inflightPolicyChange = null;
            $this->patchJson("$url/settings", ['gitlab' => true])->assertOk();
            Bus::fake([PublishReview::class]);
            $this->deliver($binding, 122, $head);
            $runId = $this->getJson("$url/merge-requests/122")->assertOk()->assertJsonPath('runs.0.gitlab_status', 'pending')->json('runs.0.id');
            $job = new PublishReview($runId);
            $writeThenFail = true;
            try {
                $job->handle();
                $this->fail('The transient GitLab error should cause the queued publication to retry.');
            } catch (RuntimeException) {
                $this->assertDatabaseHas('review_runs', ['id' => $runId, 'gitlab_status' => 'pending']);
            }
            $job->handle();
            $job->handle();
            $this->assertCount($before + 2, $writes);
            $this->assertArrayNotHasKey('position', $writes[$before]);
            $this->assertSame(2, $writes[$before + 1]['position']['new_line']);
            $this->getJson("$url/merge-requests/122")->assertOk()->assertJsonPath('runs.0.gitlab_status', 'published');

            $this->deliver($binding, 123, $head);
            $runId = $this->getJson("$url/merge-requests/123")->assertOk()->json('runs.0.id');
            (new PublishReview($runId))->handle();
            $this->assertCount($before + 3, $writes);
            $this->assertArrayNotHasKey('position', $writes[$before + 2]);
            $this->getJson("$url/merge-requests/123")->assertOk()->assertJsonPath('runs.0.gitlab_status', 'stale');
            $this->getJson("/api/cli/repositories/$repo/results/$runId", $auth)->assertOk();

            file_put_contents($path.'/Checkout.php', "<?php\nfinal class Checkout { public function total(): int { return 10; } }\n");
            GitFixture::git($path, 'commit', '-qam', 'Update the checkout calculation');
            $remoteHeads[10] = GitFixture::git($path, 'rev-parse', 'HEAD');
            $this->deliver($backendBinding, 10, $head, 'update');
            $this->getJson("$backendUrl/merge-requests/10")->assertOk()->assertJsonCount(1, 'runs');
            $this->deliver($backendBinding, 10, $remoteHeads[10], 'update');
            $this->getJson("$backendUrl/merge-requests/10")->assertOk()->assertJsonCount(2, 'runs')
                ->assertJsonPath('runs.0.head_sha', $remoteHeads[10])->assertJsonPath('runs.0.result.stages.ai', 'skipped')
                ->assertJsonPath('runs.0.result.context.scanners', ['transport']);

            $this->postJson($backendBinding['webhook_path'], [
                'object_kind' => 'note', 'project' => ['id' => 42], 'merge_request' => ['iid' => 10],
                'object_attributes' => ['id' => 91, 'noteable_type' => 'MergeRequest', 'note' => '@codeadvisor review', 'author_id' => 17],
            ], ['X-Gitlab-Token' => $backendBinding['webhook_secret']])->assertAccepted();
            $this->getJson("$backendUrl/merge-requests/10")->assertOk()->assertJsonPath('runs.0.trigger', 'gitlab_manual')
                ->assertJsonPath('runs.0.result.stages.ai', 'completed')->assertJsonPath('runs.0.result.stages.security', 'skipped');

            $missingContext = true;
            $this->deliver($binding, 124, $head);
            $runId = $this->getJson("$url/merge-requests/124")->assertOk()->assertJsonPath('runs.0.status', 'partial')
                ->assertJsonPath('runs.0.result.context.changed_reviewed', 2)->json('runs.0.id');
            (new PublishReview($runId))->handle();
            $this->assertStringContainsString('Context incomplete', end($writes)['body']);
            $this->assertStringContainsString('0/1 batches returned a final review', end($writes)['body']);
        } finally {
            GitFixture::remove($path);
        }
    }

    private function deliver(array $binding, int $iid, string $head, string $action = 'open'): void
    {
        $this->postJson($binding['webhook_path'], [
            'object_kind' => 'merge_request', 'project' => ['id' => 42],
            'object_attributes' => ['iid' => $iid, 'action' => $action, 'last_commit' => ['id' => $head]],
        ], ['X-Gitlab-Token' => $binding['webhook_secret']])->assertAccepted();
    }
}
