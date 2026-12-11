<?php

namespace CodeAdvisor\Review;

use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\PromiseInterface;
use JsonException;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

final class ManagedClient implements ConcurrentAiReviewer
{
    public const KEYCHAIN_SERVICE = 'CodeAdvisor CLI';

    private readonly Client $http;

    public readonly string $binding;

    public function __construct(string $server, int $repository, ?string $token = null, ?HandlerStack $handler = null)
    {
        $server = rtrim($server, '/');
        $url = parse_url($server);
        if (! isset($url['host']) || isset($url['user']) || isset($url['query']) || isset($url['fragment']) || $repository < 1
            || (($url['scheme'] ?? null) !== 'https' && !(($url['scheme'] ?? null) === 'http'
                && in_array($url['host'], ['localhost', '127.0.0.1', '[::1]'], true)))) {
            throw new RuntimeException('Use an HTTPS CodeAdvisor server or a local loopback address.');
        }
        $this->binding = $server.'#'.$repository;
        $token ??= (getenv('CODEADVISOR_TOKEN') ?: LocalCredentials::read(self::KEYCHAIN_SERVICE, hash('sha256', $this->binding)));
        if (! is_string($token) || ! preg_match('/\Aca_[A-Za-z0-9]{48}\z/', $token)) {
            throw new RuntimeException('An authorized CodeAdvisor repository token is required.');
        }
        $this->http = new Client([
            ...($handler === null ? [] : ['handler' => $handler]),
            'base_uri' => $server.'/api/cli/repositories/'.$repository.'/',
            'headers' => ['Accept' => 'application/json', 'Authorization' => 'Bearer '.$token],
            'http_errors' => false, 'allow_redirects' => false, 'connect_timeout' => 8, 'timeout' => 70,
        ]);
    }

    public static function bound(GitRepository $git): ?self
    {
        $binding = $git->localSetting('codeadvisor.managed');
        if ($binding === null) {
            return null;
        }
        if (! preg_match('/\A([^#]+)#([1-9][0-9]*)\z/', $binding, $parts)) {
            throw new RuntimeException('The managed repository binding is invalid. Bind it again.');
        }

        return new self($parts[1], (int) $parts[2]);
    }

    public function policy(): array
    {
        return $this->request('GET', '');
    }

    public function history(): array
    {
        return $this->request('GET', 'history');
    }

    public function review(array $context): array
    {
        return $this->reviewAsync($context, 70)->wait();
    }

    public function reviewAsync(array $context, float $timeout): PromiseInterface
    {
        return $this->requestAsync('POST', 'ai', $context, $timeout);
    }

    public function result(string $id): array
    {
        return $this->request('GET', 'results/'.rawurlencode($id));
    }

    public function upload(array $run): string
    {
        $result = $run['result'];
        $result['findings'] = array_map(fn ($finding) => array_diff_key($finding, ['issue_id' => true, 'classification' => true]), $result['findings']);
        $stored = $this->request('POST', 'runs', ['client_run_id' => $run['id'], 'snapshot' => $run['snapshot'], 'result' => $result]);

        return $stored['id'];
    }

    private function request(string $method, string $path, ?array $data = null): array
    {
        return $this->requestAsync($method, $path, $data, 70)->wait();
    }

    private function requestAsync(string $method, string $path, ?array $data, float $timeout, ?int $retryDelay = null): PromiseInterface
    {
        $options = ['connect_timeout' => min(8, $timeout), 'timeout' => min(70, $timeout)];
        if ($retryDelay !== null) {
            $options['delay'] = $retryDelay * 1000;
        }
        if ($data !== null) {
            $options['headers'] = ['Content-Type' => 'application/json'];
            $options['body'] = ReviewPrompt::encode($data);
        }

        $started = hrtime(true);

        return $this->http->requestAsync($method, $path, $options)->then(function (ResponseInterface $response) use ($method, $path, $data, $timeout, $retryDelay, $started): array|PromiseInterface {
            if ($path === 'ai' && $retryDelay === null && $response->getStatusCode() === 429) {
                $after = $response->getHeaderLine('Retry-After');
                $remaining = $timeout - (hrtime(true) - $started) / 1e9;
                if (preg_match('/\A[0-9]{1,2}\z/', $after) && (int) $after <= 60 && $remaining > (int) $after + 1) {
                    return $this->requestAsync($method, $path, $data, $remaining - (int) $after, (int) $after);
                }
            }

            return $this->response($response);
        }, static function (): never {
            throw new RuntimeException('Could not read the CodeAdvisor server response.');
        });
    }

    private function response(ResponseInterface $response): array
    {
        $status = $response->getStatusCode();
        if ($status < 200 || $status >= 300) {
            throw new RuntimeException('The CodeAdvisor server rejected this request (HTTP '.$status.'). Check repository access and policy.');
        }
        try {
            $payload = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('Could not read the CodeAdvisor server response.');
        }
        if (! is_array($payload)) {
            throw new RuntimeException('The CodeAdvisor server returned an invalid response.');
        }

        return $payload;
    }
}
