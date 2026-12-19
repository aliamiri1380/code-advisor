<?php

namespace CodeAdvisor\Review;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Runs established static scanners when their binaries are available.
 *
 * Tools only receive a private snapshot of changed text files. Nothing from the
 * repository is executed, and every tool has a wall-clock and output bound.
 */
final class ExternalScan
{
    public const TOOLS = ['gitleaks', 'semgrep', 'osv', 'trivy', 'checkov'];

    private const BINARIES = [
        'gitleaks' => 'gitleaks',
        'semgrep' => 'semgrep',
        'osv' => 'osv-scanner',
        'trivy' => 'trivy',
        'checkov' => 'checkov',
    ];

    private const MAX_FILES = 3000;

    private const MAX_FILE_BYTES = 8 * 1024 * 1024;

    private const MAX_TOTAL_BYTES = 64 * 1024 * 1024;

    private const MAX_REPORT_BYTES = 8 * 1024 * 1024;

    private const MAX_SECONDS = 45;

    private const MAX_TOTAL_SECONDS = 90;

    /** Repository configuration that scanners should see even when it is unchanged. */
    private const CONFIG_FILES = [
        '.semgrep.yml', '.semgrep.yaml', '.semgrep/semgrep.yml',
        '.gitleaks.toml', '.gitleaksignore',
        'osv-scanner.toml', 'trivy.yaml', '.trivyignore',
    ];

    private const MAX_CONFIG_BYTES = 512 * 1024;

    private array $sources = [];

    /** @return array{findings: array, status: array} */
    public function run(GitRepository $git, string $base, string $head, array $paths, array $tools, int $deadline, array $files): array
    {
        $tools = array_values(array_intersect(self::TOOLS, $tools));
        $status = [];
        $findings = [];
        $added = $this->addedLines($git, $base, $head, $paths);
        $scanDeadline = min($deadline, hrtime(true) + self::MAX_TOTAL_SECONDS * 1_000_000_000);
        $directory = null;
        $included = [];
        $truncated = false;
        try {
            [$directory, $included, $truncated] = $this->materialize($git, $head, $paths, $files);
            foreach ($tools as $tool) {
                $binary = self::binary($tool);
                if ($included === []) {
                    $status[$tool] = ['status' => 'skipped', 'findings' => 0, 'scanned' => 0, 'error' => 'No changed text files were available to scan.'];
                    continue;
                }
                if ($binary === null) {
                    $status[$tool] = ['status' => 'unavailable', 'findings' => 0, 'scanned' => 0,
                        'error' => self::BINARIES[$tool].' is not installed on the review host. Install it or disable this scanner.'];
                    continue;
                }
                $seconds = min(self::MAX_SECONDS, (int) (($scanDeadline - hrtime(true)) / 1_000_000_000),
                    (int) (($deadline - hrtime(true)) / 1_000_000_000));
                if ($seconds < 1) {
                    $status[$tool] = ['status' => 'timed_out', 'findings' => 0, 'scanned' => 0, 'error' => 'The review deadline left no time for this tool.'];
                    continue;
                }
                $execution = $this->execute($tool, $binary, $directory, $seconds);
                if ($execution['output'] === '') {
                    $status[$tool] = ['status' => $execution['status'], 'findings' => 0, 'scanned' => count($included),
                        'error' => $execution['error']];
                    continue;
                }
                try {
                    $parsed = $this->parse($tool, $execution['output'], $directory);
                } catch (\Throwable $failure) {
                    $status[$tool] = ['status' => 'failed', 'findings' => 0, 'scanned' => count($included),
                        'error' => ReviewText::clean($failure->getMessage(), 300)];
                    continue;
                }
                $accepted = [];
                foreach ($parsed['findings'] as $finding) {
                    $line = $this->locate($finding['path'], $finding['line'], $added, $finding['strict'] ?? false);
                    if ($line === null) {
                        continue;
                    }
                    $path = $finding['path'];
                    $accepted[] = [
                        'title' => ReviewText::clean($finding['title'], 160),
                        'description' => ReviewText::clean($finding['description'], 1400),
                        'severity' => $finding['severity'], 'source' => 'security',
                        'rule' => ReviewText::clean($finding['rule'], 100),
                        'path' => $path, 'line' => $line,
                        'evidence' => $this->evidence($git, $head, $path, $line, $finding['evidence']),
                    ];
                }
                $status[$tool] = [
                    'status' => $parsed['error'] === null && ! $truncated ? 'completed' : 'partial',
                    'findings' => count($accepted), 'scanned' => count($included),
                    'error' => $parsed['error'] ?? ($truncated ? 'Only part of the changed-file snapshot fit within the scanner limits.' : null),
                ];
                array_push($findings, ...$accepted);
            }
        } catch (\Throwable $failure) {
            foreach ($tools as $tool) {
                if (! isset($status[$tool])) {
                    $status[$tool] = ['status' => 'failed', 'findings' => 0, 'scanned' => 0,
                        'error' => ReviewText::clean($failure->getMessage(), 300)];
                }
            }
        } finally {
            if ($directory !== null) {
                self::removeDirectory($directory);
            }
        }

        return ['findings' => $findings, 'status' => $status];
    }

