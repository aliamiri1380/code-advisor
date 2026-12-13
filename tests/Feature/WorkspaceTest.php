<?php

namespace Tests\Feature;

use App\Models\Repository;
use App\Models\ReviewRun;
use App\Reviews\IssueTracker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\GitFixture;
use Tests\TestCase;

final class WorkspaceTest extends TestCase
{
    use RefreshDatabase;

    public function test_workspace_is_tenant_scoped(): void
    {
        [$organization, $repository] = $this->createRepository();
        $this->postJson('/api/session/logout')->assertOk();
        $this->register('other@example.test');
        $this->getJson('/api/organizations')->assertExactJson([]);
        $this->getJson("/api/organizations/$organization/repositories/$repository")->assertNotFound();
        $this->patchJson("/api/organizations/$organization/settings", ['dashboard' => false])->assertNotFound();
    }

    public function test_repository_details_can_be_edited_after_creation(): void
    {
        [$organization, $repository] = $this->createRepository();
        $root = "/api/organizations/$organization";
        $url = "$root/repositories/$repository";
        $team = $this->postJson("$root/teams", ['name' => 'Infrastructure'])->assertCreated()->json('id');
        $this->patchJson("$root/teams/$team/settings", ['review_depth' => 'deep'])->assertOk();
        $this->patchJson("$url/settings", ['include_history' => false])->assertOk();

        $this->patchJson("$url/settings", ['name' => 'Payments', 'target' => 'master', 'team_id' => $team])
            ->assertOk()->assertJsonPath('values.review_depth', 'deep')->assertJsonPath('values.include_history', false);
        $this->getJson('/api/organizations')->assertJsonPath('0.repositories.0.name', 'Payments')
            ->assertJsonPath('0.repositories.0.target', 'master')->assertJsonPath('0.repositories.0.team_id', $team);

        $other = $this->postJson('/api/organizations', ['name' => 'Other'])->assertCreated()->json('id');
        $otherTeam = $this->postJson("/api/organizations/$other/teams", ['name' => 'Another team'])->assertCreated()->json('id');
        $this->patchJson("$url/settings", ['name' => 'Rejected', 'team_id' => $otherTeam])->assertUnprocessable()->assertInvalid('team_id');
        $this->getJson($url)->assertJsonPath('repository.name', 'Payments')->assertJsonPath('repository.team_id', $team);

        $this->patchJson("$url/settings", ['team_id' => null])->assertOk()->assertJsonPath('values.review_depth', 'standard');
        $this->getJson($url)->assertJsonPath('repository.team_id', null)->assertJsonPath('repository.target', 'master');
    }

    public function test_security_scanner_selection_accepts_installed_tool_names_and_rejects_unknown_ones(): void
    {
        [$organization, $repository] = $this->createRepository();
        $url = "/api/organizations/$organization/repositories/$repository/settings";

        $this->patchJson($url, ['scanners' => ['credentials', 'gitleaks', 'semgrep']])->assertOk()
            ->assertJsonPath('values.scanners', ['credentials', 'gitleaks', 'semgrep']);
        $this->patchJson($url, ['scanners' => ['credentials', 'mystery']])->assertUnprocessable()
            ->assertInvalid('scanners.1');
    }

    public function test_review_results_and_issue_lifecycle_are_persistent(): void
    {
        [$organization, $repository, $team] = $this->createRepository();
        $url = "/api/organizations/$organization/repositories/$repository";
        $this->patchJson("/api/organizations/$organization/settings", ['automatic_security' => false])->assertOk();
        $this->patchJson("/api/organizations/$organization/teams/$team/settings", ['review_depth' => 'deep'])->assertOk();
        $this->patchJson("$url/settings", ['automatic_security' => true])->assertOk();
        $this->getJson($url)
            ->assertJsonPath('policy.values.automatic_security', true)
            ->assertJsonPath('policy.sources.automatic_security', 'repository')
            ->assertJsonPath('policy.values.review_depth', 'deep');

        $git = GitFixture::create();
        try {
            $this->artisan('codeadvisor:attach', ['repository' => $repository, 'path' => $git])->assertSuccessful();
            for ($review = 0; $review < 2; $review++) {
                $this->postJson("$url/runs", ['ai' => false, 'security' => true])->assertAccepted();
            }
            $detail = $this->getJson($url)->assertOk()
                ->assertJsonCount(2, 'runs')
                ->assertJsonPath('runs.0.status', 'completed')
                ->assertJsonPath('runs.0.result.findings.0.rule', 'gitlab-token')
                ->assertJsonPath('runs.0.result.findings.0.classification', 'known')
                ->assertJsonPath('metrics.total', 1);
            $issue = $detail->json('issues.0.id');
            $this->patchJson("$url/issues/$issue", ['action' => 'acknowledge'])->assertOk();
            $this->patchJson("$url/issues/$issue", ['action' => 'accepted_risk', 'reason' => 'Approved fixture exception'])->assertOk();
            $this->getJson($url)->assertOk()
                ->assertJsonPath('issues.0.status', 'accepted_risk')
                ->assertJsonPath('issues.0.acknowledged', true);
            $this->assertDatabaseCount('issue_observations', 2);
            $this->assertDatabaseCount('issue_events', 3);
        } finally {
            GitFixture::remove($git);
        }
    }

