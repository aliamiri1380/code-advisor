<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class GitLabNote extends Model
{
    protected $table = 'gitlab_notes';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['codeadvisor' => 'boolean', 'resolved' => 'boolean', 'position' => 'array', 'revisions' => 'array', 'posted_at' => 'datetime'];
    }
}
