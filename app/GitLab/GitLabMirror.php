<?php

namespace App\GitLab;

use App\Models\GitLabConnection;
use CodeAdvisor\Review\GitRepository;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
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
        $attached = $binding->repository?->source_path;
        if ($attached) {
            return new GitRepository($attached);
        }
        $pin = $origin->pinnedAddress();
        $directory = $this->directory($binding->id);
        $root = dirname($directory);
        if (! is_dir($root) && ! mkdir($root, 0700, true) && ! is_dir($root)) {
            throw new RuntimeException('Could not open GitLab mirror storage.');
        }
        $lock = $this->lock($directory);
        try {
            $current = $binding->fresh();
            if (! $current) {
                File::delete($directory.'.lock');
            }
            if (! $current?->active) {
                throw new RuntimeException('The GitLab source is no longer available.');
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

    public function remove(string $bindingId): void
    {
        $directory = $this->directory($bindingId);
        if (! is_dir(dirname($directory))) {
            return;
        }

        $lock = $this->lock($directory);
        try {
            if (is_dir($directory) && ! is_link($directory)) {
                File::deleteDirectory($directory);
            } else {
                File::delete($directory);
            }
            clearstatcache(true, $directory);
            if (file_exists($directory) || is_link($directory) || ! File::delete($directory.'.lock')) {
                throw new RuntimeException('Could not remove the GitLab mirror.');
            }
        } finally {
            fclose($lock);
        }
    }

    private function directory(string $bindingId): string
    {
        if (! Str::isUuid($bindingId)) {
            throw new RuntimeException('Invalid GitLab mirror identifier.');
        }

        return storage_path('app/gitlab/'.$bindingId);
    }

    /** @return resource */
    private function lock(string $directory)
    {
        $lock = fopen($directory.'.lock', 'c');
        if ($lock && flock($lock, LOCK_EX)) {
            return $lock;
        }
        if ($lock) {
            fclose($lock);
        }

        throw new RuntimeException('Could not lock the GitLab mirror.');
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
