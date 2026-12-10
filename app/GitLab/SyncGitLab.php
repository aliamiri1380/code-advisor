<?php

namespace App\GitLab;

use App\Models\GitLabConnection;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class SyncGitLab implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public function __construct(public readonly string $connectionId) {}

    public function handle(): void
    {
        $connection = GitLabConnection::query()->where('active', true)->find($this->connectionId);
        if (! $connection) {
            return;
        }
        $start = now();
        $client = new GitLabClient($connection);
        $state = new GitLabState($connection, $client);
        $query = ['scope' => 'all', 'order_by' => 'updated_at', 'sort' => 'asc'];
        if ($connection->synced_at) {
            $query['updated_after'] = $connection->synced_at->subMinutes(2)->toIso8601String();
        }
        foreach ($client->pages($client->project('/merge_requests'), $query) as $item) {
            $iid = (int) ($item['iid'] ?? 0);
            if ($iid > 0) {
                $state->discussions($state->refresh($iid));
            }
        }
        if ($connection->synced_at) {
            $older = $connection->mergeRequests()->where('notes_synced_at', '<', now()->subDay())->orderBy('notes_synced_at')->limit(20)->get();
            foreach ($older as $mr) {
                $state->discussions($mr);
            }
        }
        $connection->update(['synced_at' => $start]);
    }
}
