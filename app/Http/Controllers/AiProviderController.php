<?php

namespace App\Http\Controllers;

use App\Models\Organization;
use App\Reviews\OpenAiEndpoint;
use App\Reviews\ProviderRegistry;
use App\Workspace\Access;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class AiProviderController
{
    public function update(Request $request, int $organization): JsonResponse
    {
        $scope = Access::organization($request->user(), $organization, 'admin');
        $data = $request->validate([
            'provider' => ['required', Rule::in(ProviderRegistry::WORKSPACE_PROVIDERS)],
            'model' => ['required', 'string', 'max:150', 'regex:~\A[a-zA-Z0-9][a-zA-Z0-9._:/-]*\z~', 'different:api_key'],
            'api_key' => ['required', 'string', 'max:1024', 'regex:/\A[\x21-\x7e]+\z/'],
            'base_url' => ['nullable', 'prohibited_unless:provider,openai', 'string', 'max:'.OpenAiEndpoint::MAX_LENGTH, 'different:api_key'],
        ], attributes: ['api_key' => 'API key', 'model' => 'model ID', 'base_url' => 'provider base URL']);

        $baseUrl = null;
        if (($data['base_url'] ?? null) !== null) {
            try {
                $endpoint = OpenAiEndpoint::parse($data['base_url']);
                $endpoint->pinnedAddress();
                $baseUrl = $endpoint->url;
            } catch (RuntimeException $error) {
                throw ValidationException::withMessages(['base_url' => $error->getMessage()]);
            }
        }

        // Change the endpoint and its credential together.
        Organization::query()->whereKey($scope->id)->update([
            'ai_provider' => $data['provider'], 'ai_model' => $data['model'], 'ai_base_url' => $baseUrl,
            'ai_api_key' => Crypt::encryptString($data['api_key']),
        ]);

        return response()->json([
            'provider' => $data['provider'], 'model' => $data['model'],
            ...($baseUrl === null ? [] : ['base_url' => $baseUrl]),
        ]);
    }

    public function destroy(Request $request, int $organization): Response
    {
        $scope = Access::organization($request->user(), $organization, 'admin');
        Organization::query()->whereKey($scope->id)->update([
            'ai_provider' => null, 'ai_model' => null, 'ai_base_url' => null, 'ai_api_key' => null,
        ]);

        return response()->noContent();
    }
}
