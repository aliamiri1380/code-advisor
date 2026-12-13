<?php

namespace CodeAdvisor\Review;

use Closure;
use RuntimeException;

final class ReviewEngine
{
    public const VERSION = '11';

    public const PROMPT_OVERHEAD = 600;

    public const AI_TIME_LIMIT = 175;

    public const MAX_AI_ERROR_BYTES = 8000;

    private const MAX_AI_FILES = 250;
    public const MAX_AI_FILE_BYTES = 2 * 1024 * 1024;
    private const MAX_DIFF_BYTES = 8 * 1024 * 1024;
    private const MAX_FULL_DIFF_BYTES = 32 * 1024 * 1024;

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
        $paths = $git->changedPaths($base, $head);
        $result = [
            'base' => $base, 'head' => $head,
            'stages' => ['ai' => 'skipped', 'security' => 'skipped'],
            'summary' => '', 'findings' => [], 'errors' => [],
            'context' => ['files' => $index->head['count'], 'changed' => count($paths), 'references' => [], 'omitted' => count($paths)],
            'versions' => ['engine' => self::VERSION, 'index' => ReviewIndex::VERSION],
        ];

        if ($security) {
            $result = (new SecurityScan())->run($git, $index, $paths, $scanners, $result, $deadline, $progress);
            if ($progress['pending'] ?? false) {
                return $result;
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

        $patches = $this->aiPatches($git, $base, $head, $paths, $index, $progress !== null);
        if (! $security) {
            $result['context']['omitted'] = count($paths) - count($patches);
        }
        try {
            return (new AiReview($this->reviewer, $deadline, $mayReview))->run(
                $git, $head, $index, $patches, $result, $contextBudget, $history, $rules, $progress,
            );
        } catch (RuntimeException $exception) {
            $result['stages']['ai'] = 'failed';
            $result['errors']['ai'] = ReviewText::clean($exception->getMessage(), 300);
        }

        return $result;
    }

    private function aiPatches(GitRepository $git, string $base, string $head, array $paths, ReviewIndex $index, bool $full): array
    {
        $patches = [];
        $remaining = $full ? self::MAX_FULL_DIFF_BYTES : self::MAX_DIFF_BYTES;
        foreach ($full ? $paths : array_slice($paths, 0, self::MAX_AI_FILES) as $path) {
            if ($remaining === 0) {
                break;
            }
            $headFile = $index->head['files'][$path] ?? null;
            $baseFile = $index->base['files'][$path] ?? null;
            if ((! $headFile && ! $baseFile) || max($headFile['bytes'] ?? 0, $baseFile['bytes'] ?? 0) > self::MAX_AI_FILE_BYTES) {
                continue;
            }
            $patch = $git->patch($base, $head, $path);
            if (str_contains($patch, "\nBinary files ") || str_contains($patch, "\0")) {
                continue;
            }
            if (strlen($patch) <= $remaining) {
                $patches[$path] = $patch;
                $remaining -= strlen($patch);
            }
        }

        return $patches;
    }
}
