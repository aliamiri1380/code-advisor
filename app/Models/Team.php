<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class Team extends Model
{
    protected $fillable = ['name', 'settings'];

    protected function casts(): array
    {
        return ['settings' => 'array'];
    }
}
