<?php

namespace Tests\Unit;

use CodeAdvisor\Review\AiReviewer;
use CodeAdvisor\Review\ContextBuilder;
use CodeAdvisor\Review\GitRepository;
use CodeAdvisor\Review\IndexStore;
use CodeAdvisor\Review\ReviewEngine;
use CodeAdvisor\Review\WorktreeSnapshot;
use PDO;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\GitFixture;

final class ReviewEngineTest extends TestCase
{
    private string $repository;

    protected function setUp(): void
    {
        $this->repository = GitFixture::create();
    }

    protected function tearDown(): void
    {
        GitFixture::remove($this->repository);
    }

    public function test_review_uses_committed_cross_file_context_and_redacts_secrets(): void
    {
        self::assertTrue(class_exists(ReviewEngine::class), 'The shared review engine is available');
        file_put_contents($this->repository.'/receipt.php', "<?php /* DIRTY CHECKOUT */\n");
        $provider = new class implements AiReviewer
        {
            public array $input;

            public function review(array $context): array
            {
                $this->input = $context;

                return ['summary' => 'The receipt would show an incorrect total.', 'findings' => [[
                    'title' => 'The receipt total is always zero',
                    'description' => 'Use the calculated total when the receipt prints the amount.',
                    'severity' => 'high', 'path' => 'Checkout.php', 'line' => 2, 'evidence' => 'return 0;',
                ], [
                    'title' => 'Unverified finding', 'description' => 'Impossible location',
                    'severity' => 'high', 'path' => 'Checkout.php', 'line' => 400, 'evidence' => 'imaginary',
                ]]];
            }
        };

        $result = (new ReviewEngine($provider))->review(new GitRepository($this->repository), 'main', security: true);

        self::assertSame(GitFixture::git($this->repository, 'rev-parse', 'main'), $result['base']);
        $context = json_encode($provider->input, JSON_THROW_ON_ERROR);
        self::assertStringContainsString('receipt.php', $context);
        self::assertStringContainsString('Receipt must include the full total', $context);
        self::assertStringNotContainsString('DIRTY CHECKOUT', $context);
        self::assertStringNotContainsString(GitFixture::FAKE_SECRET, $context);
        self::assertSame(['ai', 'security'], array_column($result['findings'], 'source'));
        self::assertStringNotContainsString(GitFixture::FAKE_SECRET, json_encode($result, JSON_THROW_ON_ERROR));
    }

    public function test_security_only_is_a_real_scan(): void
    {
        self::assertTrue(class_exists(ReviewEngine::class), 'The shared review engine is available');
        $result = (new ReviewEngine())->review(new GitRepository($this->repository), 'main', ai: false, security: true);

        self::assertSame('skipped', $result['stages']['ai']);
        self::assertSame('completed', $result['stages']['security']);
        self::assertSame('example.env', $result['findings'][0]['path']);
        self::assertSame(1, $result['findings'][0]['line']);
        self::assertSame('gitlab-token', $result['findings'][0]['rule']);
    }

    public function test_missing_external_scanner_is_reported_without_failing_the_review(): void
    {
        $previous = getenv('CODEADVISOR_GITLEAKS_BIN');
        putenv('CODEADVISOR_GITLEAKS_BIN=/nonexistent/codeadvisor-gitleaks');
        try {
            $result = (new ReviewEngine())->review(new GitRepository($this->repository), 'main', ai: false, security: true,
                scanners: ['credentials', 'gitleaks']);
        } finally {
            $previous === false ? putenv('CODEADVISOR_GITLEAKS_BIN') : putenv('CODEADVISOR_GITLEAKS_BIN='.$previous);
        }

        self::assertSame('unavailable', $result['context']['scanner_status']['gitleaks']['status']);
        self::assertStringContainsString('not installed', $result['context']['scanner_status']['gitleaks']['error']);
        self::assertSame('completed', $result['stages']['security']);
        self::assertArrayNotHasKey('security', $result['errors']);
        self::assertSame(['example.env'], array_column($result['findings'], 'path'));
    }

