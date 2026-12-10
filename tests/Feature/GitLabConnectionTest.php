<?php

namespace Tests\Feature;

use App\GitLab\GitLabMirror;
use App\GitLab\GitLabOrigin;
use App\Models\GitLabConnection;
use App\Models\User;
use App\Network\PublicDns;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

final class GitLabConnectionTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN = 'https://git.example.test:8443';

    public function test_custom_hostname_connects_and_the_same_project_can_rotate_credentials(): void
    {
        $this->mock(PublicDns::class)->shouldReceive('addresses')->with('git.example.test')
            ->andReturn(['93.184.215.14', '2606:4700::1111']);
        Http::preventStrayRequests();
        Http::fake([
            self::ORIGIN.'/api/v4/projects/42' => Http::response(['id' => 42, 'path_with_namespace' => 'group/project', 'default_branch' => 'main']),
            self::ORIGIN.'/api/v4/projects/42/merge_requests?*' => Http::response([]),
        ]);

        $url = $this->connectionUrl();
        $binding = $this->postJson($url, $this->credentials('GIT.example.test:8443'))->assertCreated()
            ->assertJsonPath('connection.origin', self::ORIGIN)->assertJsonMissingPath('connection.read_token')->json();
        $this->postJson($url, $this->credentials('https://other.example.test', 42))->assertUnprocessable()->assertInvalid('project_id');
        $this->postJson($url, $this->credentials(self::ORIGIN, 43))->assertUnprocessable()->assertInvalid('project_id');
        $this->deleteJson($url)->assertOk()->assertJsonPath('connection.active', false);

        $this->postJson($url, $this->credentials('HTTPS://git.example.test:8443/'))->assertCreated()
            ->assertJsonPath('connection.id', $binding['connection']['id'])->assertJsonPath('connection.active', true);
        Http::assertSent(fn (Request $request) => $request->url() === self::ORIGIN.'/api/v4/projects/42'
            && $request->hasHeader('PRIVATE-TOKEN', 'fixture-read'));
        $this->assertDatabaseCount('gitlab_connections', 1);
    }

    public function test_ineligible_hosts_are_rejected_without_sending_credentials(): void
    {
        $dns = $this->mock(PublicDns::class);
        $dns->shouldReceive('addresses')->with('private.example.test')->andReturn(['10.0.0.5']);
        $dns->shouldReceive('addresses')->with('mixed.example.test')->andReturn(['93.184.215.14', 'fd00::5']);
        $dns->shouldReceive('addresses')->with('unresolved.example.test')->andReturn([]);
        Http::preventStrayRequests();
        Http::fake();
        $url = $this->connectionUrl();

        foreach (['http://git.example.test', 'https://git.example.test/group', 'https://user@git.example.test',
            'https://git.example.test?query', 'https://git.example.test#fragment', 'https://127.0.0.1', 'https://[::1]',
            'localhost', 'private.example.test', 'mixed.example.test', 'unresolved.example.test'] as $origin) {
            $this->postJson($url, $this->credentials($origin))->assertUnprocessable()->assertInvalid('origin');
        }
        Http::assertNothingSent();
        $this->assertDatabaseCount('gitlab_connections', 0);
    }

    public function test_a_changed_dns_answer_is_checked_before_sending_the_optional_write_credential(): void
    {
        $this->mock(PublicDns::class)->shouldReceive('addresses')->with('git.example.test')
            ->andReturn(['93.184.215.14'], ['169.254.1.15']);
        Http::preventStrayRequests();
        Http::fake([
            self::ORIGIN.'/api/v4/projects/42' => Http::response(['id' => 42, 'path_with_namespace' => 'group/project', 'default_branch' => 'main']),
        ]);
        $url = $this->connectionUrl();

        $this->postJson($url, $this->credentials(self::ORIGIN) + ['write_token' => 'fixture-write'])
            ->assertUnprocessable()->assertInvalid('origin');
        Http::assertSentCount(1);
        $this->assertDatabaseCount('gitlab_connections', 0);
    }

    public function test_a_managed_mirror_rechecks_the_destination_before_fetching(): void
    {
        $this->mock(PublicDns::class)->shouldReceive('addresses')->with('git.example.test')
            ->andReturn(['93.184.215.14'], ['93.184.215.14'], ['172.16.0.5']);
        Http::preventStrayRequests();
        Http::fake([
            self::ORIGIN.'/api/v4/projects/42' => Http::response(['id' => 42, 'path_with_namespace' => 'group/project', 'default_branch' => 'main']),
            self::ORIGIN.'/api/v4/projects/42/merge_requests?*' => Http::response([]),
        ]);
        $url = $this->connectionUrl();
        $binding = $this->postJson($url, $this->credentials(self::ORIGIN))->assertCreated()->json('connection.id');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('public IP addresses');
        (new GitLabMirror())->open(GitLabConnection::query()->findOrFail($binding));
    }

    public function test_https_dns_pins_both_address_families_and_rejects_private_or_incomplete_answers(): void
    {
        config(['codeadvisor.dns_over_https' => true]);
        Http::preventStrayRequests();
        $ipv6 = ['Status' => 0, 'TC' => false, 'Answer' => [['type' => 28, 'data' => '2606:4700::1111']]];
        Http::fake(function (Request $request) use (&$ipv6) {
            $this->assertSame('https://1.1.1.1/dns-query', strtok($request->url(), '?'));
            $this->assertSame('git.example.test.', $request['name']);
            return Http::response($request['type'] === 'AAAA' ? $ipv6 : ['Status' => 0, 'TC' => false, 'Answer' => [
                ['type' => 5, 'data' => 'edge.example.test.'], ['type' => 1, 'data' => '93.184.215.14'],
            ]]);
        });
        $origin = GitLabOrigin::parse(self::ORIGIN);
        $this->assertSame('git.example.test:8443:93.184.215.14,[2606:4700::1111]', $origin->pinnedAddress());
        $ipv6['Answer'][0]['data'] = 'fd00::5';
        try {
            $origin->pinnedAddress();
            $this->fail('A private AAAA record must invalidate the public A record.');
        } catch (\App\GitLab\GitLabOriginException $exception) {
            $this->assertStringContainsString('public IP', $exception->getMessage());
        }
        $ipv6 = ['Status' => 2, 'TC' => false];
        $this->expectExceptionMessage('could not be resolved');
        $origin->pinnedAddress();
    }

    private function connectionUrl(): string
    {
        $this->actingAs(User::query()->create(['name' => 'Owner', 'email' => 'connection@example.test', 'password' => 'connection-test-password']));
        $org = $this->postJson('/api/organizations', ['name' => 'Workspace'])->assertCreated()->json('id');
        $root = "/api/organizations/$org/repositories";
        $repo = $this->postJson($root, ['name' => 'Project', 'target' => 'main'])->assertCreated()->json('id');

        return "$root/$repo/gitlab";
    }

    private function credentials(string $origin, int $project = 42): array
    {
        return ['origin' => $origin, 'project_id' => $project, 'read_token' => 'fixture-read'];
    }
}