    public function test_a_credential_in_a_large_file_can_be_resolved_on_the_target(): void
    {
        [$organization, $repository] = $this->createRepository();
        $url = "/api/organizations/$organization/repositories/$repository";
        $git = GitFixture::create();
        try {
            GitFixture::git($git, 'branch', '-f', 'main', 'HEAD');
            $prefix = str_repeat("# Registry settings for the application deployment\n", 3000);
            $path = $git.'/config.env';
            file_put_contents($path, $prefix.'GITLAB_TOKEN='.GitFixture::FAKE_SECRET."\n");
            GitFixture::git($git, 'add', 'config.env');
            GitFixture::git($git, 'commit', '-qm', 'Add deployment settings');
            $this->artisan('codeadvisor:attach', ['repository' => $repository, 'path' => $git])->assertSuccessful();
            $stages = ['ai' => false, 'security' => true];
            $this->postJson("$url/runs", $stages)->assertAccepted();
            $this->getJson($url)->assertJsonPath('issues.0.status', 'open')->assertJsonPath('runs.0.result.findings.0.path', 'config.env');

            file_put_contents($path, $prefix);
            GitFixture::git($git, 'commit', '-qam', 'Remove committed credential');
            GitFixture::git($git, 'branch', '-f', 'main', 'HEAD');
            $this->postJson("$url/runs", $stages)->assertAccepted();
            $this->getJson($url)->assertJsonPath('issues.0.status', 'resolved')
                ->assertJsonPath('runs.0.result.findings.0.classification', 'resolved');
        } finally {
            GitFixture::remove($git);
        }
    }

    public function test_a_missing_review_target_can_be_corrected_in_repository_settings(): void
    {
        [$organization, $repository] = $this->createRepository();
        $url = "/api/organizations/$organization/repositories/$repository";
        $git = GitFixture::create();
        try {
            $this->artisan('codeadvisor:attach', ['repository' => $repository, 'path' => $git])->assertSuccessful();
            GitFixture::git($git, 'branch', '-m', 'main', 'release/current');
            $base = GitFixture::git($git, 'rev-parse', 'release/current');
            $head = GitFixture::git($git, 'rev-parse', 'change');
            $stages = ['ai' => false, 'security' => true];

            foreach (['change', null] as $ref) {
                $this->postJson("$url/runs", $stages + ['head' => $ref])->assertUnprocessable()->assertJsonValidationErrors('target');
            }
            $this->assertDatabaseCount('review_runs', 0);

            $this->patchJson("$url/settings", ['target' => 'missing', 'name' => 'Rejected'])->assertUnprocessable()->assertJsonValidationErrors('target');
            $this->getJson($url)->assertJsonPath('repository.target', 'main')->assertJsonPath('repository.name', 'Checkout');
            $this->patchJson("$url/settings", ['target' => 'release/current'])->assertOk();
            $this->getJson($url)->assertJsonPath('repository.target', 'release/current');
            $this->postJson("$url/runs", $stages + ['head' => 'missing'])->assertUnprocessable()->assertJsonValidationErrors('head');

            foreach (['change', null] as $ref) {
                $run = $this->postJson("$url/runs", $stages + ['head' => $ref])->assertAccepted()->json('id');
                $this->assertDatabaseHas('review_runs', [
                    'id' => $run, 'base_sha' => $base, 'head_sha' => $head, 'status' => 'completed', 'verified' => true,
                ]);
            }
        } finally {
            GitFixture::remove($git);
        }
    }

