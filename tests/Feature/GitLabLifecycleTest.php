<?php

namespace Tests\Feature;

use App\Models\User;
use App\Network\PublicDns;
use App\Reviews\ProviderRegistry;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;
use Tests\Support\GitFixture;
use Tests\TestCase;

final class GitLabLifecycleTest extends TestCase
{
    use RefreshDatabase;

    public function test_merge_reconciles_one_issue_across_merge_requests_and_sources(): void
    {
        $git = GitFixture::create();
        try {
            $base = GitFixture::git($git, 'rev-parse', 'main');
            $head = GitFixture::git($git, 'rev-parse', 'HEAD');
            $refs = fn (string $base, string $head) => ['base_sha' => $base, 'start_sha' => $base, 'head_sha' => $head];
            $mrs = [7 => ['state' => 'opened', 'diff_refs' => $refs($base, $head)]];
            $note = 'Load the checkout credential from the secret store.';
            $this->mock(PublicDns::class)->shouldReceive('addresses')->with('gitlab.example.test')->andReturn(['93.184.215.14']);
            $finding = [
                'path' => 'example.env', 'line' => 1, 'title' => 'Credential in the example', 'severity' => 'high',
                'description' => 'The example contains a token instead of a placeholder.', 'evidence' => 'GITLAB_TOKEN=[redacted credential]',
            ];
            $model = new Client(['handler' => function (RequestInterface $request) use ($finding) {
                $this->assertSame('https://api.openai.com/v1/chat/completions', (string) $request->getUri());
                $this->assertSame('Bearer sk-merge-request-fixture', $request->getHeaderLine('Authorization'));
                $content = json_encode(['summary' => 'One credential issue', 'findings' => [$finding]], JSON_THROW_ON_ERROR);

                return Create::promiseFor(new Response(200, [], json_encode(['choices' => [['message' => ['content' => $content]]]], JSON_THROW_ON_ERROR)));
            }]);
            $this->app->instance(ProviderRegistry::class, new ProviderRegistry($model));
            Http::preventStrayRequests();
            Http::fake(function (Request $request) use (&$mrs, &$note) {
                $resource = parse_url($request->url(), PHP_URL_PATH);
                $project = '/api/v4/projects/42';
                if ($request->method() !== 'GET') {
                    return Http::response([], 403);
                }
                if ($resource === $project) {
                    return Http::response(['id' => 42, 'path_with_namespace' => 'team/checkout', 'default_branch' => 'main']);
                }
                if ($resource === "$project/merge_requests") {
                    return Http::response([]);
                }
                if (! preg_match("~^$project/merge_requests/(\d+)(/discussions)?$~", $resource, $matches) || ! isset($mrs[(int) $matches[1]])) {
                    return Http::response([], 404);
                }
                $iid = (int) $matches[1];
                if (! isset($matches[2])) {
                    return Http::response($mrs[$iid] + ['iid' => $iid, 'title' => "Checkout !$iid", 'target_branch' => 'main']);
                }

                return Http::response($iid === 7 ? [['id' => 'checkout', 'notes' => [[
                    'id' => 55, 'body' => $note, 'author' => ['id' => 17, 'name' => 'Reviewer'], 'resolved' => $mrs[$iid]['state'] === 'merged',
                ]]]] : []);
            });
            $this->actingAs(User::query()->create(['name' => 'Owner', 'email' => 'gitlab-lineage@example.test', 'password' => 'lineage-test-password']));
            $org = $this->postJson('/api/organizations', ['name' => 'Checkout'])->assertCreated()->json('id');
            $this->putJson("/api/organizations/$org/ai-provider", [
                'provider' => 'openai', 'model' => 'gpt-4.1-mini', 'api_key' => 'sk-merge-request-fixture',
            ])->assertOk();
            $repo = $this->postJson("/api/organizations/$org/repositories", ['name' => 'API', 'target' => 'main'])->assertCreated()->json('id');
            $url = "/api/organizations/$org/repositories/$repo";
            $this->artisan('codeadvisor:attach', ['repository' => $repo, 'path' => $git])->assertSuccessful();
            $binding = $this->postJson("$url/gitlab", [
                'origin' => 'https://gitlab.example.test', 'project_id' => 42, 'read_token' => 'fixture-read',
            ])->assertCreated()->json();
            $deliver = function (int $iid, string $action) use (&$mrs, $binding): void {
                $this->postJson($binding['webhook_path'], [
                    'object_kind' => 'merge_request', 'project' => ['id' => 42], 'object_attributes' => [
                        'iid' => $iid, 'action' => $action, 'last_commit' => ['id' => $mrs[$iid]['diff_refs']['head_sha']],
                    ],
                ], ['X-Gitlab-Token' => $binding['webhook_secret']])->assertAccepted();
            };

            $deliver(7, 'open');
            $result = $this->getJson("$url/merge-requests/7")->assertOk()->assertJsonPath('metrics.total', 1)->json('runs.0.result.findings');
            $this->assertSame(['ai', 'security'], array_column($result, 'source'));
            $id = $result[0]['issue_id'];
            $this->assertSame($id, $result[1]['issue_id']);
            $noteId = $this->getJson("$url/merge-requests/7")->json('notes.0.id');
            $this->patchJson("$url/merge-requests/7/notes/$noteId", ['decision' => 'Rotate then replace with a placeholder.', 'issue_id' => $id])->assertOk();

            GitFixture::git($git, 'update-ref', 'refs/heads/main', $head);
            $mrs[7] = array_replace($mrs[7], ['state' => 'merged', 'merge_commit_sha' => $head]);
            $note = 'Rotation confirmed by the checkout team.';
            $deliver(7, 'merge');
            $this->getJson("$url/merge-requests?state=merged")->assertOk()->assertJsonPath('data.0.iid', 7);
            $this->getJson("$url/merge-requests/7")->assertOk()->assertJsonPath('merge_request.state', 'merged')->assertJsonCount(2, 'runs')
                ->assertJsonPath('notes.0.resolved', true)->assertJsonPath('notes.0.revisions.0.body', 'Load the checkout credential from the secret store.');

            GitFixture::git($git, 'rm', 'example.env');
            GitFixture::git($git, 'commit', '-qm', 'Remove the fixture credential');
            $fix = GitFixture::git($git, 'rev-parse', 'HEAD');
            $mrs[8] = ['state' => 'opened', 'diff_refs' => $refs($head, $fix)];
            $this->patchJson("$url/settings", ['automatic_ai' => false])->assertOk();
            $deliver(8, 'open');
            $this->getJson("$url/issues/$id")->assertOk()->assertJsonPath('status', 'open');
            GitFixture::git($git, 'update-ref', 'refs/heads/main', $fix);
            $mrs[8] = array_replace($mrs[8], ['state' => 'merged', 'merge_commit_sha' => $fix]);
            $deliver(8, 'merge');
            $this->getJson("$url/merge-requests/8")->assertOk()->assertJsonPath('metrics.resolved', 1)
                ->assertJsonPath('runs.0.result.findings.0.issue_id', $id);
            $this->getJson("$url/issues/$id")->assertOk()->assertJsonPath('status', 'resolved');

            file_put_contents($git.'/example.env', 'GITLAB_TOKEN='.GitFixture::FAKE_SECRET."\n");
            GitFixture::git($git, 'add', 'example.env');
            GitFixture::git($git, 'commit', '-qm', 'Reintroduce the fixture credential');
            $regression = GitFixture::git($git, 'rev-parse', 'HEAD');
            GitFixture::git($git, 'update-ref', 'refs/heads/main', $regression);
            $mrs[9] = ['state' => 'merged', 'diff_refs' => $refs($fix, $regression), 'squash_commit_sha' => $regression];
            $deliver(9, 'merge');
            $this->getJson("$url/merge-requests/9")->assertOk()->assertJsonPath('metrics.reintroduced', 1)
                ->assertJsonPath('runs.0.result.findings.0.issue_id', $id);
            $this->getJson("$url/issues/$id")->assertOk()->assertJsonPath('status', 'reintroduced')->assertJsonPath('events.0.action', 'reintroduced')
                ->assertJsonPath('notes.0.decision', 'Rotate then replace with a placeholder.')->assertJsonPath('notes.0.merge_request', 7);
            $this->getJson("$url/analytics")->assertOk()->assertJsonPath('counts.total', 1)->assertJsonPath('counts.reintroduced', 1)
                ->assertJsonPath('by_source.ai', 1)->assertJsonPath('by_source.security', 1)->assertJsonPath('by_source.multi_source', 1);
        } finally {
            GitFixture::remove($git);
        }
    }
}
