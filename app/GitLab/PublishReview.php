<?php

namespace App\GitLab;

use App\Models\ReviewRun;
use App\Reviews\ReviewPolicy;
use App\Workspace\Access;
use CodeAdvisor\Review\GitPatch;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

final class PublishReview implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 30;

    public function __construct(public readonly string $runId) {}

    public function handle(): void
    {
        Cache::lock('gitlab-publication:'.$this->runId, 150)->get(function (): void {
            $run = ReviewRun::query()->with('mergeRequest.connection', 'repository')->find($this->runId);
            if (! $run || $run->gitlab_status !== 'pending') {
                return;
            }
            try {
                $run->update(['gitlab_status' => $this->publish($run)]);
            } catch (RuntimeException $error) {
                if ($this->job?->getConnectionName() !== 'sync') {
                    throw $error;
                }
                $this->failed($error);
            }
        });
    }

    public function failed(?Throwable $error): void
    {
        ReviewRun::query()->whereKey($this->runId)->where('gitlab_status', 'pending')->update(['gitlab_status' => 'failed']);
    }

    private function publish(ReviewRun $run): string
    {
        $mr = $run->mergeRequest;
        $binding = $mr?->connection;
        $policy = $this->allowedPolicy($run);
        if (! $binding?->active || ! $binding->write_token || $binding->repository_id !== $run->repository_id
            || ! GitLabOrigin::parse($binding->origin) || ! ($policy['gitlab'] ?? false)) {
            return 'skipped';
        }
        $client = new GitLabClient($binding);
        $resource = $client->project('/merge_requests/'.$mr->iid);
        $pinned = $run->input['gitlab_refs'];
        $remote = $client->get($resource);
        if (($remote['state'] ?? null) !== 'opened' || GitLabState::refs($remote['diff_refs'] ?? []) != $pinned) {
            return 'stale';
        }
        $findings = array_filter($run->result['findings'], fn ($finding) => match ($finding['source']) {
            'ai' => $policy['gitlab_ai'], 'security' => $policy['gitlab_security'], default => false,
        });
        $messages = [];
        if ($policy['gitlab_summary'] && ($policy['gitlab_ai'] || $policy['gitlab_security'])) {
            $summary = ['**CodeAdvisor review** · `'.substr($run->head_sha, 0, 12).'`'];
            foreach (['ai' => 'AI', 'security' => 'Security'] as $key => $label) {
                if ($policy['gitlab_'.$key]) {
                    $summary[] = $label.': '.$run->result['stages'][$key];
                }
            }
            if ($policy['gitlab_ai'] && $run->result['stages']['ai'] !== 'skipped') {
                $context = $run->result['context'] ?? [];
                if (isset($context['changed_reviewed'])) {
                    $coverage = sprintf('Full diff read for %d/%d changed files', $context['changed_reviewed'], $context['changed']);
                    $coverage .= isset($context['concluded_batches'])
                        ? sprintf(' · %d/%d batches returned a final review', $context['concluded_batches'], $context['change_batches'])
                        : sprintf(' · %d/%d diff batches read', $context['reviewed_batches'], $context['change_batches']);
                    if (! empty($context['verification_pending'])) {
                        $coverage .= sprintf(' · %d unverified candidate(s)', $context['verification_pending']);
                    }
                    if (! empty($context['context_pending'])) {
                        $coverage .= ' · '.self::text($run->result['errors']['ai'] ?? 'Context incomplete: requested code could not be checked.');
                    }
                    $summary[] = $coverage;
                } elseif ($run->result['summary']) {
                    $summary[] = self::text($run->result['summary']);
                }
            }
            foreach ($findings as $finding) {
                $summary[] = '- '.self::text($finding['title']).' ('.self::text($finding['path']).':'.$finding['line'].')';
            }
            $messages['summary'] = ['body' => implode("\n\n", $summary)];
        }
        if ($policy['gitlab_inline'] && $findings) {
            $paths = array_fill_keys(array_column($findings, 'path'), true);
            $diffs = [];
            foreach ($client->pages($resource.'/diffs') as $diff) {
                if (isset($paths[$diff['new_path'] ?? '']) && is_string($diff['diff'] ?? null)) {
                    $diffs[$diff['new_path']] = $diff;
                }
            }
            foreach ($findings as $finding) {
                $diff = $diffs[$finding['path']] ?? null;
                if (! $diff || $finding['classification'] === 'resolved' || ! isset(iterator_to_array(GitPatch::additions($diff['diff']))[$finding['line']])) {
                    continue;
                }
                $messages['issue:'.$finding['issue_id']] = [
                    'body' => '**CodeAdvisor · '.self::text($finding['title'])."**\n\n".self::text($finding['description']),
                    'position' => $pinned + [
                        'position_type' => 'text', 'old_path' => $diff['old_path'], 'new_path' => $diff['new_path'], 'new_line' => $finding['line'],
                    ],
                ];
            }
        }
        if ($messages === []) {
            return 'skipped';
        }
        $posted = [];
        foreach ($client->pages($resource.'/discussions') as $thread) {
            foreach ($thread['notes'] ?? [] as $note) {
                if ((int) ($note['author']['id'] ?? 0) === $binding->writer_id
                    && preg_match('/<!-- codeadvisor:([a-f0-9]{64}) -->/', $note['body'] ?? '', $match)) {
                    $posted[$match[1]] = true;
                }
            }
        }
        $actor = $run->input['gitlab_actor'] ?? null;
        foreach ($messages as $key => $message) {
            $marker = hash('sha256', $run->id.':'.$key);
            if (! isset($posted[$marker])) {
                $remote = $client->get($resource);
                if (($remote['state'] ?? null) !== 'opened' || GitLabState::refs($remote['diff_refs'] ?? []) != $pinned) {
                    return 'stale';
                }
                if ($actor && ! $client->canRequestReview($actor)) {
                    return 'skipped';
                }
                $current = $binding->fresh();
                if (! $current?->active || $current->repository_id !== $binding->repository_id || $current->origin !== $binding->origin
                    || $current->project_id !== $binding->project_id || $current->writer_id !== $binding->writer_id
                    || $current->read_token !== $binding->read_token || $current->write_token !== $binding->write_token
                    || array_diff_key(array_filter($policy), array_filter($this->allowedPolicy($run)))) {
                    return 'skipped';
                }
                $message['body'] .= "\n\n<!-- codeadvisor:$marker -->";
                $client->post($resource.'/discussions', $message);
            }
        }

        return 'published';
    }

    private function allowedPolicy(ReviewRun $run): array
    {
        $repository = $run->repository()->with(['organization', 'team'])->first();
        if (! $repository || ! Access::allows($run->requested_by, $repository->organization, 'reviewer', $repository->team_id, $repository->id)) {
            return [];
        }
        $current = ReviewPolicy::effective($repository)['values'];
        $allowed = [];
        foreach (['gitlab', 'gitlab_ai', 'gitlab_security', 'gitlab_inline', 'gitlab_summary'] as $flag) {
            $allowed[$flag] = ($run->policy[$flag] ?? false) && $current[$flag];
        }

        return $allowed;
    }

    private static function text(string $value): string
    {
        return strtr($value, ['\\' => '\\\\', '<' => '&lt;', '>' => '&gt;', '@' => '@​', '[' => '\\[', ']' => '\\]',
            '*' => '\\*', '`' => '\\`', '_' => '\\_', "\n" => ' ']);
    }
}
