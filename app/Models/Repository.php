<?php

namespace App\Models;

use Closure;
use CodeAdvisor\Review\IndexStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

final class Repository extends Model
{
    protected $fillable = ['name', 'team_id', 'target', 'settings'];

    protected $hidden = ['source_path'];

    protected $appends = ['source_ready'];

    protected function casts(): array
    {
        return ['settings' => 'array'];
    }

    public function getSourceReadyAttribute(): bool
    {
        return $this->source_path !== null || ($this->gitlab?->active ?? false);
    }

    public function reviewIndex(): IndexStore
    {
        $connection = $this->getConnection();
        $id = $this->getKey();

        return new IndexStore($connection->getPdo(), "repository:$id", function (Closure $write) use ($connection, $id): void {
            // Hold the same row lock as repository deletion while persisting an index batch.
            $connection->transaction(function () use ($connection, $id, $write): void {
                if ($connection->table('repositories')->where('id', $id)->lockForUpdate()->first(['id'])) {
                    $write();
                }
            }, 3);
        });
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function gitlab(): HasOne
    {
        return $this->hasOne(GitLabConnection::class);
    }

    public function runs(): HasMany
    {
        return $this->hasMany(ReviewRun::class);
    }

    public function issues(): HasMany
    {
        return $this->hasMany(Issue::class);
    }
}
