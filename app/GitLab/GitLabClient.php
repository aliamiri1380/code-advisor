<?php

namespace App\GitLab;

use App\Models\GitLabConnection;
use Generator;
use GuzzleHttp\Handler\CurlHandler;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class GitLabClient
{
    public function __construct(private readonly GitLabConnection $connection) {}

    public function get(string $resource, array $query = []): array
    {
        return $this->readBody($this->request('GET', $resource, $query));
    }

    public function identity(): int
    {
        return (int) ($this->readBody($this->request('GET', 'user', [], write: true))['id'] ?? 0);
    }

    public function project(string $path = ''): string
    {
        return 'projects/'.$this->connection->project_id.$path;
    }

    public function canRequestReview(int $actor): bool
    {
        if ($actor < 1 || $actor === $this->connection->writer_id) {
            return false;
        }
        $response = $this->request('GET', $this->project('/members/all/'.$actor));

        return $response->status() !== 404 && (int) ($this->readBody($response)['access_level'] ?? 0) >= 30;
    }

    public function pages(string $resource, array $query = []): Generator
    {
        for ($page = 1; ; $page++) {
            $response = $this->request('GET', $resource, $query + ['per_page' => 100, 'page' => $page]);
            $rows = $this->readBody($response);
            if (! array_is_list($rows)) {
                throw new RuntimeException('GitLab returned an invalid listing.');
            }
            yield from $rows;
            if ($response->header('X-Next-Page') === '' && count($rows) < 100) {
                return;
            }
        }
    }

    public function post(string $resource, array $body): array
    {
        return $this->readBody($this->request('POST', $resource, $body, write: true));
    }

    private function request(string $method, string $resource, array $data = [], bool $write = false): Response
    {
        $token = $write ? $this->connection->write_token : $this->connection->read_token;
        if (! $token) {
            throw new RuntimeException('The GitLab instance or credential is unavailable.');
        }
        $origin = GitLabOrigin::parse($this->connection->origin)
            ?? throw new GitLabOriginException('Enter a GitLab hostname or HTTPS origin without a project path.');
        if (! extension_loaded('curl')) {
            throw new RuntimeException('GitLab connections require PHP cURL on the CodeAdvisor server.');
        }
        $pin = $origin->pinnedAddress();

        try {
            return Http::baseUrl($origin->url.'/api/v4')->setHandler(new CurlHandler())
                ->acceptJson()->withHeaders(['PRIVATE-TOKEN' => $token])->connectTimeout(5)->timeout(15)
                ->withOptions(['allow_redirects' => false, 'verify' => true, 'curl' => [
                    CURLOPT_RESOLVE => [$pin], CURLOPT_PROXY => '',
                ]])
                ->send($method, $resource, [$method === 'GET' ? 'query' : 'json' => $data]);
        } catch (ConnectionException) {
            throw new GitLabOriginException('Could not reach the GitLab instance over trusted HTTPS.');
        }
    }

    private function readBody(Response $response): array
    {
        if (! $response->successful() || ! is_array($response->json())) {
            throw new RuntimeException('GitLab API request failed (HTTP '.$response->status().').');
        }

        return $response->json();
    }
}
