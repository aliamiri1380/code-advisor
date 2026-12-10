<?php

namespace App\Reviews;

use App\Models\Issue;
use App\Models\Repository;
use App\Models\ReviewRun;
use CodeAdvisor\Review\ContextBuilder;
use CodeAdvisor\Review\Evidence;
use CodeAdvisor\Review\GitRepository;
use CodeAdvisor\Review\SecretScanner;
use Illuminate\Support\Facades\DB;

final class IssueTracker
{
    public function record(Repository $repo, ReviewRun $run, array $result, ?GitRepository $git = null, bool $onTarget = false): array
    {
        $findings = [];
        $observed = [];
        $renames = [];
        $candidates = $repo->issues()->latest('updated_at')->limit(500)->get();
        foreach ($result['findings'] as $finding) {
            $fingerprint = Evidence::fingerprint($finding);
            $issue = $repo->issues()->where('fingerprint', $fingerprint)->first();
            if (! $issue) {
                $matches = $candidates->filter(function (Issue $candidate) use ($git, $run, $finding, &$renames): bool {
                    $prior = $candidate->anchor_finding ?? $candidate->latest_finding;

                    return Evidence::matches($prior, $finding) && ($prior['path'] === $finding['path']
                        || ($git && $this->path($candidate, $git, $run->head_sha, $renames) === $finding['path']));
                });
                $issue = $matches->count() === 1 ? $matches->first() : null;
            }
            $issue ??= $repo->issues()->create(['fingerprint' => $fingerprint, 'latest_finding' => $finding]);
            $classification = $issue->wasRecentlyCreated && ! isset($observed[$issue->id]) ? 'new' : 'known';
            if ($classification === 'new') {
                $this->event($issue, $run, 'open');
                $candidates->push($issue);
            }
            if ($git && (! $issue->anchor_sha || ($onTarget && $git->isAncestor($issue->anchor_sha, $run->head_sha)))) {
                $anchor = $issue->anchor_finding;
                if (! $anchor || $anchor['source'] !== 'security' || $finding['source'] === 'security') {
                    $issue->fill(['anchor_sha' => $run->head_sha, 'anchor_finding' => $finding]);
                }
            }
            $issue->update(['latest_finding' => $finding]);
            $observed[$issue->id] = $issue;
            $findings[$issue->id.':'.$finding['source']] ??= $this->observe($issue, $run, $finding, $classification);
        }
        if ($git && $onTarget && in_array('credentials', $result['context']['scanners'] ?? [], true)
            && in_array($result['stages']['security'], ['completed', 'partial'], true)) {
            foreach ($this->reconcile($candidates->keyBy('id')->replace($observed)->all(), $run, $git, $renames) as $finding) {
                $findings[$finding['issue_id'].':'.$finding['source']] = $finding;
            }
        }

        return array_values($findings);
    }

    private function reconcile(array $issues, ReviewRun $run, GitRepository $git, array &$renames): iterable
    {
        $tree = null;
        foreach ($issues as $issue) {
            $anchor = $issue->anchor_finding;
            $resolved = $issue->status === 'resolved';
            $origin = $resolved ? $issue->resolved_sha : $issue->anchor_sha;
            if (! $origin || ! $anchor || $anchor['source'] !== 'security' || ! SecretScanner::isCredentialRule($anchor['rule'])
                || ! in_array($issue->status, ['open', 'under_investigation', 'resolved', 'reintroduced'], true)
                || $origin === $run->head_sha || ! $git->isAncestor($origin, $run->head_sha)) {
                continue;
            }
            $tree ??= $git->tree($run->head_sha);
            $path = $this->path($issue, $git, $run->head_sha, $renames);
            if (($tree[$path] ?? 0) > ContextBuilder::MAX_FILE_BYTES) {
                continue;
            }
            $text = isset($tree[$path]) ? $git->blob($run->head_sha, $path) : '';
            if (str_contains($text, "\0")) {
                continue;
            }
            $line = SecretScanner::locate($anchor, $text);
            if (($line !== null) !== $resolved) {
                continue;
            }
            $status = $resolved ? 'reintroduced' : 'resolved';
            $issue->update(['status' => $status, 'resolved_sha' => $resolved ? null : $run->head_sha]
                + ($run->dashboard_visible ? ['dashboard_status' => $status] : []));
            $this->event($issue, $run, $status);

            yield $this->observe($issue, $run, array_replace($anchor, ['path' => $path, 'line' => $line ?? $anchor['line']]), $status);
        }
    }

    private function path(Issue $issue, GitRepository $git, string $head, array &$renames): string
    {
        $path = ($issue->anchor_finding ?? $issue->latest_finding)['path'];
        $anchor = $issue->anchor_sha;
        if (! $anchor || $anchor === $head) {
            return $path;
        }
        $renames[$anchor] ??= $git->isAncestor($anchor, $head) ? $git->renamedPaths($anchor, $head) : [];

        return $renames[$anchor][$path] ?? $path;
    }

    private function observe(Issue $issue, ReviewRun $run, array $finding, string $classification): array
    {
        $observation = $issue->observations()->firstOrNew(['review_run_id' => $run->id]);
        $sources = array_values(array_unique([...($observation->finding['sources'] ?? []), $finding['source']]));
        $stored = array_replace($observation->finding ?? $finding, ['sources' => $sources]);
        if (in_array($classification, ['resolved', 'reintroduced'], true) || ! $observation->exists) {
            $observation->classification = $classification;
            $stored = $finding + ['sources' => $sources];
        }
        $observation->finding = $stored;
        $observation->save();

        return $finding + ['issue_id' => $issue->id, 'classification' => $observation->classification];
    }

    private function event(Issue $issue, ReviewRun $run, string $action): void
    {
        DB::table('issue_events')->insert([
            'issue_id' => $issue->id, 'review_run_id' => $run->id, 'commit_sha' => $run->head_sha,
            'action' => $action, 'created_at' => now(),
        ]);
    }
}
