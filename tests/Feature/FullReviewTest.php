<?php

namespace Tests\Feature;

use App\Models\ReviewRun;
use App\Models\User;
use App\Reviews\ProviderRegistry;
use App\Reviews\RunReview;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Http\Message\RequestInterface;
use Tests\Support\GitFixture;
use Tests\TestCase;

final class FullReviewTest extends TestCase
{
    use RefreshDatabase;

    #[TestWith(['advance'])]
    #[TestWith(['rotate'])]
    #[TestWith(['revoke'])]
    #[TestWith(['overlap'])]
    public function test_database_worker_resumes_only_the_current_review_with_unchanged_access_and_provider(string $scenario): void
    {
        config(['queue.default' => 'database', 'cache.default' => 'database']);
        $owner = User::query()->create(['name' => 'Owner', 'email' => 'full@example.test', 'password' => 'fixture-only-password']);
        $org = $this->actingAs($owner)->postJson('/api/organizations', ['name' => 'Full Review'])->assertCreated()->json('id');
        $repo = $this->postJson("/api/organizations/$org/repositories", ['name' => 'Receipt', 'target' => 'main'])->assertCreated()->json('id');
        $url = "/api/organizations/$org/repositories/$repo";
        $providerUrl = "/api/organizations/$org/ai-provider";
        $settings = ['provider' => 'openai', 'model' => 'fixture-model', 'api_key' => 'fixture-key'];
        $this->putJson($providerUrl, $settings)->assertOk();
        $reviewer = User::query()->create(['name' => 'Reviewer', 'email' => 'reviewer@example.test', 'password' => 'fixture-only-password']);
        $grant = $this->postJson("$url/members", ['email' => $reviewer->email, 'role' => 'reviewer'])->assertCreated()->json('id');
        $paths = [];
        $client = new Client(['handler' => function (RequestInterface $request) use (&$paths) {
            $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
            $context = json_decode($body['messages'][1]['content'], true, flags: JSON_THROW_ON_ERROR);
            if ($context['review_pass'] === 'discover') {
                array_push($paths, ...array_column($context['changed'], 'path'));
            }
            $finding = ['path' => 'unit-14.php', 'line' => 66, 'evidence' => 'return 0;', 'severity' => 'high',
                'title' => 'Incorrect late return value', 'description' => 'Callers receive zero instead of the expected amount.'];
            $findings = $context['candidates'] ?? (in_array($finding['path'], array_column($context['changed'], 'path'), true) ? [$finding] : []);
            $review = json_encode(['summary' => 'Checked return values.', 'findings' => $findings], JSON_THROW_ON_ERROR);

            return Create::promiseFor(new Response(200, [], json_encode(['choices' => [['message' => ['content' => $review]]]], JSON_THROW_ON_ERROR)));
        }]);
        $this->app->instance(ProviderRegistry::class, new ProviderRegistry($client));

        $git = GitFixture::create();
        try {
            GitFixture::git($git, 'branch', '-f', 'main', 'HEAD');
            foreach (range(1, 14) as $number) {
                file_put_contents($git.'/'.sprintf('unit-%02d.php', $number),
                    "<?php\n".str_repeat("// Callers expect the calculated value as documented in the contract.\n", 64)."return 0;\n");
            }
            GitFixture::git($git, 'add', '.');
            GitFixture::git($git, 'commit', '-qm', 'Add return values');
            $head = GitFixture::git($git, 'rev-parse', 'HEAD');
            $this->artisan('codeadvisor:attach', ['repository' => $repo, 'path' => $git])->assertSuccessful();
            $id = $this->actingAs($reviewer)->postJson("$url/runs", ['ai' => true, 'security' => false])->assertAccepted()->json('id');
            $this->actingAs($owner);
            $work = fn () => $this->artisan('queue:work', ['--once' => true, '--sleep' => 0])->assertSuccessful();
            if ($scenario === 'overlap') {
                // Simulate a second worker reserving the next job right after its transaction commits.
                Event::listen(JobQueued::class, function (JobQueued $event) use ($work): void {
                    if ($event->job instanceof RunReview && $event->job->slice === 1) {
                        DB::afterCommit($work);
                    }
                });
            } else {
                Bus::dispatch(new RunReview($id)); // A duplicate of the first job must not redo work or end the run.
            }
            $work();

            $run = ReviewRun::query()->findOrFail($id);
            if ($scenario !== 'overlap') {
                $this->assertSame('running', $run->status);
                $this->assertNull($run->result);
                $this->assertNotEmpty($paths);
                $this->assertLessThan(14, count($paths));
                $this->getJson($url)->assertJsonPath('runs.0.status', 'running')->assertJsonMissingPath('runs.0.progress');
                $this->assertDatabaseCount('issues', 0);
                $completed = $paths;
                $work();
                $this->assertSame($completed, $paths);
            }

            if (in_array($scenario, ['rotate', 'revoke'], true)) {
                if ($scenario === 'rotate') {
                    $this->putJson($providerUrl, array_replace($settings, ['api_key' => 'rotated-fixture-key']))->assertOk();
                } else {
                    $this->deleteJson("$url/members/$grant")->assertNoContent();
                }
                $work();
                $this->assertSame($completed, $paths);
                $this->assertSame('failed', $run->refresh()->status);
                $this->assertNull($run->result);
                $this->assertDatabaseCount('issues', 0);
            } else {
                if ($scenario === 'advance') {
                    // Advancing the checkout must not change the pinned inputs of the next job.
                    GitFixture::git($git, 'commit', '--allow-empty', '-qm', 'Advance branch');
                    $work();
                }
                $this->assertSame('completed', $run->refresh()->status);
                $this->assertSame($head, $run->result['head']);
                $this->assertSame(14, $run->result['context']['changed_reviewed']);
                $this->assertSame(['Incorrect late return value'], array_column($run->result['findings'], 'title'));
                $this->assertCount(14, $paths);
                $this->assertCount(14, array_unique($paths));
                $this->assertDatabaseCount('issues', 1);
            }
            $this->assertNull($run->progress);
            $this->assertDatabaseCount('jobs', 0);
        } finally {
            GitFixture::remove($git);
        }
    }
}
