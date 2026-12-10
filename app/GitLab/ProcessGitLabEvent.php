<?php

namespace App\GitLab;

use App\Models\GitLabEvent;
use App\Models\Repository;
use App\Reviews\ReviewPolicy;
use App\Reviews\RunReview;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;

final class ProcessGitLabEvent implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public array $backoff = [5, 20];

    public function __construct(public readonly int $eventId) {}

    public function handle(): void
    {
        $event = GitLabEvent::query()->with('connection.repository.organization')->find($this->eventId);
        if (! $event || $event->processed_at || ! $event->connection->active) {
            return;
        }
        $connection = $event->connection;
        $client = new GitLabClient($connection);
        $state = new GitLabState($connection, $client);
        $eventInput = $event->input;
        $mr = $state->refresh($eventInput['iid'], requireRefs: isset($eventInput['command'])
            || in_array($eventInput['action'] ?? '', ['open', 'reopen', 'update'], true));
        $state->discussions($mr);
        $manual = $eventInput['kind'] === 'note';
        $authorized = ! $manual || (($eventInput['command'] ?? null) && $eventInput['note'] > 0 && $client->canRequestReview($eventInput['actor']));

        DB::transaction(function () use ($event, $eventInput, $connection, $mr, $manual, $authorized): void {
            $repo = Repository::query()->lockForUpdate()->findOrFail($connection->repository_id);
            $current = GitLabEvent::query()->lockForUpdate()->findOrFail($event->id);
            if ($current->processed_at) {
                return;
            }
            $current->update(['processed_at' => now()]);
            if (! $authorized || ! $mr->refs || ! $connection->fresh()?->active) {
                return;
            }
            $policy = ReviewPolicy::effective($repo)['values'];
            $refs = $mr->refs;
            $merged = ! $manual && $mr->state === 'merged' && ($eventInput['action'] ?? '') === 'merge'
                && $mr->merge_sha && str_replace('refs/heads/', '', $repo->target) === $mr->target_branch && $policy['automatic_security'];
            if ($mr->state !== 'opened' && ! $merged) {
                return;
            }
            if ($merged) {
                $refs['head_sha'] = $mr->merge_sha;
            }
            if (! $manual && ! $merged && (! in_array($eventInput['action'], ['open', 'reopen', 'update'], true)
                || (($eventInput['head'] ?? null) && $refs['head_sha'] !== $eventInput['head'])
                || ! ReviewPolicy::eligibleMergeRequest($policy, $mr->target_branch, $mr->labels))) {
                return;
            }
            $ai = $manual ? $eventInput['command'] === 'review' : (! $merged && $policy['automatic_ai']);
            $security = $manual ? $eventInput['command'] === 'scan' : $policy['automatic_security'];
            if (! $ai && ! $security) {
                return;
            }
            $budget = ReviewPolicy::contextBudget($policy['review_depth']);
            $key = $manual ? ['note', $mr->id, $eventInput['note']] : [$merged ? 'merge' : 'mr', $mr->id, $refs, $ai, $security, $budget];
            $last = $mr->runs()->where('trigger', 'gitlab_auto')->latest('id')->first();
            $notBefore = ! $manual && ! $merged && $last ? $last->created_at->copy()->addMinutes($policy['frequency_minutes']) : now();
            $run = $repo->runs()->firstOrCreate(['trigger_key' => hash('sha256', json_encode($key, JSON_THROW_ON_ERROR))], [
                'requested_by' => $repo->organization->owner_id, 'status' => 'queued',
                'base_sha' => $refs['base_sha'], 'head_sha' => $refs['head_sha'], 'source_path' => $repo->source_path ?? '',
                'gitlab_merge_request_id' => $mr->id,
                'trigger' => $manual ? 'gitlab_manual' : ($merged ? 'gitlab_merge' : 'gitlab_auto'), 'policy' => $policy,
                'input' => [
                    'ai' => $ai, 'security' => $security, 'context_budget' => $budget, 'gitlab_refs' => $refs,
                    'gitlab_actor' => $manual ? $eventInput['actor'] : null,
                    'delayed' => $notBefore->isFuture(),
                ],
                'dashboard_visible' => $policy['dashboard'], 'cli_visible' => $policy['cli'],
            ]);
            if ($run->wasRecentlyCreated) {
                Bus::dispatch((new RunReview($run->id))->delay($notBefore));
            }
        }, 3);
    }
}
