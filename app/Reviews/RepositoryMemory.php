<?php

namespace App\Reviews;

use App\Models\GitLabNote;
use App\Models\Issue;
use App\Models\Repository;
use Illuminate\Support\Facades\DB;

final class RepositoryMemory
{
    public function entries(Repository $repo, ?int $mr = null, array $paths = [], bool $cli = false): array
    {
        $issues = $repo->issues();
        if ($cli) {
            $issues->whereHas('observations.run', fn ($run) => $run->where('cli_visible', true));
        }
        $recent = (clone $issues)->latest('updated_at')->limit(240)->get();
        if ($paths) {
            $recent = $recent->merge((clone $issues)->whereIn('latest_finding->path', array_slice($paths, 0, 100))->limit(160)->get());
        }
        $decisions = DB::table('issue_events')->whereIn('id', DB::table('issue_events')->selectRaw('max(id)')
            ->whereIn('issue_id', $recent->modelKeys())->whereNotNull('user_id')->whereNotNull('reason')->groupBy('issue_id'))
            ->pluck('reason', 'issue_id');
        $history = $recent->map(function (Issue $issue) use ($decisions, $cli): array {
            $finding = $issue->latest_finding;
            $status = $issue->status;
            if ($cli) {
                $observation = $issue->observations()->whereHas('run', fn ($run) => $run->where('cli_visible', true))->latest('id')->first();
                $finding = $observation?->finding ?? [];
                $status = $observation?->classification ?? '';
            }

            return [...$finding, 'status' => $status, 'acknowledged' => $issue->acknowledged,
                'decision' => $decisions[$issue->id] ?? '', 'reference' => 'Issue #'.$issue->id];
        })->all();
        if (! ($binding = $repo->gitlab)) {
            return $history;
        }
        $threads = GitLabNote::query()->whereIn('gitlab_merge_request_id', $binding->mergeRequests()->select('id'))->where('codeadvisor', false);
        $notes = (clone $threads)->latest('updated_at')->limit(200)->get();
        if ($mr) {
            $notes = $notes->merge((clone $threads)->where('gitlab_merge_request_id', $mr)->latest('id')->limit(80)->get());
        }
        $numbers = $binding->mergeRequests()->whereIn('id', $notes->pluck('gitlab_merge_request_id'))->pluck('iid', 'id');

        return [...$history, ...$notes->map(fn (GitLabNote $note) => [
            'path' => $note->position['new_path'] ?? $note->position['old_path'] ?? '', 'title' => 'GitLab discussion',
            'status' => $note->resolved ? 'thread resolved' : 'thread open', 'description' => $note->body,
            'decision' => $note->decision, 'priority' => ($note->gitlab_merge_request_id === $mr ? 8 : 0) + ($note->decision ? 5 : 0),
            'reference' => '!'.$numbers[$note->gitlab_merge_request_id].' / note '.$note->remote_id,
        ])->all()];
    }
}
