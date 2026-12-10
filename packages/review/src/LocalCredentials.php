<?php

namespace CodeAdvisor\Review;

use RuntimeException;
use Symfony\Component\Process\Process;

final class LocalCredentials
{
    public static function read(string $service, string $account): ?string
    {
        $arguments = PHP_OS_FAMILY === 'Darwin'
            ? ['security', 'find-generic-password', '-s', $service, '-a', $account, '-w']
            : ['secret-tool', 'lookup', 'service', $service, 'account', $account];
        $process = new Process($arguments, timeout: 15);
        $process->run();

        return $process->isSuccessful() ? (trim($process->getOutput()) ?: null) : null;
    }

    public static function store(string $service, string $account, string $token): void
    {
        if (PHP_OS_FAMILY === 'Darwin') {
            $command = 'add-generic-password -U -s "'.$service.'" -a "'.$account.'" -w "'.$token.'"';
            $process = new Process(['security', '-q', '-i'], input: $command."\nquit\n", timeout: 30);
        } else {
            $process = new Process(['secret-tool', 'store', '--label=CodeAdvisor repository credential', 'service', $service, 'account', $account], input: $token, timeout: 30);
        }
        $process->run();
        if (! $process->isSuccessful() || self::read($service, $account) !== $token) {
            throw new RuntimeException('Could not store the token in the system keychain. Set CODEADVISOR_TOKEN for a noninteractive binding.');
        }
    }
}
