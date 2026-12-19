<?php

namespace Tests\Unit;

use CodeAdvisor\Review\ExternalScan;
use CodeAdvisor\Review\GitRepository;
use CodeAdvisor\Review\ReviewEngine;
use PHPUnit\Framework\TestCase;
use Tests\Support\GitFixture;

final class ExternalScanTest extends TestCase
{
    private string $repository;

    private array $scripts = [];

    private array $repositories = [];

    protected function setUp(): void
    {
        $this->repository = GitFixture::create();
    }

    protected function tearDown(): void
    {
        foreach ($this->scripts as $script) {
            @unlink($script);
        }
        foreach (['CODEADVISOR_GITLEAKS_BIN', 'CODEADVISOR_SEMGREP_BIN', 'CODEADVISOR_OSV_BIN', 'CODEADVISOR_TRIVY_BIN',
            'CODEADVISOR_CHECKOV_BIN', 'CODEADVISOR_SEMGREP_CONFIG', 'CODEADVISOR_TRIVY_DB_REPOSITORY'] as $variable) {
            putenv($variable);
        }
        foreach ($this->repositories as $repository) {
            GitFixture::remove($repository);
        }
        GitFixture::remove($this->repository);
    }

    public function test_gitleaks_report_is_normalized_and_limited_to_added_lines(): void
    {
        $script = $this->script('gitleaks', <<<'PHP'
<?php
$report = null;
foreach ($argv as $index => $argument) {
    if ($argument === '--report-path') {
        $report = $argv[$index + 1] ?? null;
    }
}
file_put_contents($report, json_encode([
    ['File' => 'example.env', 'StartLine' => 1, 'RuleID' => 'gitlab-token', 'Secret' => 'glpat-fixture123456789ABCDE'],
    ['File' => 'Checkout.php', 'StartLine' => 999, 'RuleID' => 'outside-diff', 'Secret' => 'not-added'],
    ['File' => '../outside.env', 'StartLine' => 1, 'RuleID' => 'outside-tree', 'Secret' => 'not-in-tree'],
], JSON_THROW_ON_ERROR));
PHP);
        putenv('CODEADVISOR_GITLEAKS_BIN='.$script);
        $git = new GitRepository($this->repository);
        $base = $git->commit('main');
        $head = $git->commit('HEAD');

        $result = (new ExternalScan())->run($git, $base, $head, $git->changedPaths($base, $head), ['gitleaks'],
            hrtime(true) + 30_000_000_000, $git->inventory($head)['files']);

        self::assertSame('completed', $result['status']['gitleaks']['status']);
        self::assertCount(1, $result['findings']);
        self::assertSame('example.env', $result['findings'][0]['path']);
        self::assertSame(1, $result['findings'][0]['line']);
        self::assertSame('gitleaks:gitlab-token', $result['findings'][0]['rule']);
        self::assertSame('high', $result['findings'][0]['severity']);
        self::assertStringContainsString('[redacted credential]', $result['findings'][0]['evidence']);
    }

    public function test_semgrep_report_maps_severity_and_paths(): void
    {
        $script = $this->script('semgrep', <<<'PHP'
<?php
echo json_encode(['results' => [[
    'check_id' => 'php.hardcoded-secret', 'path' => 'example.env', 'start' => ['line' => 1],
    'extra' => ['message' => 'Move this value to a secret store.', 'severity' => 'ERROR', 'lines' => 'GITLAB_TOKEN=...'],
]]], JSON_THROW_ON_ERROR);
PHP);
        putenv('CODEADVISOR_SEMGREP_BIN='.$script);
        $git = new GitRepository($this->repository);
        $base = $git->commit('main');
        $head = $git->commit('HEAD');

        $result = (new ExternalScan())->run($git, $base, $head, $git->changedPaths($base, $head), ['semgrep'],
            hrtime(true) + 30_000_000_000, $git->inventory($head)['files']);

        self::assertSame('completed', $result['status']['semgrep']['status']);
        self::assertCount(1, $result['findings']);
        self::assertSame('semgrep:php.hardcoded-secret', $result['findings'][0]['rule']);
        self::assertSame('high', $result['findings'][0]['severity']);
        self::assertSame('example.env', $result['findings'][0]['path']);
    }

