<?php

namespace CodeAdvisor\Review;

use Closure;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Handler\CurlMultiHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\PromiseInterface;
use JsonException;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use SensitiveParameter;

final class OpenAiReviewer implements ConcurrentAiReviewer
{
    private ?ClientInterface $client;

    public function __construct(
        private readonly string $baseUrl,
        private readonly string $model,
        #[SensitiveParameter] private readonly string $key,
        ?ClientInterface $http = null,
        private readonly int $timeout = 55,
        private readonly float $inputPrice = 0,
        private readonly float $outputPrice = 0,
        private readonly ?float $temperature = 0,
        private readonly string $tokenLimitParameter = 'max_completion_tokens',
        private readonly ?Closure $resolveAddress = null,
    ) {
        $this->client = $http;
    }

    public function review(array $context): array
    {
        return $this->reviewAsync($context, $this->timeout)->wait();
    }

    public function reviewAsync(array $context, float $timeout): PromiseInterface
    {
        $url = parse_url($this->baseUrl);
        $localHttp = ($url['scheme'] ?? null) === 'http'
            && in_array($url['host'] ?? '', ['127.0.0.1', 'localhost', '[::1]'], true);
        if ((! $localHttp && ($url['scheme'] ?? null) !== 'https') || empty($url['host'])
            || isset($url['user']) || isset($url['query']) || isset($url['fragment'])) {
            throw new RuntimeException('The AI provider URL must use HTTPS or a local loopback address.');
        }

        $connection = [];
        if ($this->resolveAddress !== null) {
            if (! extension_loaded('curl')) {
                throw new RuntimeException('Custom AI provider URLs require PHP cURL on the CodeAdvisor server.');
            }
            $connection = ['verify' => true, 'curl' => [
                CURLOPT_RESOLVE => [($this->resolveAddress)()], CURLOPT_PROXY => '',
                CURLOPT_FRESH_CONNECT => true, CURLOPT_FORBID_REUSE => true,
            ]];
            $this->client ??= new Client(['handler' => HandlerStack::create(new CurlMultiHandler())]);
        }

        $this->client ??= new Client();
        return $this->client->requestAsync('POST', rtrim($this->baseUrl, '/').'/chat/completions', [
            ...$connection,
            'connect_timeout' => min(8, $timeout), 'timeout' => min($this->timeout, $timeout), 'allow_redirects' => false,
            'http_errors' => false,
            'headers' => ['Authorization' => 'Bearer '.$this->key],
            'json' => [
                'model' => $this->model,
                $this->tokenLimitParameter => ReviewPrompt::MAX_OUTPUT_TOKENS,
                ...($this->temperature === null ? [] : ['temperature' => $this->temperature]),
                'response_format' => ['type' => 'json_object'],
                'messages' => [[
                    'role' => 'system', 'content' => ReviewPrompt::instructions($context),
                ], [
                    'role' => 'user', 'content' => ReviewPrompt::encode($context),
                ]],
            ],
        ])->then($this->response(...), static function (): never {
            throw new RuntimeException('The connection to the AI provider failed or timed out.');
        });
    }

    private function response(ResponseInterface $response): array
    {
        $status = $response->getStatusCode();
        if ($status < 200 || $status >= 300) {
            throw new RuntimeException('The AI provider rejected the review request (HTTP '.$status.').');
        }
        try {
            $payload = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
            $choice = $payload['choices'][0] ?? [];
            if (($choice['finish_reason'] ?? 'stop') !== 'stop') {
                throw new RuntimeException('The AI provider ended the request before returning a complete review.');
            }
            $content = $choice['message']['content'] ?? null;
            if (! is_string($content)) {
                throw new RuntimeException('The AI provider returned no review content.');
            }
            $review = json_decode($content, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('The AI provider returned invalid JSON.');
        }
        if (! is_array($review) || ! is_string($review['summary'] ?? null) || ! is_array($review['findings'] ?? null)) {
            throw new RuntimeException('The AI provider did not return the expected review format.');
        }

        $input = (int) ($payload['usage']['prompt_tokens'] ?? 0);
        $output = (int) ($payload['usage']['completion_tokens'] ?? 0);
        $usage = ['input_tokens' => $input, 'output_tokens' => $output];
        if ($this->inputPrice || $this->outputPrice) {
            $usage['cost_usd'] = ($input * $this->inputPrice + $output * $this->outputPrice) / 1000000;
        }

        return [...$review, 'model' => $this->model, 'usage' => $usage];
    }
}
