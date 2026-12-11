<?php

namespace CodeAdvisor\Review;

use RuntimeException;
use Symfony\Component\Process\Process;

final class GitRepository
{
    private const MAX_TEXT_ROW_BYTES = 1024 * 1024;

    public readonly string $directory;

    public function __construct(string $directory)
    {
        $resolved = realpath($directory);
        if ($resolved === false || ! is_dir($resolved)) {
            throw new RuntimeException('The Git source directory is not available.');
        }
        $root = self::runAt($resolved, '--attr-source=HEAD', 'rev-parse', '--show-toplevel');
        if ($root->getExitCode() === 129) {
            throw new RuntimeException('CodeAdvisor requires Git 2.41 or newer.');
        }
        if (! $root->isSuccessful() && trim(self::runAt($resolved, 'rev-parse', '--is-bare-repository')->getOutput()) === 'true') {
            $root = self::runAt($resolved, 'rev-parse', '--absolute-git-dir');
        }
        if (! $root->isSuccessful()) {
            throw new RuntimeException('Choose a directory inside a Git checkout or a bare repository.');
        }
        $this->directory = rtrim($root->getOutput(), "\r\n");
    }

    public function commit(string $reference): string
    {
        $process = $this->git('rev-parse', '--verify', '--end-of-options', $reference.'^{commit}');
        if (! $process->isSuccessful()) {
            throw new RuntimeException('The requested Git ref does not resolve to a commit. Check the target and head.');
        }

        return trim($process->getOutput());
    }

    public function mergeBase(string $target, string $head): string
    {
        $process = $this->git('merge-base', $this->commit($target), $this->commit($head));
        if (! $process->isSuccessful()) {
            throw new RuntimeException('The target and head have no available common ancestor. Check your clone history.');
        }

        return trim($process->getOutput());
    }

    public function configuredTarget(): string
    {
        return trim($this->git('config', '--get', 'codeadvisor.target')->getOutput()) ?: 'main';
    }

    public function commonDirectory(): string
    {
        return rtrim($this->output('rev-parse', '--path-format=absolute', '--git-common-dir'), "\r\n");
    }

    public function localSetting(string $key): ?string
    {
        $setting = $this->git('config', '--local', '--get', $key);
        if ($setting->getExitCode() === 1) {
            return null;
        }
        if (! $setting->isSuccessful()) {
            throw new RuntimeException('Could not read the local Git configuration.');
        }

        return rtrim($setting->getOutput(), "\r\n");
    }

    public function setLocalSetting(string $key, string $value): void
    {
        $this->output('config', '--local', '--replace-all', $key, $value);
    }

    public function isAncestor(string $ancestor, string $head): bool
    {
        return ReviewText::sha($ancestor) && ReviewText::sha($head)
            && $this->git('merge-base', '--is-ancestor', $ancestor, $head)->isSuccessful();
    }

    public function renamedPaths(string $base, string $head): array
    {
        $items = explode("\0", $this->output('diff', '--find-renames', '--diff-filter=R', '--name-status', '-z', $base, $head, '--'), -1);
        $renamed = [];
        foreach (array_chunk($items, 3) as $rename) {
            if (count($rename) === 3 && str_starts_with($rename[0], 'R')) {
                $renamed[$rename[1]] = $rename[2];
            }
        }

        return $renamed;
    }

    public function tree(string $commit): array
    {
        return array_column($this->files($commit), 'bytes', 'path');
    }

    public function files(string $commit): array
    {
        $files = $this->inventory($commit)['files'];

        return array_values(array_map(fn ($path, $row) => ['path' => (string) $path] + $row, array_keys($files), $files));
    }

    public function treeId(string $commit): string
    {
        return trim($this->output('rev-parse', '--verify', '--end-of-options', $commit.'^{tree}'));
    }

    public function inventory(string $commit): array
    {
        $files = [];
        $records = explode("\0", $this->output('ls-tree', '-r', '-l', '-z', $commit), -1);
        foreach ($records as $record) {
            if (preg_match('/^(100\d{3}) blob ([0-9a-f]+) +([0-9]+)\t(.+)$/sD', $record, $parts)) {
                if (ContextBuilder::usablePath($parts[4])) {
                    $files[$parts[4]] = ['blob' => $parts[2], 'bytes' => (int) $parts[3], 'mode' => $parts[1]];
                }
            }
        }

        return ['count' => count($records), 'files' => $files];
    }

    public function changedPaths(string $base, string $head): array
    {
        $names = $this->output('diff', '--name-only', '-z', '--no-renames', $base, $head, '--');

        return explode("\0", $names, -1);
    }

    public function patch(string $base, string $head, string $path): string
    {
        return $this->output(...self::patchArguments($base, $head, $path, 3));
    }