    private function addedLines(GitRepository $git, string $base, string $head, array $paths): array
    {
        $added = [];
        foreach ($paths as $path) {
            try {
                foreach (GitPatch::additions($git->patchRows($base, $head, $path)) as $line => $_) {
                    $added[$path][$line] = true;
                }
            } catch (RuntimeException) {
                // Binary or unreadable patches cannot anchor a finding to a changed line.
            }
        }

        return $added;
    }

    /** Materialize only changed, regular text files at the reviewed head. */
    private function materialize(GitRepository $git, string $head, array $paths, array $files): array
    {
        $root = rtrim(sys_get_temp_dir(), '/').'/codeadvisor-scan-'.bin2hex(random_bytes(8));
        if (! mkdir($root, 0700, true) && ! is_dir($root)) {
            throw new RuntimeException('Could not create a private scanner directory.');
        }
        $included = [];
        $bytes = 0;
        $truncated = false;
        foreach ($paths as $path) {
            if (count($included) >= self::MAX_FILES || $bytes >= self::MAX_TOTAL_BYTES) {
                $truncated = true;
                break;
            }
            if (! ContextBuilder::usablePath((string) $path)) {
                continue;
            }
            $file = $files[$path] ?? null;
            if (! $file || ($file['mode'] ?? '') === '' || $file['mode'][0] !== '1' || $file['bytes'] > self::MAX_FILE_BYTES) {
                $truncated = $truncated || ($file !== null && $file['bytes'] > self::MAX_FILE_BYTES);
                continue;
            }
            try {
                $content = $git->blob($head, $path);
            } catch (RuntimeException) {
                continue;
            }
            if ($content === '' || str_contains($content, "\0")) {
                continue;
            }
            if ($bytes + strlen($content) > self::MAX_TOTAL_BYTES) {
                $truncated = true;
                continue;
            }
            $target = $root.'/'.$path;
            $parent = dirname($target);
            if (! is_dir($parent) && ! mkdir($parent, 0700, true) && ! is_dir($parent)) {
                continue;
            }
            if (file_put_contents($target, $content, LOCK_EX) === false) {
                continue;
            }
            @chmod($target, 0400);
            $included[] = $path;
            $bytes += strlen($content);
        }
        $this->writeConfigs($git, $head, $root, $included);

        return [$root, $included, $truncated];
    }

    /** Copy scanned-tool configuration from the head so local policy is honoured. */
    private function writeConfigs(GitRepository $git, string $head, string $root, array $included): void
    {
        $written = 0;
        foreach (self::CONFIG_FILES as $path) {
            if ($written >= self::MAX_CONFIG_BYTES) {
                return;
            }
            if (in_array($path, $included, true)) {
                continue;
            }
            try {
                $content = $git->blob($head, $path);
            } catch (RuntimeException) {
                continue;
            }
            if ($content === '' || strlen($content) > self::MAX_CONFIG_BYTES || str_contains($content, "\0")) {
                continue;
            }
            $target = $root.'/'.$path;
            $parent = dirname($target);
            if (! is_dir($parent) && ! mkdir($parent, 0700, true) && ! is_dir($parent)) {
                continue;
            }
            if (file_put_contents($target, $content, LOCK_EX) !== false) {
                @chmod($target, 0400);
                $written += strlen($content);
            }
        }
    }

