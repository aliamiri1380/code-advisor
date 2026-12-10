<?php

namespace App\GitLab;

use App\Models\GitLabConnection;
use CodeAdvisor\Review\GitRepository;
use RuntimeException;
use Symfony\Component\Process\Process;

final class GitLabMirror
{
    public function open(GitLabConnection $binding, ?int $iid = null): GitRepository
    {
        $origin = GitLabOrigin::parse($binding->origin);
        if (! $binding->active || ! $origin || ! $binding->read_token) {
            throw new RuntimeException('The GitLab source is no longer available.');
        }
        $attached = $binding->repository->source_path;
        if ($attached) {
            return new GitRepository($attached);
        }
        $pin = $origin->pinnedAddress();
        $root = storage_path('app/gitlab');
        if (! is_dir($root) && ! mkdir($root, 0700, true) && ! is_dir($root)) {
            throw new RuntimeException('Could not open GitLab mirror storage.');
        }
        $directory = $root.'/'.$binding->id;
        $lock = fopen($directory.'.lock', 'c');
        if (! $lock) {
            throw new RuntimeException('Could not lock the GitLab mirror.');
        }
        try {
            if (! flock($lock, LOCK_EX)) {
                throw new RuntimeException('Could not lock the GitLab mirror.');
            }
            if (! is_file($directory.'/HEAD')) {
                $this->git($root, [], 'init', '--bare', $directory);
            }
            // This also checks the minimum Git version before using http.curloptResolve.
            $git = new GitRepository($directory);
            $url = $origin->url.'/'.$binding->project_path.'.git';
            $settings = [
                'http.'.$url.'.extraHeader' => 'Authorization: Basic '.base64_encode('oauth2:'.$binding->read_token),
                'http.followRedirects' => 'false', 'http.sslVerify' => 'true',
                'http.curloptResolve' => $pin,
                // Block separate HTTP helpers (e.g. pack downloads) outside the pinned origin.
                'http.proxy' => 'http://[invalid]', 'http.'.$origin->url.'.proxy' => '',
                'credential.helper' => '', 'protocol.allow' => 'never', 'protocol.https.allow' => 'always',
            ];
            $refspecs = ['+refs/heads/*:refs/heads/*'];
            if ($iid !== null) {
                $ref = 'refs/merge-requests/'.$iid.'/head';
                $refspecs[] = '+'.$ref.':'.$ref;
            }
            $this->git($directory, $settings, 'fetch', '--no-tags', '--no-recurse-submodules', $url, ...$refspecs);
            $this->git($directory, [], 'symbolic-ref', 'HEAD', 'refs/heads/'.$binding->default_branch);

            return $git;
        } finally {
            fclose($lock);
        }
    }

    private function git(string $directory, array $settings, string ...$arguments): void
    {
        $env = [
            'GIT_CONFIG_NOSYSTEM' => '1', 'GIT_CONFIG_GLOBAL' => '/dev/null', 'GIT_TERMINAL_PROMPT' => '0',
            'GIT_CONFIG_PARAMETERS' => false, 'GIT_SSL_NO_VERIFY' => false, 'GIT_ALLOW_PROTOCOL' => 'https',
            'NO_PROXY' => false, 'no_proxy' => false,
            'GIT_CONFIG_COUNT' => (string) count($settings),
        ];
        foreach (array_keys($settings) as $index => $key) {
            $env['GIT_CONFIG_KEY_'.$index] = $key;
            $env['GIT_CONFIG_VALUE_'.$index] = $settings[$key];
        }
        $process = new Process(['git', ...$arguments], $directory, $env, timeout: 45);
        $process->run();
        if (! $process->isSuccessful()) {
            throw new RuntimeException('Could not synchronize the GitLab mirror. Check the server and repository read access.');
        }
    }
}