    public function test_builtin_and_external_scanners_do_not_duplicate_a_credential(): void
    {
        $script = $this->script('gitleaks', <<<'PHP'
<?php
$report = null;
foreach ($argv as $index => $argument) {
    if ($argument === '--report-path') {
        $report = $argv[$index + 1] ?? null;
    }
}
file_put_contents($report, json_encode([
    ['File' => 'example.env', 'StartLine' => 1, 'RuleID' => 'gitlab-token', 'Secret' => 'glpat-fixture123456789ABCDE'],
], JSON_THROW_ON_ERROR));
PHP);
        putenv('CODEADVISOR_GITLEAKS_BIN='.$script);
        $git = new GitRepository($this->repository);
        $base = $git->commit('main');
        $head = $git->commit('HEAD');

        $result = (new ReviewEngine())->review($git, $base, $head, ai: false, security: true,
            scanners: ['credentials', 'gitleaks']);

        self::assertSame('completed', $result['stages']['security']);
        self::assertSame(['credentials', 'gitleaks'], $result['context']['scanners']);
        self::assertSame('completed', $result['context']['scanner_status']['gitleaks']['status']);
        self::assertCount(1, $result['findings']);
        self::assertSame('gitlab-token', $result['findings'][0]['rule']);
    }

    public function test_semgrep_default_uses_a_registry_config_with_metrics_off(): void
    {
        $script = $this->script('semgrep-default', <<<'PHP'
<?php
$config = $metrics = null;
foreach ($argv as $index => $argument) {
    if ($argument === '--config') {
        $config = $argv[$index + 1] ?? null;
    }
    if ($argument === '--metrics') {
        $metrics = $argv[$index + 1] ?? null;
    }
}
$valid = $config === 'p/default' && $metrics === 'off';
echo json_encode(['results' => $valid ? [[
    'check_id' => 'default-rule', 'path' => 'Checkout.php', 'start' => ['line' => 2],
    'extra' => ['message' => 'Default rule matched.', 'severity' => 'WARNING', 'lines' => 'return 0;'],
]] : [], 'errors' => $valid ? [] : [['message' => 'unexpected config '.$config.' metrics '.$metrics]]], JSON_THROW_ON_ERROR);
PHP);
        putenv('CODEADVISOR_SEMGREP_BIN='.$script);
        $git = new GitRepository($this->repository);
        $base = $git->commit('main');
        $head = $git->commit('HEAD');

        $result = (new ExternalScan())->run($git, $base, $head, $git->changedPaths($base, $head), ['semgrep'],
            hrtime(true) + 30_000_000_000, $git->inventory($head)['files']);

        self::assertSame('completed', $result['status']['semgrep']['status']);
        self::assertSame('semgrep:default-rule', $result['findings'][0]['rule']);
    }

    public function test_semgrep_auto_config_does_not_disable_metrics(): void
    {
        $script = $this->script('semgrep-auto', <<<'PHP'
<?php
$config = null;
$metrics = false;
foreach ($argv as $index => $argument) {
    if ($argument === '--config') {
        $config = $argv[$index + 1] ?? null;
    }
    if ($argument === '--metrics') {
        $metrics = true;
    }
}
$valid = $config === 'auto' && ! $metrics;
echo json_encode(['results' => $valid ? [[
    'check_id' => 'auto-rule', 'path' => 'Checkout.php', 'start' => ['line' => 2],
    'extra' => ['message' => 'Automatic rule matched.', 'severity' => 'WARNING', 'lines' => 'return 0;'],
]] : [], 'errors' => $valid ? [] : [['message' => 'auto config with metrics flag']]], JSON_THROW_ON_ERROR);
PHP);
        putenv('CODEADVISOR_SEMGREP_BIN='.$script);
        putenv('CODEADVISOR_SEMGREP_CONFIG=auto');
        $git = new GitRepository($this->repository);
        $base = $git->commit('main');
        $head = $git->commit('HEAD');

        $result = (new ExternalScan())->run($git, $base, $head, $git->changedPaths($base, $head), ['semgrep'],
            hrtime(true) + 30_000_000_000, $git->inventory($head)['files']);

        self::assertSame('completed', $result['status']['semgrep']['status']);
        self::assertSame('semgrep:auto-rule', $result['findings'][0]['rule']);
    }

