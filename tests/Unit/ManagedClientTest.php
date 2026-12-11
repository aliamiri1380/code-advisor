<?php

namespace Tests\Unit;

use CodeAdvisor\Review\ManagedClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ManagedClientTest extends TestCase
{
    public function test_managed_review_retries_a_rate_limited_call_within_its_deadline(): void
    {
        $response = ['summary' => 'Checked the receipt.', 'findings' => []];
        $http = new MockHandler([
            new Response(429, ['Retry-After' => '1']),
            new Response(200, [], json_encode($response, JSON_THROW_ON_ERROR)),
        ]);
        $client = new ManagedClient('http://127.0.0.1:1', 1, 'ca_'.str_repeat('a', 48), HandlerStack::create($http));

        try {
            $result = $client->reviewAsync(['review_pass' => 'discover'], 5)->wait();
        } catch (RuntimeException $error) {
            self::fail($error->getMessage());
        }

        self::assertSame($response, $result);
        self::assertSame(1000, $http->getLastOptions()['delay']);
    }

    public function test_managed_review_will_not_wait_beyond_the_slice_deadline(): void
    {
        $http = new MockHandler([new Response(429, ['Retry-After' => '60'])]);
        $client = new ManagedClient('http://127.0.0.1:1', 1, 'ca_'.str_repeat('a', 48), HandlerStack::create($http));

        $this->expectExceptionMessage('HTTP 429');
        $client->reviewAsync(['review_pass' => 'discover'], 5)->wait();
    }
}
