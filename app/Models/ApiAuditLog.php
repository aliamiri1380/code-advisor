<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class ApiAuditLog extends Model
{
    public $timestamps = false;

    protected $fillable = ['user_id', 'personal_access_token_id', 'action', 'repository_id', 'outcome', 'status_code', 'ip_address', 'metadata', 'created_at'];

    protected function casts(): array
    {
        return ['metadata' => 'array', 'created_at' => 'datetime'];
    }

    public static function record(?int $userId, ?int $tokenId, string $action, string $outcome, ?int $status = null, ?int $repositoryId = null, array $metadata = []): void
    {
        self::query()->create([
            'user_id' => $userId,
            'personal_access_token_id' => $tokenId,
            'action' => mb_substr($action, 0, 100),
            'repository_id' => $repositoryId,
            'outcome' => $outcome,
            'status_code' => $status,
            'ip_address' => request()?->ip(),
            'metadata' => $metadata === [] ? null : $metadata,
            'created_at' => now(),
        ]);
    }
}