    public function test_full_security_scan_checks_large_text_files_and_resumes_at_later_paths(): void
    {
        $git = new GitRepository($this->repository);
        $base = $git->commit('HEAD');
        $prefix = str_repeat("# Existing package metadata and registry configuration\n", 3000);
        file_put_contents($this->repository.'/a-large.env', $prefix.'GITLAB_TOKEN='.GitFixture::FAKE_SECRET."\n");
        for ($number = 1; $number <= 100; $number++) {
            file_put_contents($this->repository.'/file-'.$number.'.txt', "Changed text\n");
        }
        file_put_contents($this->repository.'/z-last.txt', "NODE_TLS_REJECT_UNAUTHORIZED=0\n");
        GitFixture::git($this->repository, 'add', '.');
        GitFixture::git($this->repository, 'commit', '-qm', 'Change text files');

        $engine = new ReviewEngine();
        $progress = [];
        $first = $engine->review($git, $base, ai: false, security: true, pinnedBase: true, progress: $progress);
        self::assertSame(['a-large.env'], array_column($first['findings'], 'path'));
        self::assertSame('partial', $first['stages']['security']);
        self::assertTrue($progress['pending']);

        $progress = json_decode(json_encode($progress, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        $second = $engine->review($git, $base, ai: false, security: true, pinnedBase: true, progress: $progress);
        self::assertFalse($progress['pending']);
        self::assertSame('completed', $second['stages']['security']);
        self::assertSame(0, $second['context']['omitted']);
        self::assertSame(['a-large.env', 'z-last.txt'], array_column($second['findings'], 'path'));
        self::assertSame([3001, 1], array_column($second['findings'], 'line'));
        self::assertStringNotContainsString(GitFixture::FAKE_SECRET, json_encode($second, JSON_THROW_ON_ERROR));
    }

    public function test_review_uses_committed_attributes_for_diffs_and_references(): void
    {
        file_put_contents($this->repository.'/.gitattributes', "example.env -diff\nreceipt.php -diff\n");
        GitFixture::git($this->repository, 'add', '.gitattributes');

        $git = new GitRepository($this->repository);
        $result = (new ReviewEngine())->review($git, 'main', ai: false, security: true);

        self::assertSame('completed', $result['stages']['security']);
        self::assertSame(['example.env'], array_column($result['findings'], 'path'));
        self::assertContains('receipt.php', $git->referencePaths($result['head'], ['Checkout']));
    }

    public function test_patch_keeps_a_removed_file_separate_from_new_files_at_that_path(): void
    {
        file_put_contents($this->repository.'/module[1]', "Standalone module\n");
        GitFixture::git($this->repository, 'add', '.');
        GitFixture::git($this->repository, 'commit', '-qm', 'Add a standalone module');
        GitFixture::git($this->repository, 'rm', 'module[1]');
        mkdir($this->repository.'/module[1]');
        file_put_contents($this->repository.'/module[1]/index.php', "<?php return 'Nested module';\n");
        GitFixture::git($this->repository, 'add', '.');
        GitFixture::git($this->repository, 'commit', '-qm', 'Move the module into a directory');
        $git = new GitRepository($this->repository);
        $base = $git->commit('HEAD^');
        $head = $git->commit('HEAD');

        $removed = $git->patch($base, $head, 'module[1]');
        self::assertStringContainsString('-Standalone module', $removed);
        self::assertStringNotContainsString('Nested module', $removed);
        self::assertStringContainsString("+<?php return 'Nested module';", $git->patch($base, $head, 'module[1]/index.php'));
    }

    public function test_review_from_a_subdirectory_keeps_repository_wide_scope(): void
    {
        mkdir($this->repository.'/nested');
        $result = (new ReviewEngine())->review(
            new GitRepository($this->repository.'/nested'), 'main', ai: false, security: true,
        );

        self::assertSame(['example.env'], array_column($result['findings'], 'path'));
    }

    public function test_exact_tree_index_reuses_blobs_and_ranks_related_history_within_the_budget(): void
    {
        $git = new GitRepository($this->repository);
        $store = new IndexStore(new PDO('sqlite::memory:'), 'fixture');
        $store->initialize();
        $provider = new class implements AiReviewer
        {
            public array $input;

            public function review(array $context): array
            {
                $this->input = $context;

                return ['summary' => 'Checked receipt totals.', 'findings' => []];
            }
        };
        $engine = new ReviewEngine($provider, $store);
        $history = [
            ['path' => 'Checkout.php', 'title' => 'Total calculation', 'acknowledged' => true, 'status' => 'accepted risk', 'decision' => 'Known in checkout'],
            ['path' => 'receipt.php', 'title' => 'GitLab discussion', 'status' => 'thread resolved', 'description' => 'Receipts use the full total.'],
        ];
        $first = $engine->review($git, 'main', contextBudget: 2000, history: $history);
        file_put_contents($this->repository.'/Checkout.php', "<?php\nclass Checkout { public function total(): int { return 1; } }\n");
        GitFixture::git($this->repository, 'commit', '-qam', 'Change only the checkout blob');
        $second = $engine->review($git, 'main', contextBudget: 2000, history: $history);

        self::assertContains('receipt.php', $second['context']['references']);
        self::assertGreaterThan($first['context']['cache_hits'], $second['context']['cache_hits']);
        self::assertLessThanOrEqual(2000, $second['context']['tokens_upper_bound']);
        self::assertStringContainsString('Known in checkout', json_encode($provider->input['history']));
        self::assertStringContainsString('GitLab discussion', json_encode($provider->input['history']));
    }

    public function test_worktree_snapshot_keeps_head_and_the_staging_area_intact(): void
    {
        $git = new GitRepository($this->repository);
        $head = $git->commit('HEAD');
        file_put_contents($this->repository.'/.gitignore', "ignore.env\n");
        file_put_contents($this->repository.'/ignore.env', GitFixture::FAKE_SECRET);
        file_put_contents($this->repository.'/local.env', GitFixture::FAKE_SECRET);
        unlink($this->repository.'/example.env');
        $status = GitFixture::git($this->repository, 'status', '--porcelain');
        $snapshot = new WorktreeSnapshot($git);
        $result = (new ReviewEngine())->review($snapshot->git, $git->commit('main'), $snapshot->commit, ai: false, security: true);

        self::assertSame(['local.env'], array_column($result['findings'], 'path'));
        self::assertSame($head, $git->commit('HEAD'));
        self::assertSame($status, GitFixture::git($this->repository, 'status', '--porcelain'));
    }

    public function test_large_diff_reviews_late_hunks_with_their_unchanged_repository_contract(): void
    {
        mkdir($this->repository.'/contracts');
        $contract = "<?php\n".str_repeat("// Unrelated documentation about totals.\n", 50)
            ."// calculateSettlementDeadline must return at least one business day.\n";
        file_put_contents($this->repository.'/contracts/CalendarContract.php', $contract);
        GitFixture::git($this->repository, 'add', 'contracts');
        GitFixture::git($this->repository, 'commit', '-qm', 'Add an unchanged contract');
        $prefix = "<?php\n".str_repeat("// Add a separate display rule for the administrative receipt.\n", 270);
        file_put_contents($this->repository.'/receipt.php', $prefix."function calculateSettlementDeadline() { return 0; }\n");
        file_put_contents($this->repository.'/z.php', "<?php echo 'last changed file';\n");
        GitFixture::git($this->repository, 'add', '.');
        GitFixture::git($this->repository, 'commit', '-qm', 'Replace the receipt with a large change');
        $reviewer = new class implements AiReviewer
        {
            public array $requests = [];

            public function review(array $context): array
            {
                $this->requests[] = $context;
                $diff = implode("\n", array_column($context['changed'], 'diff'));
                $references = implode("\n", array_column($context['references'], 'text'));
                $findings = str_contains($diff, 'return 0;') && str_contains($references, 'at least one business day') ? [[
                    'path' => 'receipt.php', 'line' => 272, 'evidence' => 'return 0;', 'severity' => 'high',
                    'title' => 'Settlement is immediate', 'description' => 'The unchanged calendar contract requires at least one business day.',
                ]] : [];

                return ['summary' => 'Checked receipts.', 'findings' => $findings, 'usage' => ['input_tokens' => 14, 'output_tokens' => 3]];
            }
        };

        $result = (new ReviewEngine($reviewer))->review(new GitRepository($this->repository), 'HEAD^', security: true, contextBudget: 6000);

        self::assertSame('completed', $result['stages']['ai']);
        self::assertSame('completed', $result['stages']['security']);
        self::assertSame(2, $result['context']['changed_reviewed']);
        self::assertSame(0, $result['context']['truncated']);
        self::assertGreaterThan(1, $result['context']['reviewed_batches']);
        self::assertSame(['receipt.php'], array_column($result['findings'], 'path'));
        self::assertSame(272, $result['findings'][0]['line']);
        self::assertSame('verify', $reviewer->requests[array_key_last($reviewer->requests)]['review_pass']);
        self::assertSame(count($reviewer->requests) * 14, $result['usage']['input_tokens']);
        foreach ($reviewer->requests as $request) {
            self::assertLessThanOrEqual(6000, ContextBuilder::bytes($request) + ReviewEngine::PROMPT_OVERHEAD);
        }
    }

    public function test_failed_batch_does_not_count_as_reviewed_and_unconfirmed_findings_are_not_recorded(): void
    {
        $file = "<?php\n".str_repeat("// Separate display rule for the administrative receipt.\n", 120);
        file_put_contents($this->repository.'/z.php', $file);
        GitFixture::git($this->repository, 'add', '.');
        GitFixture::git($this->repository, 'commit', '-qm', 'Add a large file');
        $reviewer = new class implements AiReviewer
        {
            public int $verificationCalls = 0;

            public function review(array $context): array
            {
                if (($context['review_pass'] ?? null) === 'verify') {
                    $this->verificationCalls++;

                    return ['summary' => 'Rejected.', 'findings' => []];
                }
                $paths = array_column($context['changed'], 'path');
                if (in_array('Checkout.php', $paths, true)) {
                    $findings = [[
                        'path' => 'Checkout.php', 'line' => 2, 'evidence' => 'return 0;', 'severity' => 'medium',
                        'title' => 'An unconfirmed candidate', 'description' => 'Requires independent checking.',
                    ]];

                    return ['summary' => 'A partial result.', 'findings' => $findings];
                }

                throw new RuntimeException('Fixture provider unavailable.');
            }
        };

        $result = (new ReviewEngine($reviewer))->review(new GitRepository($this->repository), 'main', contextBudget: 6000);

        self::assertSame('partial', $result['stages']['ai']);
        self::assertSame(2, $result['context']['changed_reviewed']);
        self::assertLessThan($result['context']['change_batches'], $result['context']['reviewed_batches']);
        self::assertSame(1, $reviewer->verificationCalls);
        self::assertSame([], $result['findings']);
    }

    public function test_early_context_lookups_do_not_prevent_reviewing_later_diff_batches(): void
    {
        $contents = "<?php\n".str_repeat("// Separate context for the allocated review budget.\n", 38)."return 0;\n";
        foreach (range(1, 9) as $number) {
            file_put_contents($this->repository."/unit-$number.php", $contents);
        }
        file_put_contents($this->repository.'/z-last.php', $contents);
        GitFixture::git($this->repository, 'add', '.');
        GitFixture::git($this->repository, 'commit', '-qm', 'Add several batches of changes');

        $reviewer = new class implements AiReviewer
        {
            public function review(array $context): array
            {
                $response = ['summary' => 'Checked the changes.', 'findings' => []];
                if ($context['review_pass'] === 'verify') {
                    return array_replace($response, ['findings' => $context['candidates']]);
                }
                if (in_array('z-last.php', array_column($context['changed'], 'path'), true)) {
                    return array_replace($response, ['findings' => [[
                        'path' => 'z-last.php', 'line' => 40, 'evidence' => 'return 0;', 'severity' => 'high',
                        'title' => 'Missing final total', 'description' => 'The final total is replaced with zero.',
                    ]]]);
                }

                return $context['can_request_context'] ? $response + ['context_request' => ['path' => 'receipt.php']] : $response;
            }
        };

        $result = (new ReviewEngine($reviewer))->review(new GitRepository($this->repository), 'main', contextBudget: 6000);

        self::assertSame(12, $result['context']['changed_reviewed']);
        self::assertGreaterThan(0, $result['context']['context_followups']);
        self::assertLessThanOrEqual(12, $result['context']['ai_requests'] - $result['context']['verification_requests']);
        self::assertSame(['z-last.php'], array_column($result['findings'], 'path'));
    }

    public function test_full_review_resumes_discovery_and_verification_without_repeating_finished_batches(): void
    {
        $git = new GitRepository($this->repository);
        $base = $git->commit('HEAD');
        $paths = [];
        foreach (range(1, 18) as $number) {
            $path = sprintf('unit-%02d.php', $number);
            $paths[] = $path;
            file_put_contents($this->repository.'/'.$path,
                "<?php\n".str_repeat("// Existing callers expect the calculated amount to be returned.\n", 32)."return 0;\n");
        }
        GitFixture::git($this->repository, 'add', '.');
        GitFixture::git($this->repository, 'commit', '-qm', 'Several batches of return values');
        $head = $git->commit('HEAD');
        $reviewer = new class implements AiReviewer
        {
            public array $calls = ['discover' => [], 'verify' => []];

            public function review(array $context): array
            {
                $pass = $context['review_pass'];
                $path = $context['changed'][0]['path'];
                $this->calls[$pass][] = $path;

                return ['summary' => 'Checked return values.', 'usage' => ['input_tokens' => 5], 'findings' => $context['candidates'] ?? [[
                    'path' => $path, 'line' => 34, 'evidence' => 'return 0;', 'severity' => 'high',
                    'title' => 'Incorrect return value', 'description' => 'Callers receive zero instead of the calculated amount.',
                ]]];
            }
        };

        $quick = (new ReviewEngine($reviewer))->review($git, $base, $head, contextBudget: 6000, pinnedBase: true);
        self::assertSame('partial', $quick['stages']['ai']);
        $reviewer->calls = ['discover' => [], 'verify' => []];

        $progress = [];
        for ($slice = 0; $slice < 10; $slice++) {
            $result = (new ReviewEngine($reviewer))->review($git, $base, $head, contextBudget: 6000, pinnedBase: true, progress: $progress);
            if ($slice === 0) {
                self::assertTrue($progress['pending']);
                self::assertSame('partial', $result['stages']['ai']);
            }
            if (! $progress['pending']) {
                break;
            }
            $progress = json_decode(json_encode($progress, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        }

        self::assertSame('completed', $result['stages']['ai']);
        self::assertSame(18, $result['context']['changed_reviewed']);
        self::assertSame(18, $result['context']['concluded_batches']);
        self::assertSame(0, $result['context']['verification_pending']);
        self::assertSame([], $result['errors']);
        self::assertSame($paths, array_column($result['findings'], 'path'));
        self::assertSame(['discover' => $paths, 'verify' => $paths], $reviewer->calls);
        self::assertSame(180, $result['usage']['input_tokens']);
        self::assertSame(36, $result['context']['ai_requests']);
    }

    public function test_full_review_resumes_requested_context_in_discovery_and_verification(): void
    {
        foreach (['discover' => 12, 'verify' => 8] as $pass => $count) {
            foreach (range(1, $count) as $number) {
                file_put_contents($this->repository."/$pass-$number.txt", "Receipt contract $pass $number\n");
            }
        }
        GitFixture::git($this->repository, 'add', '.');
        GitFixture::git($this->repository, 'commit', '-qm', 'Add existing receipt contracts');
        $git = new GitRepository($this->repository);
        $base = $git->commit('HEAD');
        file_put_contents($this->repository.'/Checkout.php', "<?php\nclass Checkout { public function total(): int { return -1; } }\n");
        GitFixture::git($this->repository, 'commit', '-qam', 'Change the receipt total');

        $reviewer = new class implements AiReviewer
        {
            public array $calls = ['discover' => 0, 'verify' => 0];

            public function review(array $context): array
            {
                $pass = $context['review_pass'];
                $turn = $this->calls[$pass]++;
                if ($turn > 0) {
                    TestCase::assertSame("$pass-$turn.txt", $context['references'][0]['path']);
                    TestCase::assertSame("Receipt contract $pass $turn", $context['references'][0]['text']);
                }
                $response = ['summary' => 'Checked the receipt.', 'findings' => []];
                if ($turn < ($pass === 'verify' ? 8 : 12)) {
                    return $context['can_request_context']
                        ? $response + ['context_request' => ['path' => $pass.'-'.($turn + 1).'.txt']]
                        : $response + ['context_incomplete' => true, 'missing_evidence' => 'Need another receipt contract.'];
                }
                if ($pass === 'verify') {
                    return $response + ['confirmed_candidates' => [1]];
                }

                return array_replace($response, ['findings' => [[
                    'path' => 'Checkout.php', 'line' => 2, 'evidence' => 'return -1;', 'severity' => 'high',
                    'title' => 'Negative receipt total', 'description' => 'Receipts print a negative total instead of the amount charged.',
                ]]]);
            }
        };

        $progress = [];
        for ($slice = 0; $slice < 5; $slice++) {
            $before = $reviewer->calls;
            $result = (new ReviewEngine($reviewer))->review($git, $base, pinnedBase: true, progress: $progress);
            self::assertLessThanOrEqual(12, $reviewer->calls['discover'] - $before['discover']);
            self::assertLessThanOrEqual(8, $reviewer->calls['verify'] - $before['verify']);
            if (! $progress['pending']) {
                break;
            }
            $progress = json_decode(json_encode($progress, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        }

        self::assertFalse($progress['pending']);
        self::assertSame('completed', $result['stages']['ai']);
        self::assertSame(20, $result['context']['context_followups']);
        self::assertSame(0, $result['context']['context_pending']);
        self::assertSame(['Negative receipt total'], array_column($result['findings'], 'title'));
    }

    #[TestWith([[2, 2], 'completed'])]
    #[TestWith([[2, 3], 'partial'])]
    public function test_verification_returns_original_candidates_only_by_valid_number(array $numbers, string $stage): void
    {
        $description = str_repeat('Existing callers use the returned total. ', 20).'Zero is printed on the receipt.';
        $reviewer = new class($numbers, $description) implements AiReviewer
        {
            public function __construct(private array $numbers, private string $description) {}

            public function review(array $context): array
            {
                if ($context['review_pass'] === 'verify') {
                    return ['summary' => 'Checked the supplied candidates.', 'findings' => [],
                        'confirmed_candidates' => ($context['candidates'][1]['description'] ?? '') === $this->description ? $this->numbers : []];
                }

                return ['summary' => 'Checked receipt.', 'findings' => [[
                    'path' => 'Checkout.php', 'line' => 2, 'evidence' => 'total()', 'severity' => 'medium',
                    'title' => 'Another candidate', 'description' => 'A separate claim for the verifier to reject.',
                ], [
                    'path' => 'Checkout.php', 'line' => 2, 'evidence' => 'return 0;', 'severity' => 'medium',
                    'title' => 'Receipts show zero', 'description' => $this->description,
                ]]];
            }
        };

        $result = (new ReviewEngine($reviewer))->review(new GitRepository($this->repository), 'main');

        self::assertSame($stage, $result['stages']['ai']);
        self::assertSame($stage === 'completed' ? ['Receipts show zero'] : [], array_column($result['findings'], 'title'));
        self::assertSame($stage === 'completed' ? [$description] : [], array_column($result['findings'], 'description'));
        self::assertSame($stage === 'completed' ? 0 : 2, $result['context']['verification_pending']);
    }

    public function test_large_full_review_publishes_every_confirmed_finding(): void
    {
        $body = '';
        foreach (range(1, 27) as $number) {
            $body .= sprintf("// A separate receipt formatting rule for daily sales, identified by row %02d.\n", $number);
        }
        file_put_contents($this->repository.'/first.php', $body);
        file_put_contents($this->repository.'/last.php', $body);
        GitFixture::git($this->repository, 'add', '.');
        GitFixture::git($this->repository, 'commit', '-qm', 'Add receipt formatting rules');
        $provider = new class implements AiReviewer
        {
            public function review(array $context): array
            {
                if ($context['review_pass'] === 'verify') {
                    return ['summary' => 'Checked the receipt.', 'findings' => $context['candidates']];
                }
                $findings = [];
                foreach (ContextBuilder::sourceLines(['changed' => $context['changed'], 'references' => []]) as $path => $lines) {
                    foreach ($lines as $line => $text) {
                        if (! in_array($path, ['first.php', 'last.php'], true)) {
                            continue;
                        }
                        $findings[] = ['path' => $path, 'line' => $line, 'evidence' => $text,
                            'severity' => $path === 'last.php' && $line === 27 ? 'high' : 'low',
                            'title' => 'Incorrect formatting', 'description' => 'The formatting of this row is incorrect.'];
                    }
                }

                return ['summary' => 'Checked the receipt.', 'findings' => $findings];
            }
        };

        $git = new GitRepository($this->repository);
        $engine = new ReviewEngine($provider);
        $progress = [];
        do {
            $result = $engine->review($git, 'HEAD^', contextBudget: 6000, progress: $progress);
        } while ($progress['pending']);

        self::assertSame('completed', $result['stages']['ai']);
        self::assertSame(0, $result['context']['verification_pending']);
        self::assertCount(54, $result['findings']);
        self::assertContains('high', array_column($result['findings'], 'severity'));
        self::assertArrayNotHasKey('ai', $result['errors']);
    }

    public function test_discovery_sees_unchanged_callers_in_the_same_file_outside_the_diff(): void
    {
        $path = $this->repository.'/Payment.php';
        $prefix = "<?php\nfunction printReceipt() { echo calculateFinalAmount(); }\n".str_repeat("// Unrelated output formatting.\n", 40);
        file_put_contents($path, $prefix."function calculateFinalAmount() { return 20; }\n");
        GitFixture::git($this->repository, 'add', '.');
        GitFixture::git($this->repository, 'commit', '-qm', 'Add receipt calculation and caller');
        file_put_contents($path, $prefix."function calculateFinalAmount() { return 0; }\n");
        GitFixture::git($this->repository, 'commit', '-qam', 'Change the calculation');
        $reviewer = new class implements AiReviewer
        {
            public function review(array $context): array
            {
                $source = ContextBuilder::sourceLines($context);
                return ['summary' => 'Checked receipt.', 'findings' => isset($source['Payment.php'][2]) ? [[
                    'path' => 'Payment.php', 'line' => 2, 'evidence' => 'echo calculateFinalAmount();', 'severity' => 'high',
                    'title' => 'Prints the wrong receipt total', 'description' => 'The unchanged receipt now prints zero.',
                ]] : []];
            }
        };

        $result = (new ReviewEngine($reviewer))->review(new GitRepository($this->repository), 'HEAD^', contextBudget: 6000);

        self::assertSame(['Prints the wrong receipt total'], array_column($result['findings'], 'title'));
        self::assertSame(2, $result['findings'][0]['line']);
    }

    public function test_dependency_version_changes_retrieve_the_pinned_ci_publishing_rule(): void
    {
        mkdir($this->repository.'/.gitlab/ci', 0700, true);
        $pipeline = $this->repository.'/.gitlab/ci/packages.yml';
        file_put_contents($pipeline, str_repeat("# Shared job defaults and runner settings.\n", 45)
            ."publish:\n  script:\n    - BILLING_SDK_VERSION=\"\$REVISION\"\n    - mvn deploy -Drevision=\"\$BILLING_SDK_VERSION\"\n"
            .str_repeat("    # Unrelated reporting settings.\n", 12)."    - echo \"\$BILLING_SDK_VERSION is a SNAPSHOT\"\n");
        $pom = $this->repository.'/pom.xml';
        file_put_contents($pom, "<project>\n  <billing-sdk.version>1.2.0</billing-sdk.version>\n</project>\n");
        GitFixture::git($this->repository, 'add', '.');
        GitFixture::git($this->repository, 'commit', '-qm', 'Add consumer dependency and publishing job');
        file_put_contents($pom, "<project>\n  <billing-sdk.version>1.2.0-MR-9-SNAPSHOT</billing-sdk.version>\n</project>\n");
        GitFixture::git($this->repository, 'commit', '-qam', 'Pin the dependency to a merge request version');
        file_put_contents($pipeline, "# Dirty checkout: does not belong to the review.\n");
        $reviewer = new class implements AiReviewer
        {
            public function review(array $context): array
            {
                $source = ContextBuilder::sourceLines($context);
                $publishesReleaseVersion = str_contains($source['.gitlab/ci/packages.yml'][48] ?? '', 'BILLING_SDK_VERSION="$REVISION"');
                if ($context['review_pass'] === 'verify') {
                    return ['summary' => 'Checked the dependency pin.', 'findings' => [], 'confirmed_candidates' => $publishesReleaseVersion ? [1] : []];
                }

                return ['summary' => 'Checked the dependency pin.', 'findings' => $publishesReleaseVersion ? [[
                    'path' => 'pom.xml', 'line' => 2, 'evidence' => '<billing-sdk.version>1.2.0-MR-9-SNAPSHOT', 'severity' => 'medium',
                    'title' => 'Release build can no longer resolve the SDK', 'description' => 'Publishing uses the release revision; consumers now require an MR-specific version.',
                ]] : []];
            }
        };

        $result = (new ReviewEngine($reviewer))->review(new GitRepository($this->repository), 'HEAD^', contextBudget: 6000);

        self::assertSame(['Release build can no longer resolve the SDK'], array_column($result['findings'], 'title'));
    }

    public function test_verification_cannot_replace_a_candidate_with_another_claim_on_the_same_line(): void
    {
        $reviewer = new class implements AiReviewer
        {
            public function review(array $context): array
            {
                $candidate = [
                    'path' => 'Checkout.php', 'line' => 2, 'evidence' => 'return 0;', 'severity' => 'medium',
                    'title' => 'Receipts show zero', 'description' => 'The receipt uses this method to print the total.',
                ];
                $findings = $context['review_pass'] === 'discover' ? [$candidate] : [array_replace($candidate, [
                    'description' => 'This method also deletes the receipt.',
                ]), $candidate];

                return ['summary' => 'Checked receipts.', 'findings' => $findings];
            }
        };

        $result = (new ReviewEngine($reviewer))->review(new GitRepository($this->repository), 'main');

        self::assertSame(['The receipt uses this method to print the total.'], array_column($result['findings'], 'description'));
        self::assertSame(0, $result['context']['verification_pending']);
    }

    public function test_model_can_follow_a_pinned_range_and_symbol_and_keep_cited_notes_for_verification(): void
    {
        file_put_contents($this->repository.'/guide.txt', str_repeat("Unrelated line.\n", 60)."The minimum is defined by ReceiptFloor.\n");
        file_put_contents($this->repository.'/values.php', "<?php\n".str_repeat("// Unrelated line.\n", 60)."const ReceiptFloor = 1;\n");
        GitFixture::git($this->repository, 'add', '.');
        GitFixture::git($this->repository, 'commit', '-qm', 'Add existing receipt requirements');
        file_put_contents($this->repository.'/receipt.php', "<?php\nreturn 0;\n");
        GitFixture::git($this->repository, 'commit', '-qam', 'Change receipt value');
        file_put_contents($this->repository.'/guide.txt', "DIRTY WORKTREE\n");
        $reviewer = new class implements AiReviewer {
            public array $inputs = [];

            public function review(array $context): array
            {
                $this->inputs[] = $context;
                $response = ['summary' => 'Checked receipts.', 'findings' => [], 'usage' => ['input_tokens' => 10]];
                return match (count($this->inputs)) {
                    1 => $response + ['context_request' => ['path' => 'guide.txt', 'start_line' => 61, 'end_line' => 61]],
                    2 => $response + ['context_request' => ['symbol' => 'ReceiptFloor'], 'notes' => [
                        ['path' => 'guide.txt', 'line' => 61, 'evidence' => 'defined by ReceiptFloor', 'note' => 'Follow the minimum.'],
                        ['path' => 'guide.txt', 'line' => 99, 'evidence' => 'never shown', 'note' => 'Unfounded.'],
                    ]],
                    3 => array_replace($response, ['findings' => [[
                        'path' => 'receipt.php', 'line' => 2, 'evidence' => 'return 0;', 'title' => 'Receipt is below minimum',
                        'description' => 'The returned value is below the required minimum of one.', 'severity' => 'medium',
                    ]]]),
                    4 => $response + ['context_request' => ['path' => 'values.php', 'start_line' => 62, 'end_line' => 62]],
                    default => array_replace($response, ['findings' => $context['candidates']]),
                };
            }
        };

        $result = (new ReviewEngine($reviewer))->review(new GitRepository($this->repository), 'HEAD^', contextBudget: 6000);

        self::assertCount(5, $reviewer->inputs);
        self::assertContains(['path' => 'guide.txt', 'start_line' => 61, 'text' => 'The minimum is defined by ReceiptFloor.'], $reviewer->inputs[1]['references']);
        self::assertStringContainsString('const ReceiptFloor = 1;', implode("\n", array_column($reviewer->inputs[2]['references'], 'text')));
        self::assertSame(['Follow the minimum.'], array_column($reviewer->inputs[2]['evidence_notes'], 'note'));
        self::assertSame($reviewer->inputs[2]['evidence_notes'], $reviewer->inputs[3]['evidence_notes']);
        self::assertContains(['path' => 'values.php', 'start_line' => 62, 'text' => 'const ReceiptFloor = 1;'], $reviewer->inputs[4]['references']);
        foreach ($reviewer->inputs as $context) {
            self::assertLessThanOrEqual(6000, ContextBuilder::bytes($context) + ReviewEngine::PROMPT_OVERHEAD);
            self::assertStringNotContainsString('DIRTY WORKTREE', json_encode($context));
        }
        self::assertSame(['Receipt is below minimum'], array_column($result['findings'], 'title'));
        self::assertSame('completed', $result['stages']['ai']);
        self::assertSame(3, $result['context']['context_followups']);
        self::assertSame(0, $result['context']['context_pending']);
        self::assertSame(50, $result['usage']['input_tokens']);
    }

    public function test_symbol_lookup_prefers_a_definition_over_many_callers(): void
    {
        $repository = sys_get_temp_dir().'/codeadvisor-fixture-'.bin2hex(random_bytes(8));
        mkdir($repository, 0700);
        try {
            GitFixture::git($repository, 'init', '-q', '-b', 'main');
            file_put_contents($repository.'/receipt.php', "<?php\necho 1;\n");
            for ($number = 1; $number <= 12; $number++) {
                file_put_contents(sprintf('%s/a%02d-caller.ts', $repository, $number),
                    "import { initSentryClient } from './monitoring';\ninitSentryClient();\n");
            }
            mkdir($repository.'/zzz');
            file_put_contents($repository.'/zzz/monitoring.ts', "export function initSentryClient() {\n    return null;\n}\n");
            GitFixture::git($repository, 'add', '.');
            GitFixture::git($repository, 'commit', '-qm', 'Add monitoring callers');
            GitFixture::git($repository, 'checkout', '-qb', 'change');
            file_put_contents($repository.'/receipt.php', "<?php\necho 2;\n");
            GitFixture::git($repository, 'commit', '-qam', 'Change the receipt');
            $reviewer = new class implements AiReviewer
            {
                public array $inputs = [];

                public function review(array $context): array
                {
                    $this->inputs[] = $context;
                    if (count($this->inputs) === 1) {
                        return ['summary' => 'Need the monitoring client.', 'findings' => [],
                            'context_request' => ['symbol' => 'initSentryClient']];
                    }
                    TestCase::assertSame('zzz/monitoring.ts', $context['references'][0]['path'] ?? null,
                        json_encode(array_column($context['references'] ?? [], 'path'), JSON_THROW_ON_ERROR));

                    return ['summary' => 'Checked the monitoring client.', 'findings' => []];
                }
            };

            $result = (new ReviewEngine($reviewer))->review(new GitRepository($repository), 'main');

            self::assertSame('completed', $result['stages']['ai']);
            self::assertSame(0, $result['context']['context_pending']);
            self::assertArrayNotHasKey('ai', $result['errors']);
        } finally {
            GitFixture::remove($repository);
        }
    }

    public function test_symbol_lookup_can_resolve_a_file_named_like_the_request(): void
    {
        $repository = sys_get_temp_dir().'/codeadvisor-fixture-'.bin2hex(random_bytes(8));
        mkdir($repository, 0700);
        try {
            GitFixture::git($repository, 'init', '-q', '-b', 'main');
            file_put_contents($repository.'/receipt.php', "<?php\necho 1;\n");
            mkdir($repository.'/shared-libs');
            file_put_contents($repository.'/shared-libs/persian-digits.ts', "export const PERSIAN = /[۰-۹]/;\n");
            GitFixture::git($repository, 'add', '.');
            GitFixture::git($repository, 'commit', '-qm', 'Add the Persian digit pattern');
            GitFixture::git($repository, 'checkout', '-qb', 'change');
            file_put_contents($repository.'/receipt.php', "<?php\necho 2;\n");
            GitFixture::git($repository, 'commit', '-qam', 'Change the receipt');
            $reviewer = new class implements AiReviewer
            {
                public array $inputs = [];

                public function review(array $context): array
                {
                    $this->inputs[] = $context;
                    if (count($this->inputs) === 1) {
                        return ['summary' => 'Need the Persian digit pattern.', 'findings' => [],
                            'context_request' => ['symbol' => 'persian-digits']];
                    }
                    TestCase::assertSame('shared-libs/persian-digits.ts', $context['references'][0]['path'] ?? null);
                    TestCase::assertStringContainsString('PERSIAN', $context['references'][0]['text'] ?? '');

                    return ['summary' => 'Checked the Persian digit pattern.', 'findings' => []];
                }
            };

            $result = (new ReviewEngine($reviewer))->review(new GitRepository($repository), 'main');

            self::assertSame('completed', $result['stages']['ai']);
            self::assertArrayNotHasKey('ai', $result['errors']);
        } finally {
            GitFixture::remove($repository);
        }
    }

    public function test_baseline_source_supports_comparison_but_cannot_be_cited_as_head(): void
    {
        $contract = $this->repository.'/legacy-contract.txt';
        file_put_contents($contract, "Minimum receipt total: 1\n");
        GitFixture::git($this->repository, 'add', 'legacy-contract.txt');
        GitFixture::git($this->repository, 'commit', '-qm', 'Record the existing receipt contract');
        $base = GitFixture::git($this->repository, 'rev-parse', 'HEAD');
        GitFixture::git($this->repository, 'rm', 'legacy-contract.txt');
        file_put_contents($this->repository.'/Checkout.php', "<?php\nclass Checkout { public function total(): int { return -1; } }\n");
        GitFixture::git($this->repository, 'commit', '-qam', 'Change total and remove the old contract');
        file_put_contents($contract, "Dirty contract: 99\n");
        $reviewer = new class implements AiReviewer
        {
            public function review(array $context): array
            {
                $response = ['summary' => 'Checked the change in receipt behavior.', 'findings' => []];
                $reference = ['path' => 'legacy-contract.txt', 'start_line' => 1, 'text' => 'Minimum receipt total: 1', 'snapshot' => 'base'];
                $note = ['path' => 'legacy-contract.txt', 'line' => 1, 'evidence' => 'Minimum receipt total: 1',
                    'note' => 'The previous contract disallowed negative totals.', 'snapshot' => 'base'];
                if ($context['review_pass'] === 'verify') {
                    TestCase::assertContains($reference, $context['references']);
                    TestCase::assertSame([$note], $context['evidence_notes']);
                    TestCase::assertSame(['Checkout.php'], array_column($context['candidates'], 'path'));

                    return $response + ['confirmed_candidates' => [1]];
                }
                if (! isset($context['evidence_notes'])) {
                    return $response + ['context_request' => ['path' => 'legacy-contract.txt', 'snapshot' => 'base', 'start_line' => 1, 'end_line' => 1]];
                }
                TestCase::assertSame($reference, $context['references'][0] ?? null);
                $finding = ['title' => 'Receipts can show negative totals', 'description' => 'The checkout now returns a negative receipt total.',
                    'severity' => 'medium', 'path' => 'Checkout.php', 'line' => 2, 'evidence' => 'return -1;'];

                return array_replace($response, ['findings' => [$finding, array_replace($finding, [
                    'path' => 'legacy-contract.txt', 'line' => 1, 'evidence' => 'Minimum receipt total: 1',
                ])], 'notes' => [$note]]);
            }
        };

        $result = (new ReviewEngine($reviewer))->review(new GitRepository($this->repository), $base, pinnedBase: true);

        self::assertSame('completed', $result['stages']['ai']);
        self::assertSame(['Checkout.php'], array_column($result['findings'], 'path'));
    }

    #[TestWith(['explicit'])]
    #[TestWith(['inferred'])]
    #[TestWith(['corrected'])]
    public function test_lookup_resolves_a_pinned_alias_in_the_importers_config(string $lookup): void
    {
        mkdir($this->repository.'/web/lib/validation', 0777, true);
        mkdir($this->repository.'/config');
        file_put_contents($this->repository.'/tsconfig.json', '{"compilerOptions":{"paths":{"@medic/*":["wrong.ts"]}}}');
        file_put_contents($this->repository.'/wrong.ts', "export const postalCode = /wrong/;\n");
        file_put_contents($this->repository.'/web/tsconfig.json', '{"extends":"../config/client"}');
        file_put_contents($this->repository.'/config/client.json', <<<'JSONC'
            {
                // Shared client aliases.
                "compilerOptions": {
                    "baseUrl": "../web",
                    "paths": {"@medic/*": ["missing/*", "lib/*"],},
                },
            }
            JSONC);
        file_put_contents($this->repository.'/web/lib/validation/index.ts', "export const postalCode = /^[0-9]{5}$/;\n");
        $client = $this->repository.'/web/caller.ts';
        $import = "import { postalCode } from '@medic/validation';\n";
        file_put_contents($client, $import."export const validPostCode = (value: string) => postalCode.test(value.trim());\n");
        if ($lookup === 'corrected') {
            file_put_contents($this->repository.'/root-caller.ts', $import."export const pattern = postalCode.source;\n");
        }
        GitFixture::git($this->repository, 'add', '.');
        GitFixture::git($this->repository, 'commit', '-qm', 'Add the client and its validation alias');
        file_put_contents($client, $import."export const validPostCode = (value: string) => postalCode.test(value);\n");
        if ($lookup === 'corrected') {
            file_put_contents($this->repository.'/root-caller.ts', $import."export const pattern = postalCode;\n");
        }
        GitFixture::git($this->repository, 'commit', '-qam', 'Stop trimming postal codes');
        file_put_contents($this->repository.'/web/tsconfig.json', '{"extends":"../tsconfig.json"}');
        $reviewer = new class($lookup) implements AiReviewer
        {
            public function __construct(private readonly string $lookup) {}

            public function review(array $context): array
            {
                $response = ['summary' => 'Checked the postal code contract.', 'findings' => []];
                $request = ['path' => '@medic/validation'];
                if (isset($context['unavailable_context'])) {
                    TestCase::assertSame('corrected', $this->lookup);
                    TestCase::assertStringContainsString('different files', $context['unavailable_context']);
                    TestCase::assertTrue($context['can_request_context']);

                    return $response + ['context_request' => $request + ['from_path' => 'web/caller.ts']];
                }
                if (! isset($context['evidence_notes'])) {
                    return $response + ['context_request' => $this->lookup === 'explicit' ? $request + ['from_path' => 'web/caller.ts'] : $request];
                }
                TestCase::assertSame(['path' => 'web/lib/validation/index.ts', 'start_line' => 1,
                    'text' => 'export const postalCode = /^[0-9]{5}$/;'], $context['references'][0] ?? null);

                return $response;
            }
        };

        $progress = $lookup === 'corrected' ? [] : null;
        $result = (new ReviewEngine($reviewer))->review(new GitRepository($this->repository), 'HEAD^', progress: $progress);

        self::assertSame('completed', $result['stages']['ai']);
        self::assertSame($lookup === 'corrected' ? 2 : 1, $result['context']['context_followups']);
    }

    public function test_unavailable_or_repeated_requests_mark_context_incomplete_even_after_full_diff_coverage(): void
    {
        foreach (['../outside', 'missing.txt', 'example.env'] as $path) {
            $reviewer = new class($path) implements AiReviewer {
                public function __construct(private string $path) {}

                public function review(array $context): array
                {
                    TestCase::assertStringNotContainsString(GitFixture::FAKE_SECRET, json_encode($context));
                    return ['summary' => 'Need more context.', 'findings' => [], 'context_request' => ['path' => $this->path]];
                }
            };
            $result = (new ReviewEngine($reviewer))->review(new GitRepository($this->repository), 'main');
            self::assertSame('partial', $result['stages']['ai']);
            self::assertSame(2, $result['context']['changed_reviewed']);
            self::assertSame(1, $result['context']['context_pending']);
            self::assertSame($path === 'example.env' ? 3 : 2, $result['context']['ai_requests']);
            self::assertSame(0, $result['context']['concluded_batches']);
            self::assertStringContainsString('Context incomplete', $result['errors']['ai']);
        }
    }

    public function test_last_lookup_in_discovery_and_verification_requires_a_final_answer_within_the_existing_call_limit(): void
    {
        $reviewer = new class implements AiReviewer
        {
            public array $calls = ['discover' => 0, 'verify' => 0];

            public function review(array $context): array
            {
                $call = ++$this->calls[$context['review_pass']];
                if ($context['can_request_context']) {
                    return ['summary' => 'Checking a caller.', 'findings' => [], 'context_request' => [
                        'path' => $call === 1 ? 'Checkout.php' : 'receipt.php',
                    ]];
                }
                TestCase::assertSame('receipt.php', $context['references'][0]['path']);

                return ['summary' => 'Checked receipt.', 'findings' => $context['candidates'] ?? [[
                    'path' => 'Checkout.php', 'line' => 2, 'evidence' => 'return 0;', 'severity' => 'medium',
                    'title' => 'Receipts show zero', 'description' => 'The unchanged receipt prints this total.',
                ]]];
            }
        };
        $result = (new ReviewEngine($reviewer))->review(new GitRepository($this->repository), 'main');

        self::assertSame(['discover' => 3, 'verify' => 3], $reviewer->calls);
        self::assertSame('completed', $result['stages']['ai']);
        self::assertSame(1, $result['context']['concluded_batches']);
        self::assertSame(['Receipts show zero'], array_column($result['findings'], 'title'));
    }

    public function test_unavailable_context_does_not_discard_independent_supported_findings_or_count_unchecked_candidates_as_verified(): void
    {
        $reviewer = new class implements AiReviewer
        {
            public function review(array $context): array
            {
                if ($context['can_request_context']) {
                    return ['summary' => 'Need a contract.', 'findings' => [], 'context_request' => ['path' => 'missing-contract.php']];
                }
                $candidate = ['path' => 'Checkout.php', 'line' => 2, 'evidence' => 'return 0;', 'severity' => 'medium',
                    'title' => 'Receipts show zero', 'description' => 'The unchanged receipt prints this total.'];
                if ($context['review_pass'] === 'verify') {
                    return ['summary' => 'Could confirm only the receipt.', 'context_incomplete' => true, 'findings' => [$candidate]];
                }

                return ['summary' => 'Checked available source.', 'findings' => [$candidate, array_replace($candidate, [
                    'title' => 'A separate effect needs the contract', 'evidence' => 'total()',
                ])]];
            }
        };
        $result = (new ReviewEngine($reviewer))->review(new GitRepository($this->repository), 'main');

        self::assertSame(['Receipts show zero'], array_column($result['findings'], 'title'));
        self::assertSame('partial', $result['stages']['ai']);
        self::assertSame(1, $result['context']['concluded_batches']);
        self::assertSame(2, $result['context']['context_pending']);
        self::assertSame(1, $result['context']['verification_pending']);
        self::assertStringContainsString('missing-contract.php', $result['errors']['ai']);
    }

    public function test_report_identifies_an_excerpt_that_cannot_fit_in_the_input_budget(): void
    {
        file_put_contents($this->repository.'/contract.txt', str_repeat('x', 7000)."\n");
        GitFixture::git($this->repository, 'add', 'contract.txt');
        GitFixture::git($this->repository, 'commit', '-qm', 'Add a contract with one long line');
        $reviewer = new class implements AiReviewer
        {
            public function review(array $context): array
            {
                $review = ['summary' => 'Checked receipts.', 'findings' => []];

                return $context['can_request_context']
                    ? $review + ['context_request' => ['path' => 'contract.txt', 'start_line' => 1, 'end_line' => 1]]
                    : $review;
            }
        };

        $result = (new ReviewEngine($reviewer))->review(new GitRepository($this->repository), 'main', contextBudget: 6000);

        self::assertSame('partial', $result['stages']['ai']);
        self::assertStringContainsString('contract.txt:1', $result['errors']['ai']);
        self::assertStringContainsString('per-request input budget', $result['errors']['ai']);
    }

    public function test_report_includes_the_model_reason_when_no_lookup_was_blocked(): void
    {
        $reviewer = new class implements AiReviewer
        {
            public function review(array $context): array
            {
                return ['summary' => 'Checked receipts.', 'findings' => [], 'context_incomplete' => true,
                    'missing_evidence' => 'The settlement contract is needed to determine whether zero totals are allowed.'];
            }
        };

        $result = (new ReviewEngine($reviewer))->review(new GitRepository($this->repository), 'main');

        self::assertSame('partial', $result['stages']['ai']);
        self::assertSame(1, $result['context']['concluded_batches']);
        self::assertStringContainsString('settlement contract is needed to determine whether zero totals are allowed', $result['errors']['ai']);
        self::assertStringNotContainsString('input budget', $result['errors']['ai']);
    }

    public function test_deep_pages_an_oversized_requested_range_without_losing_another_request_at_the_call_limit(): void
    {
        $lines = array_map(fn ($n) => "Line $n: receipt prices must use the current settlement currency for all purchases.", range(1, 400));
        file_put_contents($this->repository.'/contract.txt', implode("\n", $lines)."\n");
        GitFixture::git($this->repository, 'add', 'contract.txt');
        GitFixture::git($this->repository, 'commit', '-qm', 'Add receipt contract');
        file_put_contents($this->repository.'/receipt.php', "<?php\nreturn 0;\n");
        GitFixture::git($this->repository, 'commit', '-qam', 'Change receipt');
        foreach ([false, true] as $askAgain) {
            $reviewer = new class($askAgain) implements AiReviewer
            {
                public array $pages = [];
                public function __construct(private bool $askAgain) {}

                public function review(array $context): array
                {
                    TestCase::assertLessThanOrEqual(24000, ContextBuilder::bytes($context) + ReviewEngine::PROMPT_OVERHEAD);
                    $response = ['summary' => 'Checked contract.', 'findings' => []];
                    if (! isset($context['evidence_notes'])) {
                        return $response + ['context_request' => ['path' => 'contract.txt', 'start_line' => 1, 'end_line' => 400]];
                    }
                    $this->pages[] = $context['references'][0]['text'];

                    return $this->askAgain && count($this->pages) === 1 ? $response + ['context_request' => ['path' => 'Checkout.php']] : $response;
                }
            };
            $result = (new ReviewEngine($reviewer))->review(new GitRepository($this->repository), 'HEAD^', contextBudget: 24000);
            self::assertSame(implode("\n", $lines), implode("\n", $reviewer->pages));
            self::assertSame(2, $result['context']['context_followups']);
            self::assertSame($askAgain ? 'partial' : 'completed', $result['stages']['ai']);
            self::assertSame((int) $askAgain, $result['context']['context_pending']);
            if ($askAgain) {
                self::assertStringContainsString('follow-up limit', $result['errors']['ai']);
                self::assertStringContainsString('Checkout.php', $result['errors']['ai']);
            }
        }
    }

    public function test_verifier_keeps_a_shared_requested_source_line_once_within_its_input_budget(): void
    {
        $tokens = array_map(fn ($n) => "rule$n;", range(1, 18));
        file_put_contents($this->repository.'/contract.txt', str_repeat('x', 855).' '.implode(' ', $tokens)."\n");
        GitFixture::git($this->repository, 'add', 'contract.txt');
        GitFixture::git($this->repository, 'commit', '-qm', 'Add existing receipt contract');
        file_put_contents($this->repository.'/receipt.php', "<?php\nreturn 0;\n");
        GitFixture::git($this->repository, 'commit', '-qam', 'Change receipt');
        $reviewer = new class($tokens) implements AiReviewer
        {
            public function __construct(private array $tokens) {}

            public function review(array $context): array
            {
                TestCase::assertLessThanOrEqual(12000, ContextBuilder::bytes($context) + ReviewEngine::PROMPT_OVERHEAD);
                $response = ['summary' => 'Checked rules.', 'findings' => []];
                if ($context['review_pass'] === 'verify') {
                    return array_replace($response, ['findings' => $context['candidates']]);
                }
                if (! isset($context['evidence_notes'])) {
                    return $response + ['context_request' => ['path' => 'contract.txt']];
                }

                return array_replace($response, ['findings' => array_map(fn ($token) => ['path' => 'contract.txt', 'line' => 1,
                    'evidence' => $token, 'title' => $token, 'description' => 'Required by the receipt.', 'severity' => 'low'], $this->tokens)]);
            }
        };
        $result = (new ReviewEngine($reviewer))->review(new GitRepository($this->repository), 'HEAD^');
        self::assertSame(0, $result['context']['verification_pending']);
        self::assertCount(18, $result['findings']);
    }

    public function test_removed_api_retrieves_unchanged_consumers_and_their_schema(): void
    {
        mkdir($this->repository.'/app/Actions/Payment', 0777, true);
        mkdir($this->repository.'/database/migrations', 0777, true);
        file_put_contents($this->repository.'/app/Actions/Payment/CreatePaymentAction.php', "<?php\nfinal class CreatePaymentAction {}\n");
        file_put_contents($this->repository.'/database/migrations/2025_01_create_payments_table.php',
            "<?php\nSchema::create('payments', fn (\$table) => \$table->decimal('amount', 10, 2));\n");
        $caller = "<?php\n// Existing input is already validated.\n"
            .str_repeat("// Unrelated presentation code.\n", 32)."\nreturn new CreatePaymentAction();\n";
        file_put_contents($this->repository.'/app/PaymentRunner.php', $caller);
        for ($number = 0; $number < 6; $number++) {
            file_put_contents($this->repository.'/app/PaymentRunner'.$number.'.php',
                "<?php\n// CreatePaymentAction is described in documentation.\n".str_repeat("// Unrelated presentation code.\n", 32));
        }
        GitFixture::git($this->repository, 'add', '.');
        GitFixture::git($this->repository, 'commit', '-qm', 'Add existing payment code and schema');
        GitFixture::git($this->repository, 'rm', 'app/Actions/Payment/CreatePaymentAction.php');
        GitFixture::git($this->repository, 'commit', '-qm', 'Remove the payment action');
        $reviewer = new class implements AiReviewer
        {
            public array $requests = [];

            public function review(array $context): array
            {
                $this->requests[] = $context;
                $findings = [[
                    'path' => 'app/PaymentRunner.php', 'line' => 36, 'evidence' => 'new CreatePaymentAction()',
                    'severity' => 'high', 'title' => 'Removed action is still called', 'description' => 'The payment runner still constructs the deleted class.',
                ], [
                    'path' => 'app/PaymentRunner.php', 'line' => 2, 'evidence' => 'Existing input is already validated',
                    'severity' => 'low', 'title' => 'Off-screen citation', 'description' => 'This line was not shown in the reviewed reference.',
                ]];

                return ['summary' => 'Checked callers.', 'findings' => $findings];
            }
        };

        $result = (new ReviewEngine($reviewer))->review(new GitRepository($this->repository), 'HEAD^', contextBudget: 6000);

        self::assertContains('database/migrations/2025_01_create_payments_table.php', array_column($reviewer->requests[0]['references'], 'path'));
        self::assertSame('completed', $result['stages']['ai']);
        self::assertSame(36, $result['findings'][0]['line']);
        self::assertSame(['Removed action is still called'], array_column($result['findings'], 'title'));
    }

    public function test_relative_imports_retrieve_a_caller_without_matching_keywords(): void
    {
        mkdir($this->repository.'/src');
        file_put_contents($this->repository.'/src/a.ts', 'export const x = 1;'."\n");
        file_put_contents($this->repository.'/q.ts', "import './src/a';\n");
        GitFixture::git($this->repository, 'add', 'src/a.ts', 'q.ts');
        GitFixture::git($this->repository, 'commit', '-qm', 'Add a caller and its module');
        file_put_contents($this->repository.'/src/a.ts', 'export const x = 2;'."\n");
        GitFixture::git($this->repository, 'commit', '-qam', 'Change the module');
        $reviewer = new class implements AiReviewer
        {
            public function review(array $context): array
            {
                return ['summary' => 'Reviewed the module change.', 'findings' => []];
            }
        };

        $result = (new ReviewEngine($reviewer))->review(new GitRepository($this->repository), 'HEAD^');

        self::assertContains('q.ts', $result['context']['references']);
    }

    public function test_second_hop_callers_of_a_changed_symbol_are_retrieved(): void
    {
        mkdir($this->repository.'/alpha');
        mkdir($this->repository.'/beta');
        mkdir($this->repository.'/gamma');
        file_put_contents($this->repository.'/alpha/thing.ts', "export function buildWidget(): number {\n    return 20;\n}\n");
        file_put_contents($this->repository.'/beta/relay.ts',
            "import { buildWidget } from '../alpha/thing';\n\nexport function assemblePanel(): number {\n    return buildWidget();\n}\n");
        file_put_contents($this->repository.'/gamma/view.ts',
            "import { assemblePanel } from '../beta/relay';\n\nexport const renderedView = assemblePanel();\n");
        GitFixture::git($this->repository, 'add', '.');
        GitFixture::git($this->repository, 'commit', '-qm', 'Add the widget chain');
        file_put_contents($this->repository.'/alpha/thing.ts', "export function buildWidget(): number {\n    return 0;\n}\n");
        GitFixture::git($this->repository, 'commit', '-qam', 'Return zero from the widget');
        $reviewer = new class implements AiReviewer
        {
            public array $references = [];

            public function review(array $context): array
            {
                foreach ($context['references'] as $reference) {
                    $this->references[$reference['path']] = true;
                }

                return ['summary' => 'Checked the widget chain.', 'findings' => []];
            }
        };

        (new ReviewEngine($reviewer))->review(new GitRepository($this->repository), 'HEAD^', contextBudget: 12000);

        self::assertArrayHasKey('beta/relay.ts', $reviewer->references);
        self::assertArrayHasKey('gamma/view.ts', $reviewer->references);
    }

    public function test_second_hop_callers_of_a_typed_method_are_retrieved(): void
    {
        mkdir($this->repository.'/alpha');
        mkdir($this->repository.'/beta');
        mkdir($this->repository.'/gamma');
        file_put_contents($this->repository.'/alpha/Totals.java',
            "final class Totals {\n    public static int computeSubtotal(int quantity) {\n        return quantity * 20;\n    }\n}\n");
        file_put_contents($this->repository.'/beta/AUse.java',
            "final class AUse {\n    int total() { return Totals.computeSubtotal(2); }\n}\n");
        file_put_contents($this->repository.'/gamma/BUse.java',
            "final class BUse {\n    int receipt() { return new AUse().total(); }\n}\n");
        GitFixture::git($this->repository, 'add', '.');
        GitFixture::git($this->repository, 'commit', '-qm', 'Add order totals');
        file_put_contents($this->repository.'/alpha/Totals.java',
            "final class Totals {\n    public static int computeSubtotal(int quantity) {\n        return quantity * 0;\n    }\n}\n");
        GitFixture::git($this->repository, 'commit', '-qam', 'Return zero from the subtotal');
        $reviewer = new class implements AiReviewer
        {
            public array $references = [];

            public function review(array $context): array
            {
                foreach ($context['references'] as $reference) {
                    $this->references[$reference['path']] = true;
                }

                return ['summary' => 'Checked order totals.', 'findings' => []];
            }
        };

        (new ReviewEngine($reviewer))->review(new GitRepository($this->repository), 'HEAD^', contextBudget: 12000);

        self::assertArrayHasKey('beta/AUse.java', $reviewer->references);
        self::assertArrayHasKey('gamma/BUse.java', $reviewer->references);
    }

    public function test_symbol_lookup_prefers_a_declaration_over_an_earlier_call_site(): void
    {
        mkdir($this->repository.'/src');
        file_put_contents($this->repository.'/src/AUse.java',
            "final class AUse {\n    int total() { return Totals.computeSubtotal(2); }\n}\n");
        file_put_contents($this->repository.'/src/Totals.java',
            "final class Totals {\n    public static int computeSubtotal(int quantity) {\n        return quantity * 20;\n    }\n}\n");
        GitFixture::git($this->repository, 'add', '.');
        GitFixture::git($this->repository, 'commit', '-qm', 'Add order totals');
        file_put_contents($this->repository.'/src/AUse.java',
            "final class AUse {\n    int total() { return Totals.computeSubtotal(3); }\n}\n");
        GitFixture::git($this->repository, 'commit', '-qam', 'Charge for three items');
        $reviewer = new class implements AiReviewer
        {
            public ?array $lookup = null;
            public bool $asked = false;

            public function review(array $context): array
            {
                if ($context['review_pass'] !== 'discover') {
                    return ['summary' => 'Checked order totals.', 'findings' => []];
                }
                if ($this->asked) {
                    $this->lookup = $context['references'][0] ?? null;
                    $this->asked = false;

                    return ['summary' => 'Checked order totals.', 'findings' => []];
                }
                $this->asked = true;

                return ['summary' => 'Checking the subtotal rule.', 'findings' => [],
                    'context_request' => ['symbol' => 'computeSubtotal']];
            }
        };

        (new ReviewEngine($reviewer))->review(new GitRepository($this->repository), 'HEAD^', contextBudget: 12000);

        self::assertSame('src/Totals.java', $reviewer->lookup['path'] ?? null);
        self::assertStringContainsString('public static int computeSubtotal', $reviewer->lookup['text'] ?? '');
    }
}
