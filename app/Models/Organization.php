<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class Organization extends Model
{
    protected $fillable = ['name', 'settings'];

    protected $hidden = ['ai_api_key'];

    protected function casts(): array
    {
        return ['settings' => 'array', 'ai_api_key' => 'encrypted'];
    }

    public function teams(): HasMany
    {
        return $this->hasMany(Team::class);
    }

    public function repositories(): HasMany
    {
        return $this->hasMany(Repository::class);
    }
}
