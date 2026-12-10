<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class GitLabMergeRequest extends Model
{
    protected $table = 'gitlab_merge_requests';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['refs' => 'array', 'labels' => 'array', 'remote_updated_at' => 'datetime', 'notes_synced_at' => 'datetime'];
    }

    public function connection(): BelongsTo
    {
        return $this->belongsTo(GitLabConnection::class, 'gitlab_connection_id');
    }

    public function runs(): HasMany
    {
        return $this->hasMany(ReviewRun::class, 'gitlab_merge_request_id');
    }

    public function notes(): HasMany
    {
        return $this->hasMany(GitLabNote::class, 'gitlab_merge_request_id');
    }
}
