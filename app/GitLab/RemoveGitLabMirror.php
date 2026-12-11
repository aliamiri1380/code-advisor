<?php

namespace App\GitLab;

use App\Models\GitLabConnection;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class RemoveGitLabMirror implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 30;

    public function __construct(public readonly string $connectionId) {}

    public function handle(GitLabMirror $mirror): void
    {
        if (GitLabConnection::query()->whereKey($this->connectionId)->doesntExist()) {
            $mirror->remove($this->connectionId);
        }
    }
}
