<?php

namespace CodeAdvisor\Review;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

final class WorktreeSnapshot
{
    public readonly GitRepository $git;

    public readonly string $commit;

    private readonly string $directory;

    private array $env = [
        'GIT_CONFIG_NOSYSTEM' => '1', 'GIT_CONFIG_GLOBAL' => '/dev/null', 'GIT_NO_REPLACE_OBJECTS' => '1',
        'GIT_DIR' => false, 'GIT_WORK_TREE' => false, 'GIT_INDEX_FILE' => false, 'GIT_OBJECT_DIRECTORY' => false,
        'GIT_ALTERNATE_OBJECT_DIRECTORIES' => false, 'GIT_CONFIG_COUNT' => '0',
        'GIT_AUTHOR_NAME' => 'CodeAdvisor', 'GIT_AUTHOR_EMAIL' => 'local@codeadvisor.invalid', 'GIT_AUTHOR_DATE' => '@946684800 +0000',
        'GIT_COMMITTER_NAME' => 'CodeAdvisor', 'GIT_COMMITTER_EMAIL' => 'local@codeadvisor.invalid', 'GIT_COMMITTER_DATE' => '@946684800 +0000',
    ];

    public function __construct(GitRepository $source)
    {
        if (trim($this->git($source->directory, ['rev-parse', '--is-bare-repository'])) !== 'false') {
            throw new RuntimeException('A working checkout is required for --worktree.');
        }
        $this->directory = sys_get_temp_dir().'/codeadvisor-worktree-'.bin2hex(random_bytes(12));
        if (! mkdir($this->directory, 0700)) {
            throw new RuntimeException('Could not open private worktree snapshot storage.');
        }
        try {
            $format = trim($this->git($source->directory, ['rev-parse', '--show-object-format']));
            $objects = rtrim($this->git($source->directory, ['rev-parse', '--path-format=absolute', '--git-path', 'objects']), "\r\n");
            if (! in_array($format, ['sha1', 'sha256'], true) || str_contains($objects, "\n")) {
                throw new RuntimeException('The Git object format or path does not support worktree snapshots.');
            }
            $this->git($this->directory, ['init', '--bare', '--quiet', '--object-format='.$format]);
            file_put_contents($this->directory.'/objects/info/alternates', $objects."\n");
            $head = $source->commit('HEAD');
            $tree = $this->snapshotTree($source, $head, $format);
            $this->commit = trim($this->git($this->directory, ['commit-tree', $tree, '-p', $head, '-m', 'CodeAdvisor worktree snapshot']));
            $this->git($this->directory, ['update-ref', 'HEAD', $this->commit]);
            $this->git = new GitRepository($this->directory);
        } catch (Throwable $exception) {
            $this->close();
            throw $exception;
        }
    }

    public function __destruct()
    {
        $this->close();
    }

    private function snapshotTree(GitRepository $source, string $head, string $format): string
    {
        $prior = [];
        foreach (explode("\0", $this->git($source->directory, ['ls-tree', '-r', '-z', $head]), -1) as $record) {
            if (preg_match('/^(\d+) (?:blob|commit) ([0-9a-f]+)\t(.+)$/sD', $record, $match)) {
                $prior[$match[3]] = [$match[1], $match[2]];
            }
        }
        $paths = explode("\0", $this->git($source->directory, ['-c', 'core.fsmonitor=false', 'ls-files', '-z', '--cached', '--others', '--exclude-standard']), -1);
        $paths = array_unique([...array_keys($prior), ...$paths]);
        $entries = '';
        foreach ($paths as $path) {
            $path = (string) $path;
            $file = $source->directory.'/'.$path;
            $parent = realpath(dirname($file));
            if ($parent === false || ($parent !== $source->directory && ! str_starts_with($parent, $source->directory.'/'))) {
                continue;
            }
            $previous = $prior[$path] ?? [null, null];
            if ($previous[0] === '160000' && is_dir($file) && ! is_link($file)) {
                $entries .= "160000 {$previous[1]}\t$path\0";
                continue;
            }
            if (is_link($file)) {
                $mode = '120000';
                $content = readlink($file);
            } elseif (is_file($file)) {
                $mode = (fileperms($file) & 0100) ? '100755' : '100644';
                $content = file_get_contents($file);
            } else {
                continue;
            }
            if ($content === false) {
                throw new RuntimeException('A worktree file disappeared or could not be read. Retry the snapshot.');
            }
            $blob = hash($format, 'blob '.strlen($content)."\0".$content);
            if ($blob !== $previous[1]) {
                $blob = trim($this->git($this->directory, ['hash-object', '-w', '--stdin', '--no-filters'], $content));
            }
            $entries .= "$mode $blob\t$path\0";
        }
        if ($entries !== '') {
            $this->git($this->directory, ['update-index', '-z', '--index-info'], $entries);
        }

        return trim($this->git($this->directory, ['write-tree']));
    }

    private function git(string $cwd, array $arguments, ?string $input = null): string
    {
        $process = new Process(['git', '-c', 'core.hooksPath=/dev/null', ...$arguments], $cwd, $this->env, $input, 30);
        $process->run();
        if (! $process->isSuccessful()) {
            throw new RuntimeException('Git could not create the temporary worktree snapshot.');
        }

        return $process->getOutput();
    }

    private function close(): void
    {
        if (! isset($this->directory) || ! is_dir($this->directory)) {
            return;
        }
        $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) {
            $entry->isDir() && ! $entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->directory);
    }
}
