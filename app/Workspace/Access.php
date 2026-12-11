<?php

namespace App\Workspace;

use App\Models\Organization;
use App\Models\Repository;
use App\Models\Team;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

final class Access
{
    public const ROLES = ['viewer' => 1, 'reviewer' => 2, 'admin' => 3];

    public static function organizations(User $user): Builder
    {
        return Organization::query()->where(fn ($query) => $query->where('owner_id', $user->id)
            ->orWhereIn('id', DB::table('workspace_members')->where('user_id', $user->id)->select('organization_id')));
    }

    public static function organization(User $user, int $id, string $required = 'viewer'): Organization
    {
        $org = self::organizations($user)->findOrFail($id);
        if ($required !== 'viewer') {
            abort_unless(self::allows($user->id, $org, $required), 403);
        }

        return $org;
    }

    public static function repositories(User $user, Organization $org): HasMany
    {
        $repositories = $org->repositories();
        if (self::allows($user->id, $org, 'viewer')) {
            return $repositories;
        }
        $scopes = DB::table('workspace_members')->where('organization_id', $org->id)->where('user_id', $user->id);

        return $repositories->where(fn ($query) => $query
            ->whereIn('id', (clone $scopes)->where('scope', 'repository')->select('scope_id'))
            ->orWhereIn('team_id', (clone $scopes)->where('scope', 'team')->select('scope_id')));
    }

    public static function teams(User $user, Organization $org): HasMany
    {
        $teams = $org->teams();
        if (self::allows($user->id, $org, 'viewer')) {
            return $teams;
        }

        return $teams->where(fn ($query) => $query->whereIn('id', self::repositories($user, $org)->select('team_id')->getQuery())
            ->orWhereIn('id', DB::table('workspace_members')->where('organization_id', $org->id)->where('user_id', $user->id)
                ->where('scope', 'team')->select('scope_id')));
    }

    public static function team(User $user, int $organization, int $id, string $required = 'viewer'): Team
    {
        $org = self::organization($user, $organization);
        $team = self::teams($user, $org)->findOrFail($id);
        if ($required !== 'viewer') {
            abort_unless(self::allows($user->id, $org, $required, $team->id), 403);
        }

        return $team;
    }

    public static function repository(User $user, int $organization, int $id, string $required = 'viewer', bool $lockForUpdate = false): Repository
    {
        $org = self::organization($user, $organization);
        $repositories = self::repositories($user, $org)->with('team', 'organization', 'gitlab');
        if ($lockForUpdate) {
            $repositories->lockForUpdate();
        }
        $repo = $repositories->findOrFail($id);
        abort_unless(self::allows($user->id, $org, $required, $repo->team_id, $repo->id), 403);

        return $repo;
    }

    public static function allows(int $user, Organization $org, string $required, ?int $team = null, ?int $repo = null): bool
    {
        return (self::ROLES[self::role($user, $org, $team, $repo)] ?? 0) >= self::ROLES[$required];
    }

    public static function role(int $user, Organization $org, ?int $team = null, ?int $repo = null): ?string
    {
        if ($org->owner_id === $user) {
            return 'admin';
        }
        $roles = DB::table('workspace_members')->where('organization_id', $org->id)->where('user_id', $user)
            ->where(function ($query) use ($team, $repo): void {
                $query->where('scope', 'organization');
                if ($team !== null) {
                    $query->orWhere(fn ($grant) => $grant->where('scope', 'team')->where('scope_id', $team));
                }
                if ($repo !== null) {
                    $query->orWhere(fn ($grant) => $grant->where('scope', 'repository')->where('scope_id', $repo));
                }
            })->pluck('role');

        return $roles->sortByDesc(fn ($role) => self::ROLES[$role] ?? 0)->first();
    }
}
