<?php

namespace App\Reviews;

use App\GitLab\GitLabClient;
use App\GitLab\GitLabMirror;
use App\GitLab\GitLabOrigin;
use App\GitLab\GitLabState;
use App\GitLab\PublishReview;
use App\Models\Repository;
use App\Models\ReviewRun;
use App\Workspace\Access;
use CodeAdvisor\Review\GitRepository;
use CodeAdvisor\Review\IndexStore;
use CodeAdvisor\Review\ReviewEngine;
use CodeAdvisor\Review\ReviewIndex;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

final class RunReview implements ShouldQueue
{
    use Queueable;

    private const AI_SETTINGS = ['ai_profile' => true, 'review_depth' => true, 'review_rules' => true, 'include_history' => true];

    public int $timeout = 225;

    public int $tries = 2;

    public function __construct(public readonly string $runId, public readonly int $slice = 0) {}

    public function handle(ProviderRegistry $providers): void
    {
        // Each slice has its own lock so the next job can start as soon as the checkpoint commits.
        $slice = $this->slice ?? 0;
        Cache::lock("review-run:{$this->runId}:$slice", 250)->get(fn () => $this->run($providers));
    }

    private function run(ProviderRegistry $providers): void
    {
        $deadline = hrtime(true) + ReviewEngine::AI_TIME_LIMIT * 1_000_000_000;
        $run = ReviewRun::query()->with('repository.organization', 'repository.team', 'mergeRequest.connection')->find($this->runId);
        if (! $run || ! in_array($run->status, ['queued', 'running'], true) || ($run->progress['slice'] ?? 0) !== ($this->slice ?? 0)) {
            return;
        }
        $repository = $run->repository;
        if (! $this->authorized($run, $repository)) {
            $this->finish($run, error: 'Repository access or the attached Git source changed before the review.');

            return;
        }
        ReviewRun::query()->whereKey($run->id)->where('status', 'queued')->update(['status' => 'running']);
        $policy = ReviewPolicy::effective($repository)['values'];
        $ai = $run->input['ai'] && ($run->trigger !== 'gitlab_auto' || $policy['automatic_ai']);
        $security = $run->input['security'] && (! in_array($run->trigger, ['gitlab_auto', 'gitlab_merge'], true) || $policy['automatic_security']);
        if ((! $ai && ! $security) || ($run->trigger === 'gitlab_auto' && ! ReviewPolicy::eligibleMergeRequest($policy, $run->mergeRequest->target_branch, $run->mergeRequest->labels))) {
            $this->finish($run, error: 'The requested automatic stages are no longer enabled.');

            return;
        }

        try {
            $mr = $run->mergeRequest;
            $binding = $mr?->connection ?? $repository->gitlab;
            $actor = $run->input['gitlab_actor'] ?? null;
            $saved = $run->progress;
            $queued = $this->job !== null && $this->job->getConnectionName() !== 'sync';
            $providerRevision = $providers->revision($repository->organization, $policy);
            $signature = hash('sha256', json_encode([ReviewEngine::VERSION, ReviewIndex::VERSION,
                array_intersect_key($policy, self::AI_SETTINGS), $ai, $security, $policy['scanners'],
                $providerRevision, $binding?->id, $binding?->origin, $binding?->project_id], JSON_THROW_ON_ERROR));
            if ($saved !== null && $saved['signature'] !== $signature) {
                $this->finish($run, error: 'The review settings or AI provider changed before the review could resume.');

                return;
            }
            if ($mr) {
                $client = new GitLabClient($binding);
                $state = new GitLabState($binding, $client);
                if ($actor && ! $client->canRequestReview($actor)) {
                    $this->finish($run, error: 'The GitLab author can no longer request reviews.');

                    return;
                }
                $fresh = $state->refresh($mr->iid);
                if (($saved !== null || ($run->input['delayed'] ?? false))
                    && ($fresh->state !== 'opened' || $fresh->refs != $run->input['gitlab_refs'])) {
                    $this->finish($run, error: 'The merge request review was superseded before it could continue.');

                    return;
                }
                if ($saved === null) {
                    $state->discussions($fresh);
                }
            }
            $git = ($mr || $run->source_path === '') ? (new GitLabMirror())->open($binding, $mr?->iid) : new GitRepository($run->source_path);
            $history = $saved['history'] ?? ($ai && $policy['include_history'] ? (new RepositoryMemory())->entries(
                $repository, $mr?->id, $git->changedPaths($run->base_sha, $run->head_sha),
            ) : []);
            $index = new IndexStore(DB::connection()->getPdo(), 'repository:'.$repository->id);
            $reviewer = $ai ? $providers->reviewer($repository->organization, $policy) : null;
            $allowed = fn () => $this->aiStillAllowed($run, $repository, $policy, $binding?->id, $providers, $providerRevision);
            $progress = $policy['review_depth'] === 'compact' ? null : ($saved['engine'] ?? []);
            $engine = new ReviewEngine($reviewer, $index);
            do {
                $result = $engine->review(
                    $git, $run->base_sha, $run->head_sha, ai: $ai, security: $security,
                    contextBudget: min($run->input['context_budget'], ReviewPolicy::contextBudget($policy['review_depth'])), history: $history, pinnedBase: true,
                    rules: $policy['review_rules'], scanners: $policy['scanners'], deadline: $deadline,
                    mayReview: $allowed, progress: $progress,
                );
                $deadline = hrtime(true) + ReviewEngine::AI_TIME_LIMIT * 1_000_000_000;
            } while (! $queued && ($progress['pending'] ?? false));
            if ($ai && ! $reviewer && $result['stages']['ai'] === 'unavailable') {
                $result['errors']['ai'] = 'Ask a workspace administrator to configure a permitted provider in Workspace settings → AI providers.';
            }
            $result['versions']['policy'] = ReviewPolicy::revision($policy);
            if ($mr && $actor && ! $client->canRequestReview($actor)) {
                $this->finish($run, error: 'The GitLab author can no longer request reviews.');

                return;
            }
            if ($progress !== null && $reviewer && ! $allowed()) {
                $this->finish($run, error: 'Repository access or the AI settings changed during the review.');

                return;
            }
            if ($progress['pending'] ?? false) {
                $this->continueReview($run, $signature, $history, $progress);

                return;
            }
        } catch (RuntimeException $error) {
            if ($this->job && $this->job->getConnectionName() !== 'sync') {
                throw $error;
            }
            $this->finish($run, error: 'Unable to read the pinned Git snapshot. Check the source and its retained commits.');

            return;
        }

        $this->finish($run, $result, git: $git);
    }

