<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class ReviewRun extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected $hidden = ['source_path', 'input', 'requested_by', 'trigger_key', 'progress'];

    protected function casts(): array
    {
        return ['dashboard_visible' => 'boolean', 'cli_visible' => 'boolean', 'verified' => 'boolean', 'input' => 'array',
            'result' => 'array', 'policy' => 'array', 'progress' => 'encrypted:array'];
    }

    public function repository(): BelongsTo
    {
        return $this->belongsTo(Repository::class);
    }

    public function mergeRequest(): BelongsTo
    {
        return $this->belongsTo(GitLabMergeRequest::class, 'gitlab_merge_request_id');
    }
}