    /** Stream a text patch without retaining the full diff or its context lines. */
    public function patchRows(string $base, string $head, string $path): iterable
    {
        $process = self::processAt($this->directory, ...self::patchArguments($base, $head, $path, 0));
        foreach (self::textRows($process) as $row) {
            if (str_starts_with($row, 'Binary files ')) {
                throw new RuntimeException('The Git patch contains binary data.');
            }
            yield $row;
        }
    }

    private static function patchArguments(string $base, string $head, string $path, int $context): array
    {
        // A file can be replaced by a directory (or vice versa) between snapshots.
        return ['--no-literal-pathspecs', '--attr-source='.$head, 'diff', '--no-ext-diff', '--no-textconv', '--no-color',
            '--unified='.$context, $base, $head, '--', ':(top,literal)'.$path, ':(top,literal,exclude)'.$path.'/'];
    }

    public function blob(string $commit, string $path): string
    {
        return $this->output('cat-file', 'blob', $commit.':'.$path);
    }

    public function blobRows(string $commit, string $path): iterable
    {
        return self::textRows(self::processAt($this->directory, 'cat-file', 'blob', $commit.':'.$path));
    }

    public function blobs(array $ids): iterable
    {
        $process = new Process(['git', '--no-pager', 'cat-file', '--batch'], $this->directory,
            ['GIT_NO_REPLACE_OBJECTS' => '1', 'GIT_TERMINAL_PROMPT' => '0'], implode("\n", $ids)."\n", 15);
        $process->run();
        if (! $process->isSuccessful()) {
            throw new RuntimeException('Could not read the repository blobs.');
        }
        $output = $process->getOutput();
        $offset = 0;
        foreach ($ids as $id) {
            $end = strpos($output, "\n", $offset);
            if ($end === false || ! preg_match('/^([0-9a-f]+) blob (\d+)$/D', substr($output, $offset, $end - $offset), $header)
                || $id !== $header[1] || $end + (int) $header[2] >= strlen($output)) {
                throw new RuntimeException('Git returned an unexpected blob.');
            }
            yield $id => substr($output, $end + 1, (int) $header[2]);
            $offset = $end + (int) $header[2] + 2;
        }
    }

    public function referencePaths(string $commit, array $terms): array
    {
        if ($terms === []) {
            return [];
        }
        $arguments = ['--attr-source='.$commit, 'grep', '-l', '-z', '-I', '-F', '--full-name'];
        foreach ($terms as $term) {
            array_push($arguments, '-e', $term);
        }
        $process = $this->git(...[...$arguments, $commit, '--']);
        if ($process->getExitCode() === 1) {
            return [];
        }
        if (! $process->isSuccessful()) {
            throw new RuntimeException('Git could not search the reviewed tree.');
        }

        return array_map(
            static fn (string $record): string => substr($record, strlen($commit) + 1),
            explode("\0", $process->getOutput(), -1),
        );
    }

    private function output(string ...$arguments): string
    {
        $process = $this->git(...$arguments);
        if (! $process->isSuccessful()) {
            throw new RuntimeException('Git could not read the requested snapshot.');
        }

        return $process->getOutput();
    }

    private static function textRows(Process $process): iterable
    {
        $process->start();
        $tail = '';
        try {
            foreach ($process->getIterator(Process::ITER_SKIP_ERR) as $chunk) {
                $rows = explode("\n", $tail.$chunk);
                $tail = self::scanRow(array_pop($rows));
                foreach ($rows as $row) {
                    yield self::scanRow($row);
                }
            }
            if (! $process->isSuccessful()) {
                throw new RuntimeException('Git could not read the requested snapshot.');
            }
            if ($tail !== '') {
                yield $tail;
            }
        } finally {
            $process->stop(0);
        }
    }

    private static function scanRow(string $row): string
    {
        if (strlen($row) > self::MAX_TEXT_ROW_BYTES || str_contains($row, "\0")) {
            throw new RuntimeException('The Git output contains binary data or an oversized line.');
        }

        return $row;
    }

    private function git(string ...$arguments): Process
    {
        return self::runAt($this->directory, ...$arguments);
    }

    private static function runAt(string $directory, string ...$arguments): Process
    {
        $process = self::processAt($directory, ...$arguments);
        $process->run();

        return $process;
    }

    private static function processAt(string $directory, string ...$arguments): Process
    {
        return new Process(
            ['git', '--no-pager', '--literal-pathspecs', '-c', 'diff.renames=false', ...$arguments],
            $directory,
            ['GIT_OPTIONAL_LOCKS' => '0', 'GIT_NO_REPLACE_OBJECTS' => '1', 'GIT_TERMINAL_PROMPT' => '0'],
            timeout: 15,
        );
    }
}
