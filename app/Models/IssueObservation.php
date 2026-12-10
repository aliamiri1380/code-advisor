<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class IssueObservation extends Model
{
    protected $fillable = ['review_run_id', 'finding', 'classification'];

    protected function casts(): array
    {
        return ['finding' => 'array'];
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(ReviewRun::class, 'review_run_id');
    }
}