    private static function binary(string $tool): ?string
    {
        $name = self::BINARIES[$tool];
        $configured = getenv('CODEADVISOR_'.strtoupper(str_replace('-', '_', $tool)).'_BIN');
        if (is_string($configured) && $configured !== '') {
            // An explicit path is authoritative: do not silently fall back to a different binary.
            return is_executable($configured) ? $configured : null;
        }
        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $directory) {
            $candidate = rtrim($directory, '/').'/'.$name;
            if ($directory !== '' && is_executable($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /** @return array{status: string, output: string, error: ?string} */
    private function execute(string $tool, string $binary, string $directory, int $seconds): array
    {
        $report = null;
        $command = match ($tool) {
            'gitleaks' => (function () use ($binary, $directory, &$report): array {
                $report = tempnam(sys_get_temp_dir(), 'codeadvisor-gitleaks-') ?: null;
                if ($report === null) {
                    throw new RuntimeException('Could not create a Gitleaks report file.');
                }
                return [$binary, 'detect', '--no-git', '--source', $directory, '--report-format', 'json',
                    '--report-path', $report, '--exit-code', '0', '--redact'];
            })(),
            'semgrep' => $this->semgrepCommand($binary, $directory),
            'osv' => [$binary, 'scan', '--format', 'json', '--recursive', $directory],
            'trivy' => [$binary, 'fs', '--format', 'json', '--quiet', '--scanners', 'vuln,misconfig,secret',
                '--db-repository', $this->trivyDatabase(), $directory],
            'checkov' => [$binary, '-d', $directory, '-o', 'json', '--quiet', '--compact', '--skip-download'],
        };
        try {
            $process = new Process($command, $directory, $this->environment(), null, $seconds);
            $process->setTimeout($seconds);
            $process->setIdleTimeout($seconds);
            $stdout = '';
            $stderr = '';
            $exceeded = false;
            try {
                $process->start(function (string $type, string $buffer) use (&$stdout, &$stderr, &$exceeded): void {
                    if ($exceeded) {
                        return;
                    }
                    if ($type === Process::ERR) {
                        if (strlen($stderr) < 4096) {
                            $stderr .= $buffer;
                        }

                        return;
                    }
                    if (strlen($stdout) + strlen($buffer) > self::MAX_REPORT_BYTES) {
                        $stdout .= substr($buffer, 0, self::MAX_REPORT_BYTES - strlen($stdout));
                        $exceeded = true;

                        return;
                    }
                    $stdout .= $buffer;
                });
                while ($process->isRunning()) {
                    $process->checkTimeout();
                    if ($exceeded) {
                        $process->stop(1);
                        break;
                    }
                    usleep(20_000);
                }
                $process->wait();
            } catch (ProcessTimedOutException) {
                return ['status' => 'timed_out', 'output' => '', 'error' => 'The tool exceeded its time limit.'];
            }
            if ($exceeded) {
                return ['status' => 'failed', 'output' => '', 'error' => 'The tool report exceeded the output limit.'];
            }
            $output = $stdout;
            if ($report !== null && is_file($report)) {
                if (filesize($report) > self::MAX_REPORT_BYTES) {
                    return ['status' => 'failed', 'output' => '', 'error' => 'The tool report exceeded the output limit.'];
                }
                $output = (string) file_get_contents($report);
            }
            if (trim($output) === '') {
                $error = trim($stderr !== '' ? $stderr : $process->getErrorOutput());

                return ['status' => 'failed', 'output' => '',
                    'error' => ReviewText::clean($error !== '' ? $error : 'The tool returned no report.', 300)];
            }

            return ['status' => 'completed', 'output' => $output, 'error' => null];
        } finally {
            if (is_string($report) && is_file($report)) {
                @unlink($report);
            }
        }
    }

    /** Keep provider and platform credentials out of third-party scanner processes. */
    private function environment(): array
    {
        $environment = [];
        foreach (array_keys((array) getenv()) as $key) {
            if (preg_match('/^(?:CODEADVISOR_|OPENAI_|ANTHROPIC_|AWS_|DB_|POSTGRES_|GITLAB_|GITHUB_|OPENCODE_|APP_KEY$|SSH_AUTH_SOCK$|GPG_AGENT_INFO$)/i', (string) $key)
                || preg_match('/(?:TOKEN|SECRET|PASSWORD|CREDENTIAL|API_KEY)$/i', (string) $key)) {
                $environment[$key] = false;
            }
        }

        return $environment;
    }

    private function semgrepCommand(string $binary, string $directory): array
    {
        $config = $this->semgrepConfig($directory);
        $command = [$binary, 'scan', '--json', '--quiet', '--disable-version-check'];
        // Semgrep's automatic config needs metrics to select rules; other configs do not.
        if ($config !== 'auto') {
            array_push($command, '--metrics', 'off');
        }
        array_push($command, '--config', $config, $directory);

        return $command;
    }

    private function trivyDatabase(): string
    {
        $configured = getenv('CODEADVISOR_TRIVY_DB_REPOSITORY');

        return is_string($configured) && $configured !== '' ? $configured : 'ghcr.io/aquasecurity/trivy-db';
    }

    private function semgrepConfig(string $directory): string    {
        $configured = getenv('CODEADVISOR_SEMGREP_CONFIG');
        if (is_string($configured) && $configured !== '') {
            return $configured;
        }
        foreach (['.semgrep.yml', '.semgrep.yaml', '.semgrep/semgrep.yml'] as $candidate) {
            if (is_file($directory.'/'.$candidate)) {
                return $directory.'/'.$candidate;
            }
        }

        return 'p/default';
    }

    /** @return array{findings: array, error: ?string} */
    private function parse(string $tool, string $output, string $directory): array
    {
        $data = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($data)) {
            throw new RuntimeException('The tool report was not a JSON object or list.');
        }

        return match ($tool) {
            'gitleaks' => $this->gitleaks($data, $directory),
            'semgrep' => $this->semgrep($data, $directory),
            'osv' => $this->osv($data, $directory),
            'trivy' => $this->trivy($data, $directory),
            'checkov' => $this->checkov($data, $directory),
        };
    }

    private function gitleaks(array $data, string $directory): array
    {
        $rows = isset($data['findings']) && is_array($data['findings']) ? $data['findings'] : $data;
        $findings = [];
        foreach ($rows as $row) {
            if (! is_array($row) || ! is_string($path = $this->relative($row['File'] ?? $row['file'] ?? '', $directory))) {
                continue;
            }
            $rule = (string) ($row['RuleID'] ?? $row['rule_id'] ?? 'secret');
            $findings[] = [
                'path' => $path, 'line' => (int) ($row['StartLine'] ?? $row['start_line'] ?? 0),
                'rule' => 'gitleaks:'.$rule, 'severity' => 'high',
                'title' => 'Potential committed credential',
                'description' => 'Gitleaks matched '.$rule.'. If this is a real credential, revoke or rotate it and load the replacement from a secret store.',
                'evidence' => (string) ($row['Secret'] ?? $row['Match'] ?? $row['match'] ?? ''), 'strict' => true,
            ];
        }

        return ['findings' => $findings, 'error' => null];
    }

    private function semgrep(array $data, string $directory): array
    {
        $findings = [];
        foreach ($data['results'] ?? [] as $row) {
            if (! is_array($row) || ! is_string($path = $this->relative($row['path'] ?? '', $directory))) {
                continue;
            }
            $rule = (string) ($row['check_id'] ?? 'rule');
            $message = (string) ($row['extra']['message'] ?? '');
            $findings[] = [
                'path' => $path, 'line' => (int) ($row['start']['line'] ?? 0),
                'rule' => 'semgrep:'.$rule, 'severity' => self::severity($row['extra']['severity'] ?? 'WARNING'),
                'title' => $message !== '' ? $message : 'Static analysis rule matched',
                'description' => 'Semgrep rule '.$rule.' reported this location. '.$message,
                'evidence' => (string) ($row['extra']['lines'] ?? ''), 'strict' => true,
            ];
        }
        $errors = [];
        foreach (array_slice($data['errors'] ?? [], 0, 3) as $error) {
            $message = is_array($error) ? (string) ($error['message'] ?? $error['type'] ?? '') : (string) $error;
            if ($message !== '') {
                $errors[] = ReviewText::clean($message, 160);
            }
        }

        return ['findings' => $findings, 'error' => $errors === [] ? null : implode(' ', $errors)];
    }

    private function osv(array $data, string $directory): array
    {
        $findings = [];
        foreach ($data['results'] ?? [] as $result) {
            if (! is_array($result)) {
                continue;
            }
            $path = $this->relative($result['source']['path'] ?? '', $directory);
            if (! is_string($path)) {
                continue;
            }
            foreach ($result['packages'] ?? [] as $package) {
                $name = (string) ($package['package']['name'] ?? 'dependency');
                $version = (string) ($package['package']['version'] ?? '');
                $ecosystem = (string) ($package['package']['ecosystem'] ?? '');
                foreach ($package['vulnerabilities'] ?? [] as $vulnerability) {
                    $id = (string) ($vulnerability['id'] ?? 'advisory');
                    $summary = (string) ($vulnerability['summary'] ?? $vulnerability['details'] ?? $id);
                    $findings[] = [
                        'path' => $path, 'line' => 0, 'rule' => 'osv:'.$id,
                        'severity' => self::severity($vulnerability['database_specific']['severity']
                            ?? $vulnerability['severity'][0]['score'] ?? 'medium'),
                        'title' => 'Vulnerable dependency '.$name.($version !== '' ? ' '.$version : ''),
                        'description' => trim($summary.' '.($ecosystem !== '' ? 'Ecosystem: '.$ecosystem.'.' : '')),
                        'evidence' => '', 'strict' => false,
                    ];
                }
            }
        }

        return ['findings' => $findings, 'error' => null];
    }

    private function trivy(array $data, string $directory): array
    {
        $findings = [];
        foreach ($data['Results'] ?? [] as $result) {
            if (! is_array($result) || ! is_string($path = $this->relative($result['Target'] ?? '', $directory))) {
                continue;
            }
            foreach ($result['Vulnerabilities'] ?? [] as $row) {
                $id = (string) ($row['VulnerabilityID'] ?? 'vulnerability');
                $findings[] = [
                    'path' => $path, 'line' => 0, 'rule' => 'trivy:'.$id, 'severity' => self::severity($row['Severity'] ?? 'medium'),
                    'title' => (string) ($row['Title'] ?? 'Vulnerable dependency '.$id),
                    'description' => trim((string) ($row['Description'] ?? 'A dependency in this file has a known vulnerability.')
                        .' Package: '.(string) ($row['PkgName'] ?? 'unknown').'.'),
                    'evidence' => '', 'strict' => false,
                ];
            }
            foreach ($result['Misconfigurations'] ?? [] as $row) {
                $id = (string) ($row['ID'] ?? 'misconfiguration');
                $findings[] = [
                    'path' => $path, 'line' => (int) ($row['CauseMetadata']['StartLine'] ?? 0),
                    'rule' => 'trivy:'.$id, 'severity' => self::severity($row['Severity'] ?? 'medium'),
                    'title' => (string) ($row['Title'] ?? 'Infrastructure misconfiguration'),
                    'description' => trim((string) ($row['Description'] ?? 'The reviewed infrastructure file violates a hardening rule.')
                        .' Rule: '.$id.'.'),
                    'evidence' => '', 'strict' => false,
                ];
            }
            foreach ($result['Secrets'] ?? [] as $row) {
                $id = (string) ($row['RuleID'] ?? 'secret');
                $findings[] = [
                    'path' => $path, 'line' => (int) ($row['StartLine'] ?? 0), 'rule' => 'trivy:'.$id, 'severity' => 'high',
                    'title' => 'Potential committed credential',
                    'description' => 'Trivy matched '.$id.'. If this is a real credential, revoke or rotate it and load the replacement from a secret store.',
                    'evidence' => (string) ($row['Match'] ?? ''), 'strict' => true,
                ];
            }
        }

        return ['findings' => $findings, 'error' => null];
    }

    private function checkov(array $data, string $directory): array
    {
        $results = $data['results'] ?? $data;
        $checks = is_array($results) ? ($results['failed_checks'] ?? []) : [];
        if ($checks === [] && array_is_list($results)) {
            foreach ($results as $framework) {
                if (is_array($framework)) {
                    array_push($checks, ...($framework['results']['failed_checks'] ?? []));
                }
            }
        }
        $findings = [];
        foreach ($checks as $row) {
            if (! is_array($row) || ! is_string($path = $this->relative($row['file_path'] ?? '', $directory))) {
                continue;
            }
            $id = (string) ($row['check_id'] ?? 'check');
            $lines = $row['file_line_range'] ?? [];
            $findings[] = [
                'path' => $path, 'line' => (int) ($lines[0] ?? 0), 'rule' => 'checkov:'.$id,
                'severity' => self::severity($row['severity'] ?? 'medium'),
                'title' => (string) ($row['check_name'] ?? 'Infrastructure check failed'),
                'description' => 'Checkov rule '.$id.' failed. '.(string) ($row['check_name'] ?? ''),
                'evidence' => '', 'strict' => false,
            ];
        }

        return ['findings' => $findings, 'error' => null];
    }

    private function relative(string $path, string $directory): ?string
    {
        $path = str_replace('\\', '/', $path);
        $prefix = rtrim(str_replace('\\', '/', $directory), '/').'/';
        if (str_starts_with($path, $prefix)) {
            $path = substr($path, strlen($prefix));
        }
        if (str_starts_with($path, './')) {
            $path = substr($path, 2);
        }

        return ContextBuilder::usablePath($path) ? $path : null;
    }

    private function locate(string $path, int $line, array $added, bool $strict): ?int
    {
        $lines = $added[$path] ?? [];
        if ($lines === []) {
            return null;
        }
        if ($line >= 1 && isset($lines[$line])) {
            return $line;
        }
        if ($line < 1) {
            return array_key_first($lines);
        }
        if ($strict) {
            return null;
        }
        // A configuration rule often points one or two lines above the added block.
        for ($distance = 1; $distance <= 3; $distance++) {
            if (isset($lines[$line - $distance])) {
                return $line - $distance;
            }
            if (isset($lines[$line + $distance])) {
                return $line + $distance;
            }
        }

        return null;
    }

    private function evidence(GitRepository $git, string $head, string $path, int $line, string $fallback): string
    {
        if (! isset($this->sources[$path])) {
            try {
                $this->sources[$path] = explode("\n", SecretScanner::redact($git->blob($head, $path)));
            } catch (RuntimeException) {
                $this->sources[$path] = [];
            }
        }
        $text = $this->sources[$path][$line - 1] ?? '';
        if (trim($text) === '') {
            $text = $fallback;
        }

        return ReviewText::clean(SecretScanner::redact($text), 200);
    }

    private static function severity(mixed $value): string
    {
        if (is_numeric($value)) {
            $score = (float) $value;

            return $score >= 9 ? 'critical' : ($score >= 7 ? 'high' : ($score >= 4 ? 'medium' : 'low'));
        }
        $value = strtolower(trim((string) $value));

        return match (true) {
            str_contains($value, 'critical') => 'critical',
            str_contains($value, 'high'), str_contains($value, 'error') => 'high',
            str_contains($value, 'medium'), str_contains($value, 'moderate'), str_contains($value, 'warning'), str_contains($value, 'warn') => 'medium',
            default => 'low',
        };
    }

    private static function removeDirectory(string $directory): void
    {
        if (! is_dir($directory)) {
            return;
        }
        try {
            $items = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($items as $item) {
                if ($item->isDir()) {
                    @rmdir($item->getPathname());
                } else {
                    @unlink($item->getPathname());
                }
            }
        } catch (\Throwable) {
            // Best-effort cleanup; the directory is private and contains no credentials.
        }
        @rmdir($directory);
    }
}