    private function continueReview(ReviewRun $run, string $signature, array $history, array $progress): void
    {
        $slice = $this->slice ?? 0;
        DB::transaction(function () use ($run, $signature, $history, $progress, $slice): void {
            $current = ReviewRun::query()->lockForUpdate()->find($run->id);
            if (! $current || $current->status !== 'running' || ($current->progress['slice'] ?? 0) !== $slice) {
                return;
            }
            $current->update(['progress' => ['slice' => $slice + 1, 'signature' => $signature, 'history' => $history, 'engine' => $progress]]);
            // The database queue insert and the checkpoint commit together.
            Bus::dispatch((new self($run->id, $slice + 1))->onConnection($this->job->getConnectionName())->onQueue($this->job->getQueue())->beforeCommit());
        }, 3);
    }

    public function failed(?Throwable $exception): void
    {
        $run = ReviewRun::query()->find($this->runId);
        if ($run) {
            $this->finish($run, error: 'The background review failed or timed out.');
        }
    }

    private function finish(ReviewRun $run, ?array $result = null, ?string $error = null, ?GitRepository $git = null): void
    {
        DB::transaction(function () use ($run, $result, $error, $git): void {
            $repository = Repository::query()->lockForUpdate()->find($run->repository_id);
            $current = ReviewRun::query()->lockForUpdate()->find($run->id);
            if (! $repository || ! $current || ! in_array($current->status, ['queued', 'running'], true)
                || ($current->progress['slice'] ?? 0) !== ($this->slice ?? 0)) {
                return;
            }
            $authorized = $this->authorized($current, $repository);
            if (! $authorized) {
                $result = null;
                $error = 'Repository access or the attached Git source changed during the review.';
            }
            $policy = ReviewPolicy::effective($repository)['values'];
            $current->dashboard_visible = $authorized && $current->dashboard_visible && $policy['dashboard'];
            if ($result !== null && $git !== null) {
                $onTarget = false;
                try {
                    $onTarget = $git->isAncestor($current->head_sha, $git->commit($repository->target));
                } catch (RuntimeException) {
                    // A deleted or unavailable target cannot establish a lifecycle transition.
                }
                $result['findings'] = (new IssueTracker())->record($repository, $current, $result, $git, $onTarget);
            }
            $stages = $result['stages'] ?? [];
            $someWork = in_array('completed', $stages, true) || in_array('partial', $stages, true);
            $incomplete = array_intersect($stages, ['failed', 'unavailable', 'partial']) !== [];
            $publish = $result !== null && $current->gitlab_merge_request_id && $current->trigger !== 'gitlab_merge'
                && ($current->policy['gitlab'] ?? false) && $policy['gitlab'];
            $current->update([
                'status' => $error !== null || ! $someWork ? 'failed' : ($incomplete ? 'partial' : 'completed'),
                'result' => $result,
                'progress' => null,
                'error' => $error,
                'cli_visible' => $authorized && $current->cli_visible && $policy['cli'],
                'gitlab_status' => $publish ? 'pending' : 'skipped',
                'verified' => $result !== null && $git !== null,
            ]);
            if ($publish) {
                Bus::dispatch(new PublishReview($run->id));
            }
        }, 3);
    }

    private function authorized(ReviewRun $run, Repository $repository): bool
    {
        if (($repository->source_path ?? '') !== $run->source_path
            || ! Access::allows($run->requested_by, $repository->organization, 'reviewer', $repository->team_id, $repository->id)) {
            return false;
        }
        if ($run->gitlab_merge_request_id || $run->source_path === '') {
            $binding = $run->mergeRequest?->connection ?? $repository->gitlab;

            return $binding?->active && $binding->repository_id === $repository->id && GitLabOrigin::parse($binding->origin) !== null;
        }

        return true;
    }

    private function aiStillAllowed(ReviewRun $run, Repository $repository, array $policy, ?string $binding, ProviderRegistry $providers, string $providerRevision): bool
    {
        $fresh = Repository::query()->with(['organization', 'team', 'gitlab'])->find($repository->id);
        if (! $fresh || ! $this->authorized($run, $fresh)
            || (($run->gitlab_merge_request_id || $run->source_path === '') && (! $fresh->gitlab?->active || $fresh->gitlab->id !== $binding))) {
            return false;
        }

        $current = ReviewPolicy::effective($fresh)['values'];
        return ($run->trigger !== 'gitlab_auto' || ($current['automatic_ai']
                && ReviewPolicy::eligibleMergeRequest($current, $run->mergeRequest->target_branch, $run->mergeRequest->labels)))
            && $providers->isAvailable($fresh->organization, $current)
            && array_intersect_key($policy, self::AI_SETTINGS) === array_intersect_key($current, self::AI_SETTINGS)
            && $providerRevision === $providers->revision($fresh->organization, $current);
    }
}
