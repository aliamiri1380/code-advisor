<?php

namespace Tests\Support;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Symfony\Component\Process\Process;

final class GitFixture
{
    public const FAKE_SECRET = 'glpat-fixture123456789ABCDE';

    public static function create(): string
    {
        $path = sys_get_temp_dir().'/codeadvisor-fixture-'.bin2hex(random_bytes(8));
        mkdir($path, 0700);
        self::git($path, 'init', '-q', '-b', 'main');
        file_put_contents($path.'/Checkout.php', "<?php\nclass Checkout { public function total(): int { return 20; } }\n");
        file_put_contents($path.'/receipt.php', "<?php\n// Receipt must include the full total.\necho (new Checkout())->total();\n");
        self::git($path, 'add', '.');
        self::git($path, 'commit', '-qm', 'Base');
        self::git($path, 'checkout', '-qb', 'change');
        file_put_contents($path.'/Checkout.php', "<?php\nclass Checkout { public function total(): int { return 0; } }\n");
        file_put_contents($path.'/example.env', 'GITLAB_TOKEN='.self::FAKE_SECRET."\n");
        self::git($path, 'add', '.');
        self::git($path, 'commit', '-qm', 'Adjust checkout');

        return $path;
    }

    public static function git(string $path, string ...$arguments): string
    {
        return trim((new Process([
            'git', '-c', 'user.email=fixture@example.test', '-c', 'user.name=Fixture', ...$arguments,
        ], $path))->mustRun()->getOutput());
    }

    public static function remove(string $path): void
    {
        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($entries as $entry) {
            $entry->isDir() && ! $entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($path);
    }
}
