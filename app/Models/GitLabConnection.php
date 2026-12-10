<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class GitLabConnection extends Model
{
    use HasUuids;

    protected $table = 'gitlab_connections';

    protected $guarded = ['id'];

    protected $hidden = ['read_token', 'write_token', 'webhook_hash', 'writer_id'];

    protected function casts(): array
    {
        return ['read_token' => 'encrypted', 'write_token' => 'encrypted', 'active' => 'boolean', 'synced_at' => 'datetime'];
    }

    public function repository(): BelongsTo
    {
        return $this->belongsTo(Repository::class);
    }

    public function mergeRequests(): HasMany
    {
        return $this->hasMany(GitLabMergeRequest::class, 'gitlab_connection_id');
    }
}
