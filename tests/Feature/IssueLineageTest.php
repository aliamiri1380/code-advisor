<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\GitFixture;
use Tests\TestCase;

final class IssueLineageTest extends TestCase
{
    use RefreshDatabase;

    public function test_verified_fix_and_regression_keep_the_issue_and_ignore_a_late_branch(): void
    {
        $git = GitFixture::create();
        try {
            $this->postJson('/api/session/register', ['name' => 'Owner', 'email' => 'lineage@example.test', 'password' => 'lineage-test-password'])->assertCreated();
            $org = $this->postJson('/api/organizations', ['name' => 'Lineage'])->assertCreated()->json('id');
            $repo = $this->postJson("/api/organizations/$org/repositories", ['name' => 'API', 'target' => 'main'])->assertCreated()->json('id');
            $url = "/api/organizations/$org/repositories/$repo";
            $this->artisan('codeadvisor:attach', ['repository' => $repo, 'path' => $git])->assertSuccessful();
            $scan = ['ai' => false, 'security' => true];
            $before = GitFixture::git($git, 'rev-parse', 'main');
            $this->postJson("$url/runs", $scan)->assertAccepted();
            $id = $this->getJson($url)->assertJsonPath('issues.0.status', 'open')->json('issues.0.id');

            GitFixture::git($git, 'checkout', '-qb', 'fix');
            GitFixture::git($git, 'rm', '-q', 'example.env');
            GitFixture::git($git, 'commit', '-qm', 'Remove exposed credential');
            GitFixture::git($git, 'branch', '-f', 'main', 'HEAD');
            $this->postJson("$url/runs", $scan)->assertAccepted();
            $this->getJson($url)->assertJsonPath('issues.0.status', 'resolved')->assertJsonPath('issues.0.id', $id);

            GitFixture::git($git, 'checkout', '-qb', 'old-branch', $before);
            file_put_contents($git.'/example.env', 'GITLAB_TOKEN='.GitFixture::FAKE_SECRET."\n");
            GitFixture::git($git, 'add', 'example.env');
            GitFixture::git($git, 'commit', '-qm', 'Older divergent credential change');
            $this->postJson("$url/runs", $scan)->assertAccepted();
            $this->getJson($url)->assertJsonPath('issues.0.status', 'resolved')->assertJsonPath('runs.0.result.findings.0.classification', 'known');

            GitFixture::git($git, 'checkout', '-q', 'fix');
            file_put_contents($git.'/example.env', 'GITLAB_TOKEN='.GitFixture::FAKE_SECRET."\n");
            GitFixture::git($git, 'add', 'example.env');
            GitFixture::git($git, 'commit', '-qm', 'Reintroduce credential');
            GitFixture::git($git, 'branch', '-f', 'main', 'HEAD');
            $this->postJson("$url/runs", $scan)->assertAccepted();
            $this->getJson($url)->assertJsonPath('metrics.total', 1)->assertJsonPath('issues.0.status', 'reintroduced')
                ->assertJsonPath('issues.0.id', $id)->assertJsonPath('runs.0.result.findings.0.classification', 'reintroduced');
            $this->assertDatabaseHas('issue_events', ['issue_id' => $id, 'action' => 'reintroduced']);
        } finally {
            GitFixture::remove($git);
        }
    }
}
