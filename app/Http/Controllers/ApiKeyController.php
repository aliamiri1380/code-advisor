<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

final class ApiKeyController
{
    public function index(Request $request): JsonResponse
    {
        return response()->json($request->user()->tokens()->latest('id')->get()->map(fn (PersonalAccessToken $token): array => $this->payload($token)));
    }

    public function store(Request $request): JsonResponse
    {
        $input = $request->validate([
            'name' => ['required', 'string', 'max:100', 'regex:/\S/', 'not_regex:/[\x00-\x1f\x7f]/'],
            'scope' => ['required', Rule::in(['read', 'write'])],
            'expires_at' => ['required', 'date'],
        ]);
        $expires = $this->expiry($input['expires_at']);
        if ($expires->lte(now())) {
            throw ValidationException::withMessages(['expires_at' => 'Choose an expiry date in the future.']);
        }
        if ($expires->gt(now()->addYears(10))) {
            throw ValidationException::withMessages(['expires_at' => 'Choose an expiry date within ten years.']);
        }
        $abilities = $input['scope'] === 'write' ? ['read', 'write'] : ['read'];
        $created = $request->user()->createToken(trim($input['name']), $abilities, $expires);
        $created->accessToken->forceFill(['name' => trim($input['name'])])->saveQuietly();

        return response()->json([
            'key' => $this->payload($created->accessToken->refresh()),
            'token' => $created->plainTextToken,
        ], 201, ['Cache-Control' => 'no-store, private', 'Pragma' => 'no-cache']);
    }

    public function destroy(Request $request, int $apiKey): Response
    {
        $token = $request->user()->tokens()->whereKey($apiKey)->firstOrFail();
        $token->delete();

        return response()->noContent();
    }

    private function expiry(string $value): Carbon
    {
        $value = trim($value);

        return preg_match('/\A\d{4}-\d{2}-\d{2}\z/D', $value)
            ? Carbon::createFromFormat('Y-m-d', $value, config('app.timezone'))->endOfDay()
            : Carbon::parse($value);
    }

    private function payload(PersonalAccessToken $token): array
    {
        $abilities = is_array($token->abilities) ? $token->abilities : [];

        return [
            'id' => $token->id,
            'name' => $token->name,
            'scope' => in_array('write', $abilities, true) ? 'write' : 'read',
            'abilities' => $abilities,
            'expires_at' => $token->expires_at?->toIso8601String(),
            'expired' => $token->expires_at?->isPast() ?? true,
            'last_used_at' => $token->last_used_at?->toIso8601String(),
            'created_at' => $token->created_at?->toIso8601String(),
        ];
    }
}