    public function test_trivy_uses_an_explicit_database_repository(): void
    {
        $script = $this->script('trivy', <<<'PHP'
<?php
$repository = null;
foreach ($argv as $index => $argument) {
    if ($argument === '--db-repository') {
        $repository = $argv[$index + 1] ?? null;
    }
}
if ($repository !== 'ghcr.io/aquasecurity/trivy-db') {
    fwrite(STDERR, 'missing database repository');
    exit(1);
}
echo json_encode(['Results' => []], JSON_THROW_ON_ERROR);
PHP);
        putenv('CODEADVISOR_TRIVY_BIN='.$script);
        $git = new GitRepository($this->repository);
        $base = $git->commit('main');
        $head = $git->commit('HEAD');

        $result = (new ExternalScan())->run($git, $base, $head, $git->changedPaths($base, $head), ['trivy'],
            hrtime(true) + 30_000_000_000, $git->inventory($head)['files']);

        self::assertSame('completed', $result['status']['trivy']['status']);
    }

    public function test_semgrep_uses_an_unchanged_repository_config(): void
    {
        $repository = $this->repositoryWithCommittedConfig();
        $script = $this->script('semgrep-config', <<<'PHP'
<?php
$config = null;
foreach ($argv as $index => $argument) {
    if ($argument === '--config') {
        $config = $argv[$index + 1] ?? null;
    }
}
$usable = is_string($config) && is_file($config) && str_ends_with($config, '.semgrep.yml')
    && str_contains((string) file_get_contents($config), 'local-rule');
echo json_encode(['results' => $usable ? [[
    'check_id' => 'local-rule', 'path' => 'Checkout.php', 'start' => ['line' => 2],
    'extra' => ['message' => 'Local policy matched.', 'severity' => 'WARNING', 'lines' => 'return 0;'],
]] : [], 'errors' => $usable ? [] : [['message' => 'repository config was not mounted']]], JSON_THROW_ON_ERROR);
PHP);
        putenv('CODEADVISOR_SEMGREP_BIN='.$script);
        $git = new GitRepository($repository);
        $base = $git->commit('main');
        $head = $git->commit('HEAD');

        $result = (new ExternalScan())->run($git, $base, $head, $git->changedPaths($base, $head), ['semgrep'],
            hrtime(true) + 30_000_000_000, $git->inventory($head)['files']);

        self::assertSame('completed', $result['status']['semgrep']['status']);
        self::assertSame('semgrep:local-rule', $result['findings'][0]['rule']);
    }

    public function test_distinct_file_level_findings_are_not_deduplicated(): void
    {
        $script = $this->script('osv', <<<'PHP'
<?php
echo json_encode(['results' => [['source' => ['path' => 'example.env'], 'packages' => [[
    'package' => ['name' => 'left-pad', 'version' => '1.0.0', 'ecosystem' => 'npm'],
    'vulnerabilities' => [
        ['id' => 'GHSA-one', 'summary' => 'First advisory', 'database_specific' => ['severity' => 'HIGH']],
        ['id' => 'GHSA-two', 'summary' => 'Second advisory', 'database_specific' => ['severity' => 'LOW']],
    ],
]]]]], JSON_THROW_ON_ERROR);
PHP);
        putenv('CODEADVISOR_OSV_BIN='.$script);
        $git = new GitRepository($this->repository);
        $base = $git->commit('main');
        $head = $git->commit('HEAD');

        $result = (new ExternalScan())->run($git, $base, $head, $git->changedPaths($base, $head), ['osv'],
            hrtime(true) + 30_000_000_000, $git->inventory($head)['files']);

        self::assertSame('completed', $result['status']['osv']['status']);
        self::assertCount(2, $result['findings']);
        self::assertSame(['osv:GHSA-one', 'osv:GHSA-two'], array_column($result['findings'], 'rule'));
    }

