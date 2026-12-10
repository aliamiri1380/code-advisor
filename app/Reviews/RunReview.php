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
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

final class RunReview implements ShouldQueue
{
    use Queueable;

    public int $timeout = 225;

    public int $tries = 2;

    public function __construct(public readonly string $runId) {}

    public function handle(ProviderRegistry $providers): void
    {
        $deadline = hrtime(true) + ReviewEngine::AI_TIME_LIMIT * 1_000_000_000;
        $run = ReviewRun::query()->with('repository.organization', 'repository.team', 'mergeRequest.connection')->find($this->runId);
        if (! $run || ! in_array($run->status, ['queued', 'running'], true)) {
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
            if ($mr) {
                $client = new GitLabClient($binding);
                $state = new GitLabState($binding, $client);
                if ($actor && ! $client->canRequestReview($actor)) {
                    $this->finish($run, error: 'The GitLab author can no longer request reviews.');

                    return;
                }
                $fresh = $state->refresh($mr->iid);
                if (($run->input['delayed'] ?? false) && ($fresh->state !== 'opened' || $fresh->refs != $run->input['gitlab_refs'])) {
                    $this->finish($run, error: 'The delayed merge request review was superseded.');

                    return;
                }
                $state->discussions($fresh);
            }
            $git = ($mr || $run->source_path === '') ? (new GitLabMirror())->open($binding, $mr?->iid) : new GitRepository($run->source_path);
            $history = $ai && $policy['include_history'] ? (new RepositoryMemory())->entries(
                $repository, $mr?->id, $git->changedPaths($run->base_sha, $run->head_sha),
            ) : [];
            $index = new IndexStore(DB::connection()->getPdo(), 'repository:'.$repository->id);
            $reviewer = $ai ? $providers->reviewer($repository->organization, $policy) : null;
            $result = (new ReviewEngine($reviewer, $index))->review(
                $git, $run->base_sha, $run->head_sha, ai: $ai, security: $security,
                contextBudget: min($run->input['context_budget'], ReviewPolicy::contextBudget($policy['review_depth'])), history: $history, pinnedBase: true,
                rules: $policy['review_rules'], scanners: $policy['scanners'], deadline: $deadline,
                mayReview: fn () => $this->aiStillAllowed($run, $repository, $policy, $binding?->id, $providers),
            );
            if ($ai && ! $reviewer && $result['stages']['ai'] === 'unavailable') {
                $result['errors']['ai'] = 'Ask a workspace administrator to configure a permitted provider in Workspace settings → AI providers.';
            }
            $result['versions']['policy'] = ReviewPolicy::revision($policy);
            if ($mr && $actor && ! $client->canRequestReview($actor)) {
                $this->finish($run, error: 'The GitLab author can no longer request reviews.');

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
            if (! $repository || ! $current || ! in_array($current->status, ['queued', 'running'], true)) {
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

    private function aiStillAllowed(ReviewRun $run, Repository $repository, array $policy, ?string $binding, ProviderRegistry $providers): bool
    {
        $fresh = Repository::query()->with(['organization', 'team', 'gitlab'])->find($repository->id);
        if (! $fresh || ! $this->authorized($run, $fresh)
            || (($run->gitlab_merge_request_id || $run->source_path === '') && (! $fresh->gitlab?->active || $fresh->gitlab->id !== $binding))) {
            return false;
        }

        $current = ReviewPolicy::effective($fresh)['values'];
        $fields = array_fill_keys(['ai_profile', 'review_depth', 'review_rules', 'include_history'], true);
        $providerFields = array_fill_keys(['ai_provider', 'ai_model', 'ai_base_url', 'ai_api_key'], true);

        return ($run->trigger !== 'gitlab_auto' || ($current['automatic_ai']
                && ReviewPolicy::eligibleMergeRequest($current, $run->mergeRequest->target_branch, $run->mergeRequest->labels)))
            && $providers->isAvailable($fresh->organization, $current)
            && array_intersect_key($policy, $fields) === array_intersect_key($current, $fields)
            && array_intersect_key($repository->organization->getRawOriginal(), $providerFields)
                === array_intersect_key($fresh->organization->getRawOriginal(), $providerFields);
    }
}
