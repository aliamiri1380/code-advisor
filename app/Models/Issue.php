<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

final class Issue extends Model
{
    public const UNRESOLVED = ['open', 'reintroduced', 'under_investigation', 'accepted_risk'];

    protected $fillable = ['fingerprint', 'status', 'dashboard_status', 'acknowledged', 'latest_finding', 'anchor_finding', 'anchor_sha', 'resolved_sha'];

    protected function casts(): array
    {
        return ['acknowledged' => 'boolean', 'latest_finding' => 'array', 'anchor_finding' => 'array'];
    }

    public function observations(): HasMany
    {
        return $this->hasMany(IssueObservation::class);
    }

    public function latestVisibleObservation(): HasOne
    {
        return $this->hasOne(IssueObservation::class)->ofMany(['id' => 'max'], function ($query): void {
            $query->whereHas('run', fn ($run) => $run->where('dashboard_visible', true));
        });
    }
}
