<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class CliToken extends Model
{
    use HasUuids;

    protected $fillable = ['repository_id', 'user_id', 'name', 'hash'];

    protected $hidden = ['hash'];

    public function repository(): BelongsTo
    {
        return $this->belongsTo(Repository::class);
    }
}
