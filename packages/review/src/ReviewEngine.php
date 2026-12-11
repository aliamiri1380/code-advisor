<?php

namespace CodeAdvisor\Review;

use Closure;
use RuntimeException;

final class ReviewEngine
{
    public const VERSION = '9';

    public const PROMPT_OVERHEAD = 600;

    public const AI_TIME_LIMIT = 175;

    public const MAX_AI_ERROR_BYTES = 8000;

    private const MAX_SCAN_FILES = 100;
    private const MAX_AI_FILES = 250;
    public const MAX_AI_FILE_BYTES = 2 * 1024 * 1024;
    private const MAX_DIFF_BYTES = 8 * 1024 * 1024;

    public function __construct(private readonly ?AiReviewer $reviewer = null, private readonly ?IndexStore $store = null) {}

    /** Pass an empty progress array for a full review, then reuse it while pending is true. */
    public function review(
        GitRepository $git,
        string $target,
        string $head = 'HEAD',
        bool $ai = true,
        bool $security = false,
        int $contextBudget = 12000,
        array $history = [],
        bool $pinnedBase = false,
        string $rules = '',
        array $scanners = ['credentials', 'transport'],
        ?int $deadline = null,
        ?Closure $mayReview = null,
        ?array &$progress = null,
    ): array {
        $started = hrtime(true);
        $deadline ??= $started + self::AI_TIME_LIMIT * 1_000_000_000;
        $head = $git->commit($head);
        $base = $pinnedBase ? $git->commit($target) : $git->mergeBase($target, $head);
        $contextBudget = max(2000, min($contextBudget, 48000));
        if ($progress !== null) {
            $progress['pending'] = false;
            $identity = hash('sha256', ReviewPrompt::encode([self::VERSION, ReviewIndex::VERSION, $base, $head,
                $ai, $security, $contextBudget, $history, $rules, $scanners]));
            if (isset($progress['identity']) && $progress['identity'] !== $identity) {
                throw new RuntimeException('Pinned review inputs changed before the review could resume.');
            }
            $progress['identity'] = $identity;
        }
        $index = new ReviewIndex($git, $base, $head, $this->store);
        $tree = array_map(fn ($file) => $file['bytes'], $index->head['files']);
        $baseTree = $index->base['files'];
        $paths = $git->changedPaths($base, $head);
        $result = [
            'base' => $base, 'head' => $head,
            'stages' => ['ai' => 'skipped', 'security' => 'skipped'],
            'summary' => '', 'findings' => [], 'errors' => [],
            'context' => ['files' => $index->head['count'], 'changed' => count($paths), 'references' => [], 'omitted' => 0],
            'versions' => ['engine' => self::VERSION, 'index' => ReviewIndex::VERSION],
        ];

        $patches = $this->patches($git, $base, $head, $paths, $tree, $baseTree, $ai && $this->reviewer !== null, $security, $progress !== null);
        $scannerPatches = $patches['security'];
        $result['context']['omitted'] = count($paths) - count($security ? $scannerPatches : $patches['ai']);
        if ($security) {
            $available = ['credentials' => new SecretScanner(), 'transport' => new TransportScanner()];
            $selected = array_intersect_key($available, array_fill_keys($scanners, true));
            $result['context']['scanners'] = array_keys($selected);
            foreach ($selected as $scanner) {
                foreach ($scannerPatches as $path => $patch) {
                    array_push($result['findings'], ...$scanner->scan((string) $path, $patch));
                }
            }
            $result['stages']['security'] = $result['context']['omitted'] || count($result['findings']) > 200 ? 'partial' : 'completed';
            $result['findings'] = array_slice($result['findings'], 0, 200);
            if (! $selected) {
                $result['stages']['security'] = 'unavailable';
                $result['errors']['security'] = 'No security scanners are enabled for this review.';
            }
        }

        if ($paths === []) {
            $result['summary'] = 'No committed changes relative to the target.';
            $result['stages']['ai'] = $ai ? 'completed' : 'skipped';

            return $result;
        }
        if (! $ai) {
            $result['summary'] = $security ? 'Security scan of changed text and supported dependency files.' : 'No review stage requested.';

            return $result;
        }
        if ($this->reviewer === null) {
            $result['stages']['ai'] = 'unavailable';
            $result['errors']['ai'] = 'Configure CODEADVISOR_AI_KEY to run an AI review.';

            return $result;
        }

        try {
            return (new AiReview($this->reviewer, $deadline, $mayReview))->run(
                $git, $head, $index, $patches['ai'], $result, $contextBudget, $history, $rules, $progress,
            );
        } catch (RuntimeException $exception) {
            $result['stages']['ai'] = 'failed';
            $result['errors']['ai'] = ReviewText::clean($exception->getMessage(), 300);
        }

        return $result;
    }

    private function patches(GitRepository $git, string $base, string $head, array $paths, array $tree, array $baseTree, bool $ai, bool $security, bool $full): array
    {
        $patches = ['ai' => [], 'security' => []];
        $remaining = self::MAX_DIFF_BYTES;
        if (! $ai || ! $full) {
            $paths = array_slice($paths, 0, $ai ? self::MAX_AI_FILES : self::MAX_SCAN_FILES);
        }
        foreach ($paths as $offset => $path) {
            if ($remaining === 0 && $offset >= self::MAX_SCAN_FILES) {
                break;
            }
            if (! isset($tree[$path]) && ! isset($baseTree[$path])) {
                continue;
            }
            $bytes = max($tree[$path] ?? 0, $baseTree[$path]['bytes'] ?? 0);
            $scan = $security && $offset < self::MAX_SCAN_FILES && $bytes <= ContextBuilder::MAX_FILE_BYTES;
            $review = $ai && $bytes <= self::MAX_AI_FILE_BYTES && $remaining > 0;
            if (! $scan && ! $review) {
                continue;
            }
            $patch = $git->patch($base, $head, $path);
            if (str_contains($patch, "\nBinary files ") || str_contains($patch, "\0")) {
                continue;
            }
            if ($scan) {
                $patches['security'][$path] = $patch;
            }
            if ($review && strlen($patch) <= $remaining) {
                $patches['ai'][$path] = $patch;
                $remaining -= strlen($patch);
            }
        }

        return $patches;
    }
}
