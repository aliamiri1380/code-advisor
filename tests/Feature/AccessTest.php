<?php

namespace Tests\Feature;

use App\Models\User;
use App\Reviews\RunReview;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Tests\Support\GitFixture;
use Tests\TestCase;

final class AccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_repository_roles_and_organization_locks_apply_at_the_normal_entry_points(): void
    {
        $owner = User::query()->create(['name' => 'Owner', 'email' => 'owner@example.test', 'password' => 'owner-password-12']);
        $member = User::query()->create(['name' => 'Member', 'email' => 'member@example.test', 'password' => 'member-password-12']);
        $this->actingAs($owner);
        $org = $this->postJson('/api/organizations', ['name' => 'Scoped'])->assertCreated()->json('id');
        $root = "/api/organizations/$org";
        $team = $this->postJson("$root/teams", ['name' => 'Backend'])->assertCreated()->json('id');
        $one = $this->postJson("$root/repositories", ['name' => 'One', 'target' => 'main'])->assertCreated()->json('id');
        $two = $this->postJson("$root/repositories", ['name' => 'Two', 'target' => 'main'])->assertCreated()->json('id');
        $url = "$root/repositories/$one";
        $this->patchJson("$root/settings", ['gitlab' => false, 'locked_fields' => ['gitlab']])->assertOk();
        $grant = $this->postJson("$url/members", ['email' => $member->email, 'role' => 'admin'])->assertCreated()->json('id');
        $this->actingAs($member);
        $this->getJson('/api/organizations')->assertJsonCount(1, '0.repositories');
        $this->getJson("$root/repositories/$two")->assertNotFound();
        $this->patchJson("$root/settings", ['gitlab' => true])->assertForbidden();
        $this->patchJson("$url/settings", ['team_id' => $team])->assertForbidden();
        $this->patchJson("$url/settings", ['name' => 'Changed', 'target' => 'trunk'])->assertOk();
        $this->getJson($url)->assertJsonPath('repository.name', 'Changed')->assertJsonPath('repository.target', 'trunk');
        $this->patchJson("$url/settings", ['gitlab' => true])->assertOk()->assertJsonPath('values.gitlab', false)
            ->assertJsonPath('locked.gitlab', 'organization');
        $this->actingAs($owner)->deleteJson("$url/members/$grant")->assertNoContent();
        $this->actingAs($member)->getJson($url)->assertNotFound();
    }

    public function test_a_queued_dashboard_review_cannot_use_revoked_repository_access(): void
    {
        $git = GitFixture::create();
        try {
            $owner = User::query()->create(['name' => 'Owner', 'email' => 'queue-owner@example.test', 'password' => 'owner-password-12']);
            $reviewer = User::query()->create(['name' => 'Reviewer', 'email' => 'queue-reviewer@example.test', 'password' => 'reviewer-password-12']);
            $org = $this->actingAs($owner)->postJson('/api/organizations', ['name' => 'Queued work'])->assertCreated()->json('id');
            $repo = $this->postJson("/api/organizations/$org/repositories", ['name' => 'Receipt', 'target' => 'main'])->assertCreated()->json('id');
            $url = "/api/organizations/$org/repositories/$repo";
            $this->artisan('codeadvisor:attach', ['repository' => $repo, 'path' => $git])->assertSuccessful();
            $grant = $this->postJson("$url/members", ['email' => $reviewer->email, 'role' => 'reviewer'])->assertCreated()->json('id');

            Bus::fake([RunReview::class]);
            $this->actingAs($reviewer)->patchJson("$url/settings", ['name' => 'Rejected', 'target' => 'change'])->assertForbidden();
            $run = $this->actingAs($reviewer)->postJson("$url/runs", ['ai' => false, 'security' => true])->assertAccepted()->json('id');
            $this->actingAs($owner)->deleteJson("$url/members/$grant")->assertNoContent();
            $this->app->call([new RunReview($run), 'handle']);

            $this->assertDatabaseHas('review_runs', ['id' => $run, 'status' => 'failed', 'result' => null, 'dashboard_visible' => false, 'cli_visible' => false]);
            $this->assertDatabaseCount('issues', 0);
            $this->actingAs($reviewer)->getJson($url)->assertNotFound();
        } finally {
            GitFixture::remove($git);
        }
    }
}