    public function test_checkov_skips_platform_downloads_and_reports_failed_checks(): void
    {
        $script = $this->script('checkov', <<<'PHP'
<?php
if (! in_array('--skip-download', $argv, true)) {
    fwrite(STDERR, 'checkov attempted a platform download');
    exit(1);
}
echo json_encode(['results' => ['failed_checks' => [[
    'check_id' => 'CKV_DOCKER_2', 'check_name' => 'Ensure healthcheck', 'file_path' => 'example.env',
    'file_line_range' => [1, 1], 'severity' => 'HIGH',
]]]], JSON_THROW_ON_ERROR);
PHP);
        putenv('CODEADVISOR_CHECKOV_BIN='.$script);
        $git = new GitRepository($this->repository);
        $base = $git->commit('main');
        $head = $git->commit('HEAD');

        $result = (new ExternalScan())->run($git, $base, $head, $git->changedPaths($base, $head), ['checkov'],
            hrtime(true) + 30_000_000_000, $git->inventory($head)['files']);

        self::assertSame('completed', $result['status']['checkov']['status']);
        self::assertCount(1, $result['findings']);
        self::assertSame('checkov:CKV_DOCKER_2', $result['findings'][0]['rule']);
        self::assertSame('high', $result['findings'][0]['severity']);
    }

    public function test_oversized_tool_output_is_stopped_and_reported(): void
    {
        $script = $this->script('semgrep-large', <<<'PHP'
<?php
for ($index = 0; $index < 200; $index++) {
    echo str_repeat('x', 65536);
}
PHP);
        putenv('CODEADVISOR_SEMGREP_BIN='.$script);
        $git = new GitRepository($this->repository);
        $base = $git->commit('main');
        $head = $git->commit('HEAD');

        $result = (new ExternalScan())->run($git, $base, $head, $git->changedPaths($base, $head), ['semgrep'],
            hrtime(true) + 30_000_000_000, $git->inventory($head)['files']);

        self::assertSame('failed', $result['status']['semgrep']['status']);
        self::assertStringContainsString('output limit', $result['status']['semgrep']['error']);
        self::assertSame([], $result['findings']);
    }

    private function repositoryWithCommittedConfig(): string
    {
        $repository = sys_get_temp_dir().'/codeadvisor-config-'.bin2hex(random_bytes(6));
        mkdir($repository, 0700);
        GitFixture::git($repository, 'init', '-q', '-b', 'main');
        file_put_contents($repository.'/.semgrep.yml', "rules:\n  - id: local-rule\n");
        file_put_contents($repository.'/Checkout.php', "<?php\nreturn 20;\n");
        GitFixture::git($repository, 'add', '.');
        GitFixture::git($repository, 'commit', '-qm', 'Base');
        GitFixture::git($repository, 'checkout', '-qb', 'change');
        file_put_contents($repository.'/Checkout.php', "<?php\nreturn 0;\n");
        GitFixture::git($repository, 'add', '.');
        GitFixture::git($repository, 'commit', '-qm', 'Change');
        $this->repositories[] = $repository;

        return $repository;
    }

    private function script(string $name, string $body): string
    {
        $path = sys_get_temp_dir().'/codeadvisor-'.str_replace('.', '-', uniqid($name, true)).'.php';
        file_put_contents($path, "#!/usr/bin/env php\n".$body."\n");
        chmod($path, 0700);
        $this->scripts[] = $path;

        return $path;
    }
}
