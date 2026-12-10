<?php

namespace App\GitLab;

use App\Models\GitLabConnection;
use App\Models\GitLabMergeRequest;
use CodeAdvisor\Review\ReviewText;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class GitLabState
{
    public function __construct(private readonly GitLabConnection $connection, private readonly GitLabClient $client) {}

    public function refresh(int $iid, bool $requireRefs = false): GitLabMergeRequest
    {
        $remote = $this->client->get($this->client->project('/merge_requests/'.$iid));
        if ((int) ($remote['iid'] ?? 0) !== $iid) {
            throw new RuntimeException('GitLab returned a different merge request.');
        }
        $refs = self::refs($remote['diff_refs'] ?? []);
        $state = ReviewText::clean($remote['state'] ?? 'unknown', 20);
        if ($requireRefs && $state === 'opened' && ! $refs) {
            throw new RuntimeException('GitLab has not prepared the merge request diff yet.');
        }
        $updated = isset($remote['updated_at']) ? Carbon::parse($remote['updated_at']) : null;
        $mergeSha = $remote['merge_commit_sha'] ?? $remote['squash_commit_sha'] ?? ($state === 'merged' ? ($refs['head_sha'] ?? null) : null);

        return DB::transaction(function () use ($iid, $remote, $refs, $state, $updated, $mergeSha): GitLabMergeRequest {
            GitLabConnection::query()->lockForUpdate()->findOrFail($this->connection->id);
            $mr = $this->connection->mergeRequests()->firstOrNew(['iid' => $iid]);
            if ($updated && $mr->remote_updated_at?->isAfter($updated)) {
                return $mr;
            }
            $mr->fill([
                'title' => ReviewText::clean($remote['title'] ?? '', 300), 'state' => $state,
                'target_branch' => ReviewText::clean($remote['target_branch'] ?? $this->connection->default_branch, 200),
                'labels' => array_map(fn ($label) => ReviewText::clean($label, 150), $remote['labels'] ?? []),
                'refs' => $refs ?: $mr->refs, 'remote_updated_at' => $updated ?? $mr->remote_updated_at,
                'merge_sha' => ReviewText::sha($mergeSha) ? $mergeSha : $mr->merge_sha,
            ])->save();

            return $mr;
        }, 3);
    }

    public function discussions(GitLabMergeRequest $mr): void
    {
        foreach ($this->client->pages($this->client->project("/merge_requests/{$mr->iid}/discussions")) as $thread) {
            foreach ($thread['notes'] ?? [] as $note) {
                $id = (int) ($note['id'] ?? 0);
                if (! $id || ($note['system'] ?? false)) {
                    continue;
                }
                $position = $note['position'] ?? null;
                if (is_array($position)) {
                    $position = array_intersect_key($position, array_flip(['old_path', 'new_path', 'old_line', 'new_line', 'base_sha', 'head_sha', 'start_sha']));
                    foreach (['old_path', 'new_path'] as $key) {
                        if (isset($position[$key])) {
                            $position[$key] = ReviewText::clean($position[$key], 500);
                        }
                    }
                }
                $author = (int) ($note['author']['id'] ?? 0);
                $body = ReviewText::clean($note['body'] ?? '', 12000);
                DB::transaction(function () use ($mr, $id, $note, $thread, $position, $author, $body): void {
                    GitLabMergeRequest::query()->lockForUpdate()->findOrFail($mr->id);
                    $record = $mr->notes()->firstOrNew(['remote_id' => $id]);
                    $resolved = (bool) ($note['resolved'] ?? false);
                    if ($record->exists && ($record->body !== $body || $record->position !== $position || $record->resolved !== $resolved)) {
                        $record->revisions = array_slice([...($record->revisions ?? []), [
                            'body' => $record->body, 'position' => $record->position,
                            'resolved' => $record->resolved, 'at' => $record->updated_at->toIso8601String(),
                        ]], -50);
                    }
                    $record->fill([
                        'thread' => ReviewText::clean($thread['id'] ?? '', 100), 'author_id' => $author ?: null,
                        'author' => ReviewText::clean($note['author']['name'] ?? '', 150), 'body' => $body,
                        'position' => $position, 'resolved' => $resolved,
                        'codeadvisor' => $record->codeadvisor || ($author && $author === $this->connection->writer_id && str_contains($body, '<!-- codeadvisor:')),
                        'posted_at' => isset($note['created_at']) ? Carbon::parse($note['created_at']) : null,
                    ])->save();
                }, 3);
            }
        }
        $mr->update(['notes_synced_at' => now()]);
    }

    public static function refs(array $value): ?array
    {
        $refs = array_intersect_key($value, array_flip(['base_sha', 'head_sha', 'start_sha']));
        ksort($refs);

        return count($refs) === 3 && array_filter($refs, ReviewText::sha(...)) === $refs ? $refs : null;
    }
}
