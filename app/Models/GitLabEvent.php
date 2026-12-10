<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class GitLabEvent extends Model
{
    protected $table = 'gitlab_events';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['input' => 'array', 'processed_at' => 'datetime'];
    }

    public function connection(): BelongsTo
    {
        return $this->belongsTo(GitLabConnection::class, 'gitlab_connection_id');
    }
}
