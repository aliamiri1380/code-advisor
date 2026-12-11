<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Workspace\Access;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class MemberController
{
    public function index(Request $request): JsonResponse
    {
        return response()->json($this->members($request)->join('users', 'users.id', '=', 'workspace_members.user_id')
            ->get(['workspace_members.id', 'workspace_members.role', 'users.email', 'users.name']));
    }

    public function store(Request $request): JsonResponse
    {
        return DB::transaction(function () use ($request): JsonResponse {
            $scope = $this->scope($request, lockRepository: true);
            $input = $request->validate(['email' => 'required|email|max:255', 'role' => ['required', Rule::in(array_keys(Access::ROLES))]]);
            $user = User::query()->where('email', strtolower($input['email']))->first();
            if (! $user) {
                throw ValidationException::withMessages(['email' => 'No CodeAdvisor account matches this email.']);
            }
            DB::table('workspace_members')->upsert([$scope + ['user_id' => $user->id, 'role' => $input['role']]],
                ['organization_id', 'user_id', 'scope', 'scope_id'], ['role']);
            $grant = DB::table('workspace_members')->where($scope)->where('user_id', $user->id)->first();

            return response()->json(['id' => $grant->id, 'email' => $user->email, 'name' => $user->name, 'role' => $grant->role], 201);
        }, 3);
    }

    public function destroy(Request $request): Response
    {
        abort_unless($this->members($request)->where('id', (int) $request->route('member'))->delete() === 1, 404);

        return response()->noContent();
    }

    private function members(Request $request): Builder
    {
        return DB::table('workspace_members')->where($this->scope($request));
    }

    private function scope(Request $request, bool $lockRepository = false): array
    {
        $organization = (int) $request->route('organization');
        if ($id = $request->route('repository')) {
            Access::repository($request->user(), $organization, $id, 'admin', lockForUpdate: $lockRepository);
            $type = 'repository';
        } elseif ($id = $request->route('team')) {
            Access::team($request->user(), $organization, $id, 'admin');
            $type = 'team';
        } else {
            Access::organization($request->user(), $organization, 'admin');
            $id = $organization;
            $type = 'organization';
        }

        return ['organization_id' => $organization, 'scope' => $type, 'scope_id' => (int) $id];
    }
}
