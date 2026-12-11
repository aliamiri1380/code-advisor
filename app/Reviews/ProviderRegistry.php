<?php

namespace App\Reviews;

use App\Models\Organization;
use CodeAdvisor\Review\AiReviewer;
use CodeAdvisor\Review\AnthropicReviewer;
use CodeAdvisor\Review\OpenAiReviewer;
use GuzzleHttp\ClientInterface;

final class ProviderRegistry
{
    public const WORKSPACE_PROVIDERS = ['openai', 'anthropic'];

    public function __construct(private readonly ?ClientInterface $http = null) {}

    public function available(Organization $organization): array
    {
        if ($organization->ai_provider !== null) {
            return ['default' => $organization->ai_model];
        }

        return array_map(fn ($item) => $item['model'], $this->sharedProfiles());
    }

    public function isAvailable(Organization $organization, array $policy): bool
    {
        $name = $policy['ai_profile'];

        return ($policy['allowed_profiles'] === null || in_array($name, $policy['allowed_profiles'], true))
            && isset($this->available($organization)[$name]);
    }

    public function reviewer(Organization $organization, array $policy): ?AiReviewer
    {
        if (! $this->isAvailable($organization, $policy)) {
            return null;
        }
        if ($organization->ai_provider !== null) {
            $key = $organization->ai_api_key;
            $baseUrl = $organization->ai_base_url;

            return match ($organization->ai_provider) {
                'openai' => new OpenAiReviewer(
                    $baseUrl ?? 'https://api.openai.com/v1', $organization->ai_model, $key, $this->http,
                    temperature: null,
                    tokenLimitParameter: $baseUrl === null ? 'max_completion_tokens' : 'max_tokens',
                    resolveAddress: $baseUrl === null ? null : static fn () => OpenAiEndpoint::parse($baseUrl)->pinnedAddress(),
                ),
                'anthropic' => new AnthropicReviewer($organization->ai_model, $key, $this->http),
            };
        }

        $entry = $this->sharedProfiles()[$policy['ai_profile']];
        return new OpenAiReviewer($entry['base_url'], $entry['model'], $entry['key'], $this->http,
            inputPrice: (float) ($entry['input_price'] ?? 0), outputPrice: (float) ($entry['output_price'] ?? 0));
    }

    public function revision(Organization $organization, array $policy): string
    {
        $fields = array_fill_keys(['ai_provider', 'ai_model', 'ai_base_url', 'ai_api_key'], true);
        $settings = $organization->ai_provider !== null ? array_intersect_key($organization->getRawOriginal(), $fields)
            : ($this->sharedProfiles()[$policy['ai_profile']] ?? []);

        return hash_hmac('sha256', json_encode($settings, JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    private function sharedProfiles(): array
    {
        if (! config('codeadvisor.allow_shared_ai')) {
            return [];
        }

        return array_filter(['default' => config('codeadvisor.ai')] + config('codeadvisor.ai_profiles', []),
            fn ($item) => is_array($item) && ! empty($item['key']) && ! empty($item['base_url']) && ! empty($item['model']));
    }
}