    public function test_disabled_dashboard_delivery_preserves_private_issue_memory(): void
    {
        [$organization, $repository] = $this->createRepository();
        $url = "/api/organizations/$organization/repositories/$repository";
        $this->patchJson("$url/settings", ['dashboard' => false])->assertOk();
        $git = GitFixture::create();
        try {
            $this->artisan('codeadvisor:attach', ['repository' => $repository, 'path' => $git])->assertSuccessful();
            $this->postJson("$url/runs", ['ai' => false, 'security' => true])->assertAccepted();
            $this->getJson($url)->assertJsonCount(0, 'runs')->assertJsonCount(0, 'issues');
            $this->assertDatabaseCount('issues', 1);
            $this->assertDatabaseHas('review_runs', ['repository_id' => $repository, 'dashboard_visible' => false]);
        } finally {
            GitFixture::remove($git);
        }
    }

    public function test_review_shows_an_open_finding_verified_by_another_visible_run_of_the_same_comparison(): void
    {
        [$organization, $repository] = $this->createRepository();
        $url = "/api/organizations/$organization/repositories/$repository";
        $repo = Repository::query()->findOrFail($repository);
        $base = str_repeat('a', 40);
        $head = str_repeat('b', 40);
        $record = function (array $files, array $attributes = []) use ($repo, $base, $head): ReviewRun {
            $run = $repo->runs()->create($attributes + [
                'requested_by' => auth()->id(), 'status' => 'completed', 'source_path' => '', 'input' => ['ai' => true],
                'base_sha' => $base, 'head_sha' => $head, 'dashboard_visible' => true, 'verified' => true,
            ]);
            $result = [
                'base' => $run->base_sha, 'head' => $run->head_sha, 'stages' => ['ai' => 'completed', 'security' => 'skipped'],
                'findings' => [], 'context' => ['changed' => count($files)], 'errors' => [], 'summary' => 'Checked the comparison.',
            ];
            foreach ($files as $file => $severity) {
                $result['findings'][] = [
                    'path' => $file, 'line' => 2, 'evidence' => 'return 0;', 'title' => 'Incorrect amount',
                    'description' => 'Zero is returned instead of the computed amount.', 'severity' => $severity, 'source' => 'ai', 'rule' => 'ai-review',
                ];
            }
            $result['findings'] = (new IssueTracker())->record($repo, $run, $result);
            $run->update(['result' => $result]);

            return $run;
        };

        $first = $record(['Checkout.php' => 'high', 'Ignored.php' => 'medium', 'Current.php' => 'medium', 'Totals.php' => 'high']);
        $record(['Checkout.php' => 'low']);
        $cli = $record(['Local.php' => 'critical'], ['verified' => false, 'trigger' => 'cli']);
        $hidden = $record(['Private.php' => 'critical'], ['dashboard_visible' => false]);
        $record(['OtherBase.php' => 'high'], ['base_sha' => str_repeat('c', 40)]);
        $record(['OtherHead.php' => 'high'], ['head_sha' => str_repeat('d', 40)]);
        $latest = $record(['Current.php' => 'medium', 'Receipt.php' => 'low', 'Totals.php' => 'low']);

        $ignored = $first->result['findings'][1]['issue_id'];
        $this->patchJson("$url/issues/$ignored", ['action' => 'accepted_risk', 'reason' => 'Intentional fixture exception'])->assertOk();
        $route = "$url/runs/{$latest->id}/prior-findings";
        $findings = collect($this->getJson($route)->assertOk()->assertJsonCount(2)->json())->keyBy('path');
        $this->assertSame('high', $findings['Checkout.php']['severity']);
        $this->assertSame('high', $findings['Totals.php']['severity']);
        $this->assertSame($first->id, $findings['Checkout.php']['review_run_id']);
        $this->getJson("$url/runs/{$cli->id}/prior-findings")->assertOk()->assertExactJson([]);
        $this->getJson("$url/runs/{$hidden->id}/prior-findings")->assertNotFound();
        $this->assertDatabaseCount('issue_observations', 12);

        $this->postJson('/api/session/logout')->assertOk();
        $this->register('other@example.test');
        $this->getJson($route)->assertNotFound();
    }

    private function createRepository(): array
    {
        $this->register('owner@example.test');
        $organization = $this->postJson('/api/organizations', ['name' => 'Example'])->assertCreated()->json('id');
        $team = $this->postJson("/api/organizations/$organization/teams", ['name' => 'Backend'])->assertCreated()->json('id');
        $repository = $this->postJson("/api/organizations/$organization/repositories", [
            'name' => 'Checkout', 'target' => 'main', 'team_id' => $team,
        ])->assertCreated()->json('id');

        return [$organization, $repository, $team];
    }

    private function register(string $email): void
    {
        $this->postJson('/api/session/register', [
            'name' => 'Example User', 'email' => $email, 'password' => 'test-password-long-enough',
        ])->assertCreated();
    }
}
