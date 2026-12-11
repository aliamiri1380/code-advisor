<?php

namespace CodeAdvisor\Review;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Promise\PromiseInterface;
use JsonException;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use SensitiveParameter;

final class AnthropicReviewer implements ConcurrentAiReviewer
{
    private const FINDING_PROPERTIES = [
        'title' => ['type' => 'string'],
        'description' => ['type' => 'string'],
        'severity' => ['type' => 'string', 'enum' => ['low', 'medium', 'high', 'critical']],
        'path' => ['type' => 'string'],
        'line' => ['type' => 'integer'],
        'evidence' => ['type' => 'string'],
    ];

    private readonly ClientInterface $http;

    public function __construct(
        private readonly string $model,
        #[SensitiveParameter] private readonly string $key,
        ?ClientInterface $http = null,
    ) {
        $this->http = $http ?? new Client();
    }

    public function review(array $context): array
    {
        return $this->reviewAsync($context, 55)->wait();
    }

    public function reviewAsync(array $context, float $timeout): PromiseInterface
    {
        return $this->http->requestAsync('POST', 'https://api.anthropic.com/v1/messages', [
            'connect_timeout' => min(8, $timeout), 'timeout' => min(55, $timeout), 'allow_redirects' => false,
            'http_errors' => false,
            'headers' => ['x-api-key' => $this->key, 'anthropic-version' => '2026-10-21'],
            'json' => [
                'model' => $this->model,
                'max_tokens' => ReviewPrompt::MAX_OUTPUT_TOKENS,
                'system' => ReviewPrompt::instructions($context),
                'messages' => [['role' => 'user', 'content' => ReviewPrompt::encode($context)]],
                'output_config' => ['format' => ['type' => 'json_schema', 'schema' => [
                    'type' => 'object', 'required' => ['summary', 'findings'], 'additionalProperties' => false,
                    'properties' => [
                        'summary' => ['type' => 'string'],
                        ...(($context['verify_by_number'] ?? false) ? [
                            'confirmed_candidates' => ['type' => 'array', 'items' => ['type' => 'integer']],
                        ] : []),
                        ...(isset($context['can_request_context']) ? [
                            'context_incomplete' => ['type' => 'boolean'], 'missing_evidence' => ['type' => 'string'],
                        ] : []),
                        'findings' => ['type' => 'array', 'items' => [
                            'type' => 'object', 'additionalProperties' => false,
                            'properties' => self::FINDING_PROPERTIES, 'required' => array_keys(self::FINDING_PROPERTIES),
                        ]],
                        ...(($context['can_request_context'] ?? false) ? [
                            'context_request' => ['type' => 'object', 'additionalProperties' => false, 'properties' => [
                                'path' => ['type' => 'string'], 'start_line' => ['type' => 'integer'],
                                'end_line' => ['type' => 'integer'], 'symbol' => ['type' => 'string'],
                                'from_path' => ['type' => 'string'],
                                'snapshot' => ['type' => 'string', 'enum' => ['head', 'base']],
                            ]],
                            'notes' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => false,
                                'required' => ['path', 'line', 'evidence', 'note'], 'properties' => [
                                    'path' => ['type' => 'string'], 'line' => ['type' => 'integer'],
                                    'evidence' => ['type' => 'string'], 'note' => ['type' => 'string'],
                                    'snapshot' => ['type' => 'string', 'enum' => ['head', 'base']],
                                ]]],
                        ] : []),
                    ],
                ]]],
            ],
        ])->then($this->response(...), static function (): never {
            throw new RuntimeException('The connection to Claude failed or timed out.');
        });
    }

    private function response(ResponseInterface $response): array
    {
        $status = $response->getStatusCode();
        if ($status < 200 || $status >= 300) {
            throw new RuntimeException('Claude rejected the review request (HTTP '.$status.').');
        }
        try {
            $payload = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
            if (($payload['stop_reason'] ?? null) !== 'end_turn') {
                throw new RuntimeException('Claude ended the request before returning a complete review.');
            }
            $content = null;
            foreach ((array) ($payload['content'] ?? []) as $block) {
                if (($block['type'] ?? null) === 'text' && is_string($block['text'] ?? null)) {
                    $content = $block['text'];
                    break;
                }
            }
            $review = $content === null ? null : json_decode($content, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('Claude returned invalid JSON.');
        }

        if (! is_array($review) || ! is_string($review['summary'] ?? null) || ! is_array($review['findings'] ?? null)) {
            throw new RuntimeException('Claude did not return the expected review format.');
        }

        return [
            ...$review, 'model' => $this->model,
            'usage' => [
                'input_tokens' => (int) ($payload['usage']['input_tokens'] ?? 0),
                'output_tokens' => (int) ($payload['usage']['output_tokens'] ?? 0),
            ],
        ];
    }
}
