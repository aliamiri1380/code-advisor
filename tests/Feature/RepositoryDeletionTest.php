<?php

namespace Tests\Feature;

use App\GitLab\ProcessGitLabEvent;
use App\GitLab\PublishReview;
use App\GitLab\SyncGitLab;
use App\Models\GitLabEvent;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\GitFixture;
use Tests\TestCase;

final class RepositoryDeletionTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_an_admin_of_the_repository_can_confirm_its_deletion(): void
    {
        $workspace = $this->workspace();
        $owner = User::query()->findOrFail($workspace->owner_id);
        $member = $this->user('member');
        $outsider = $this->user('outsider');
        $repo = $workspace->repositories()->create(['name' => 'Receipt', 'target' => 'main']);
        $url = "/api/organizations/{$workspace->id}/repositories/{$repo->id}";
        $confirm = ['confirmation' => 'DELETE'];

        $this->deleteJson($url)->assertUnprocessable()->assertInvalid('confirmation');
        foreach (['viewer', 'reviewer'] as $role) {
            $this->actingAs($owner)->postJson("$url/members", ['email' => $member->email, 'role' => $role])->assertCreated();
            $this->actingAs($member)->deleteJson($url, $confirm)->assertForbidden();
        }
        $otherWorkspace = $outsider->organizations()->create(['name' => 'Other workspace']);
        $this->actingAs($outsider)->deleteJson($url, $confirm)->assertNotFound();
        $this->deleteJson("/api/organizations/{$otherWorkspace->id}/repositories/{$repo->id}", $confirm)->assertNotFound();
        $this->assertModelExists($repo);

        $this->actingAs($owner)->postJson("$url/members", ['email' => $member->email, 'role' => 'admin'])->assertCreated();
        $this->actingAs($member)->deleteJson($url, $confirm)->assertNoContent();
        $this->getJson('/api/organizations')->assertExactJson([]);
        $this->deleteJson($url, $confirm)->assertNotFound();
        $this->assertModelMissing($repo);
    }

    public function test_deleting_a_repository_erases_its_workspace_data_and_managed_mirror(): void
    {
        $workspace = $this->workspace();
        $member = $this->user('member');
        $repo = $workspace->repositories()->create(['name' => 'Receipt', 'target' => 'main']);
        $other = $workspace->repositories()->create(['name' => 'Other project', 'target' => 'main']);
        $root = "/api/organizations/{$workspace->id}";
        $url = "$root/repositories/{$repo->id}";
        $git = GitFixture::create();
        try {
            $this->artisan('codeadvisor:attach', ['repository' => $repo->id, 'path' => $git])->assertSuccessful();
            $run = $this->postJson("$url/runs", ['head' => 'change', 'ai' => false, 'security' => true])->assertAccepted()->json('id');
            $issue = $repo->issues()->firstOrFail();
            $this->patchJson("$url/issues/{$issue->id}", ['action' => 'acknowledge'])->assertOk();
            $token = $this->postJson("$url/cli-tokens", ['name' => 'Managed CLI'])->assertCreated()->json();
            $grant = $this->postJson("$url/members", ['email' => $member->email, 'role' => 'reviewer'])->assertCreated()->json('id');
            $otherGrant = $this->postJson("$root/repositories/{$other->id}/members", ['email' => $member->email, 'role' => 'viewer'])->assertCreated()->json('id');
            $binding = $repo->gitlab()->create([
                'organization_id' => $workspace->id, 'origin' => 'https://gitlab.com', 'project_id' => 42,
                'project_path' => 'fixtures/receipt', 'default_branch' => 'main', 'read_token' => 'fixture-read',
                'webhook_hash' => hash('sha256', 'fixture-webhook'),
            ]);
            $mr = $binding->mergeRequests()->create(['iid' => 1, 'title' => 'Receipt change', 'state' => 'opened', 'target_branch' => 'main', 'labels' => []]);
            $mr->notes()->create(['remote_id' => 7, 'thread' => 'thread', 'author' => 'Developer', 'body' => 'Please check the total.', 'resolved' => false, 'codeadvisor' => false]);
            $event = GitLabEvent::query()->create(['gitlab_connection_id' => $binding->id, 'event_key' => str_repeat('a', 64), 'input' => ['iid' => 1, 'kind' => 'merge_request']]);
            $repo->runs()->whereKey($run)->update(['gitlab_merge_request_id' => $mr->id, 'gitlab_status' => 'pending']);

            foreach (['review_index_trees', 'review_index_blobs'] as $table) {
                DB::table($table)->insert(array_map(fn ($id) => [
                    'namespace' => "repository:$id", 'version' => '1', 'oid' => str_repeat('b', 40), 'data' => '{}',
                ], [$repo->id, $other->id]));
            }
            $this->app->useStoragePath($git.'/storage');
            $mirror = storage_path('app/gitlab/'.$binding->id);
            $otherMirror = storage_path('app/gitlab/'.Str::uuid());
            File::ensureDirectoryExists($mirror);
            File::ensureDirectoryExists($otherMirror);
            File::put($mirror.'/HEAD', "ref: refs/heads/main\n");
            File::put($mirror.'.lock', '');
            symlink($git.'/.git', $mirror.'/external');
            config(['queue.default' => 'database']);
            Http::preventStrayRequests();
            $this->postJson("$url/runs", ['head' => 'change', 'ai' => false, 'security' => true])->assertAccepted()->assertJsonPath('status', 'queued');
            Bus::dispatch(new ProcessGitLabEvent($event->id));
            Bus::dispatch(new SyncGitLab($binding->id));
            Bus::dispatch(new PublishReview($run));

            $this->deleteJson($url, ['confirmation' => 'DELETE'])->assertNoContent();
            $this->getJson($url)->assertNotFound();
            $this->getJson('/api/organizations')->assertJsonCount(1, '0.repositories')->assertJsonPath('0.repositories.0.id', $other->id);
            $this->withToken($token['token'])->getJson('/api/cli/repositories/'.$repo->id)->assertUnauthorized();
            $this->postJson('/api/gitlab/webhooks/'.$binding->id, ['project' => ['id' => 42]], ['X-Gitlab-Token' => 'fixture-webhook'])->assertNotFound();

            $repo->reviewIndex()->saveBlobs([str_repeat('c', 40) => ['words' => ['receipt' => 1]]]);
            foreach (['review_index_trees', 'review_index_blobs'] as $table) {
                $this->assertDatabaseMissing($table, ['namespace' => 'repository:'.$repo->id]);
                $this->assertDatabaseHas($table, ['namespace' => 'repository:'.$other->id, 'version' => '1']);
            }
            foreach (['review_runs', 'issues', 'issue_observations', 'issue_events', 'gitlab_connections', 'gitlab_merge_requests', 'gitlab_notes', 'gitlab_events', 'cli_tokens'] as $table) {
                $this->assertDatabaseEmpty($table);
            }
            $this->assertDatabaseMissing('workspace_members', ['id' => $grant]);
            $this->assertDatabaseHas('workspace_members', ['id' => $otherGrant]);

            $this->artisan('queue:work', ['--stop-when-empty' => true, '--sleep' => 0, '--tries' => 1])->assertSuccessful();
            $this->assertDatabaseEmpty('jobs');
            $this->assertDatabaseEmpty('failed_jobs');
            $this->assertDirectoryDoesNotExist($mirror);
            $this->assertFileDoesNotExist($mirror.'.lock');
            $this->assertDirectoryExists($otherMirror);
            $this->assertSame('change', GitFixture::git($git, 'branch', '--show-current'));
        } finally {
            GitFixture::remove($git);
        }
    }

    private function workspace(): Organization
    {
        $owner = $this->user('owner');
        $this->actingAs($owner);

        return $owner->organizations()->create(['name' => 'Review workspace']);
    }

    private function user(string $name): User
    {
        return User::query()->create(['name' => $name, 'email' => "$name@example.test", 'password' => 'fixture-review-password']);
    }
}
