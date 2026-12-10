<?php

namespace Tests\Feature;

use App\Network\PublicDns;
use App\Reviews\RunReview;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Tests\Support\GitFixture;
use Tests\TestCase;

final class GitLabTest extends TestCase
{
    use RefreshDatabase;

    public function test_verified_gitlab_events_review_once_and_deliver_independently(): void
    {
        $path = GitFixture::create();
        try {
            $base = GitFixture::git($path, 'rev-parse', 'main');
            $head = GitFixture::git($path, 'rev-parse', 'HEAD');
            $this->mock(PublicDns::class)->shouldReceive('addresses')->with('gitlab.example.test')->andReturn(['93.184.215.14']);
            Http::preventStrayRequests();
            $state = 'opened';
            $revokeWhileReading = false;
            $member = true;
            Http::fake(function (Request $request) use ($base, $head, &$state, &$revokeWhileReading, &$member) {
                $route = parse_url($request->url(), PHP_URL_PATH);
                if ($revokeWhileReading && $route === '/api/v4/projects/42/merge_requests/7/discussions') {
                    $member = false;
                }

                return match ([$request->method(), $route]) {
                    ['GET', '/api/v4/projects/42'] => Http::response(['id' => 42, 'path_with_namespace' => 'team/checkout', 'default_branch' => 'main']),
                    ['GET', '/api/v4/user'] => Http::response(['id' => 91]),
                    ['GET', '/api/v4/projects/42/merge_requests'] => Http::response([]),
                    ['GET', '/api/v4/projects/42/merge_requests/7'] => Http::response([
                        'iid' => 7, 'title' => 'Checkout MR', 'state' => $state, 'target_branch' => 'main', 'labels' => [],
                        'diff_refs' => ['base_sha' => $base, 'start_sha' => $base, 'head_sha' => $head],
                    ]),
                    ['GET', '/api/v4/projects/42/merge_requests/7/discussions'] => Http::response([['id' => 'thread', 'notes' => [[
                        'id' => 55, 'body' => 'The receipt must use the full total.', 'author' => ['id' => 17, 'name' => 'Reviewer'],
                        'position' => ['new_path' => 'Checkout.php', 'new_line' => 2], 'resolved' => true,
                    ]]]]),
                    ['GET', '/api/v4/projects/42/merge_requests/7/diffs'] => Http::response([[
                        'old_path' => 'example.env', 'new_path' => 'example.env', 'diff' => '@@ -0,0 +1 @@'."\n+redacted\n",
                    ]]),
                    ['GET', '/api/v4/projects/42/members/all/17'] => $member ? Http::response(['access_level' => 30]) : Http::response([], 404),
                    ['GET', '/api/v4/projects/42/members/all/12'] => Http::response(['access_level' => 20]),
                    ['POST', '/api/v4/projects/42/merge_requests/7/discussions'] => Http::response(['id' => 'published'], 201),
                    default => Http::response(['error' => $route], 404),
                };
            });
            $this->postJson('/api/session/register', [
                'name' => 'GitLab owner', 'email' => 'gitlab@example.test', 'password' => 'password-for-testing',
            ])->assertCreated();
            $org = $this->postJson('/api/organizations', ['name' => 'Checkout'])->assertCreated()->json('id');
            $repo = $this->postJson("/api/organizations/$org/repositories", ['name' => 'API', 'target' => 'main'])->assertCreated()->json('id');
            $url = "/api/organizations/$org/repositories/$repo";
            $this->artisan('codeadvisor:attach', ['repository' => $repo, 'path' => $path])->assertSuccessful();
            $this->patchJson("$url/settings", ['automatic_ai' => false, 'gitlab' => true, 'gitlab_summary' => false])->assertOk();
            $binding = $this->postJson("$url/gitlab", [
                'origin' => 'https://gitlab.example.test', 'project_id' => 42, 'read_token' => 'test-read', 'write_token' => 'test-write',
            ])->assertCreated()->json();
            $this->assertNotSame('test-read', \DB::table('gitlab_connections')->value('read_token'));
            $hook = $binding['webhook_path'];
            $headers = ['X-Gitlab-Token' => $binding['webhook_secret']];
            $event = ['object_kind' => 'merge_request', 'project' => ['id' => 42], 'object_attributes' => [
                'iid' => 7, 'action' => 'open', 'last_commit' => ['id' => $head],
            ]];
            $this->postJson($hook, $event, ['X-Gitlab-Token' => 'wrong'])->assertNotFound();
            $this->postJson($hook, $event, $headers)->assertAccepted();
            $this->postJson($hook, $event, $headers)->assertAccepted();
            $this->assertDatabaseCount('review_runs', 1);
            Http::assertSent(fn (Request $request) => $request->method() === 'POST'
                && $request->hasHeader('PRIVATE-TOKEN', 'test-write')
                && $request['position']['new_line'] === 1
                && ! str_contains($request['body'], GitFixture::FAKE_SECRET));

            $this->patchJson("$url/settings", ['gitlab' => false, 'automatic_security' => false])->assertOk();
            $note = ['object_kind' => 'note', 'project' => ['id' => 42], 'merge_request' => ['iid' => 7], 'object_attributes' => [
                'id' => 80, 'noteable_type' => 'MergeRequest', 'note' => '@codeadvisor scan', 'author_id' => 12,
            ]];
            $this->postJson($hook, $note, $headers)->assertAccepted();
            $this->assertDatabaseCount('review_runs', 1);
            $note['object_attributes']['author_id'] = 17;
            $note['object_attributes']['id'] = 81;
            $this->postJson($hook, $note, $headers)->assertAccepted();
            $this->assertDatabaseCount('review_runs', 2);
            $this->assertSame(1, Http::recorded(fn (Request $request) => $request->method() === 'POST')->count());

            $state = 'closed';
            $event['object_attributes']['action'] = 'close';
            $this->postJson($hook, $event, $headers)->assertAccepted();
            $this->getJson("$url/merge-requests?state=opened")->assertOk()->assertJsonCount(0, 'data');
            $this->getJson("$url/merge-requests?state=closed")->assertOk()->assertJsonPath('data.0.iid', 7);
            $this->getJson("$url/merge-requests/7")->assertOk()->assertJsonPath('merge_request.state', 'closed')
                ->assertJsonCount(2, 'runs')->assertJsonPath('metrics.total', 1)
                ->assertJsonPath('notes.0.body', 'The receipt must use the full total.');
            $noteId = $this->getJson("$url/merge-requests/7")->json('notes.0.id');
            $issue = $this->patchJson("$url/merge-requests/7/notes/$noteId", [
                'decision' => 'The receipt contract includes the total.', 'promote' => true,
                'title' => 'Receipt total contract', 'severity' => 'medium',
            ])->assertOk()->json('issue_id');
            $this->getJson("$url/issues/$issue")->assertOk()->assertJsonPath('finding.source', 'human')
                ->assertJsonPath('notes.0.decision', 'The receipt contract includes the total.');
            $this->getJson("$url/analytics")->assertOk()->assertJsonPath('counts.total', 2)->assertJsonPath('by_source.human', 1);

            $state = 'opened';
            Bus::fake([RunReview::class]);
            $note['object_attributes']['id'] = 82;
            $this->postJson($hook, $note, $headers)->assertAccepted();
            $run = Bus::dispatched(RunReview::class)->sole();
            $revokeWhileReading = true;
            $this->app->call([$run, 'handle']);
            $this->assertDatabaseHas('review_runs', ['id' => $run->runId, 'status' => 'failed', 'result' => null, 'gitlab_status' => 'skipped']);
        } finally {
            GitFixture::remove($path);
        }
    }
}
