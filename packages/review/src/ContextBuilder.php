<?php

namespace CodeAdvisor\Review;

final class ContextBuilder
{
    public const MAX_FILE_BYTES = 131072;

    public function batches(array $patches, int $budget): array
    {
        $batches = [];
        $totals = [];
        $limit = (int) ($budget * .58);
        $rounds = [];
        foreach ($patches as $path => $patch) {
            $totals[$path] = 0;
            if ($patch === '' || str_contains($patch, 'PRIVATE KEY-----')) {
                $totals[$path] = 1;
                continue;
            }
            $redacted = SecretScanner::redact(mb_scrub($patch, 'UTF-8'));
            $overhead = self::bytes(['path' => (string) $path, 'diff' => '']) + 1;
            foreach (GitPatch::sections($redacted, $limit - $overhead) as $position => $section) {
                $totals[$path]++;
                if ($section !== null) {
                    $rounds[$position][] = ['path' => (string) $path, 'diff' => $section];
                }
            }
        }

        // Cover each file's first section before spending the request budget on large individual files.
        $batch = [];
        $size = 0;
        ksort($rounds);
        foreach ($rounds as $entries) {
            foreach ($entries as $entry) {
                $entryBytes = self::bytes($entry) + 1;
                if ($batch !== [] && ($size + $entryBytes > $limit || count($batch) === 100)) {
                    $batches[] = $batch;
                    $batch = [];
                    $size = 0;
                }
                $batch[] = $entry;
                $size += $entryBytes;
            }
        }
        if ($batch !== []) {
            $batches[] = $batch;
        }

        return [$batches, $totals];
    }

    public function build(
        GitRepository $git,
        string $head,
        ReviewIndex $index,
        array $changed,
        array $history,
        int $budget,
        string $rules = '',
        array $candidates = [],
    ): array {
        $context = ['review_pass' => $candidates ? 'verify' : 'discover', 'can_request_context' => true, 'changed' => $changed,
            'references' => [], 'history' => [], 'file_count' => $index->head['count'],
            'review_rules' => ReviewText::clean($rules, min(2000, (int) ($budget * .08)))];
        if ($candidates) {
            $context['candidates'] = $candidates;
            $context['verify_by_number'] = true;
        }
        $query = ReviewIndex::query($changed, $candidates);
        $referenceBytes = min((int) ($budget * .33), $budget - self::bytes($context));
        $context['references'] = $this->references($git, $head, $index, $changed, $query, $candidates, $referenceBytes);
        $relatedPaths = array_fill_keys([...array_column($changed, 'path'), ...array_column($context['references'], 'path')], true);
        $context['history'] = self::history($history, $query, $relatedPaths, $budget - self::bytes($context));

        return $context;
    }

    private function references(GitRepository $git, string $head, ReviewIndex $index, array $changed, array $query, array $candidates, int $budget): array
    {
        $changedPaths = array_column($changed, 'path');
        $locations = [];
        foreach ($changed as $entry) {
            foreach (GitPatch::headLines($entry['diff']) as $line => $_) {
                $locations[$entry['path']][$line] = true;
            }
        }
        // A verifier must see the original cited line, even when it is outside the current diff.
        $anchors = [];
        foreach ($candidates as $candidate) {
            if (! isset($locations[$candidate['path']][$candidate['line']])) {
                $anchors[$candidate['path']][$candidate['line']] = true;
            }
        }
        $ranked = $index->candidates($git, $head, $query, $changedPaths);
        $inside = [];
        foreach ($locations as $path => $visible) {
            if (($index->head['files'][$path]['bytes'] ?? PHP_INT_MAX) <= self::MAX_FILE_BYTES) {
                $inside[] = $path;
                if (count($inside) === 2) {
                    break;
                }
            }
        }
        $paths = array_values(array_unique([...array_keys($anchors), ...array_slice($ranked, 0, 1), ...$inside, ...$ranked]));
        $paths = array_map(strval(...), array_slice($paths, 0, 16));
        $blobs = array_column(array_intersect_key($index->head['files'], array_fill_keys($paths, true)), 'blob');
        if ($blobs === []) {
            return [];
        }
        $texts = iterator_to_array($git->blobs(array_values(array_unique($blobs))));
        $references = [];
        $excerptLimit = min(1600, max(430, (int) ($budget * .29)));
        foreach ($paths as $path) {
            if ($budget < 160) {
                break;
            }
            $text = $texts[$index->head['files'][$path]['blob'] ?? ''] ?? '';
            if ($text === '' || str_contains($text, 'PRIVATE KEY-----') || str_contains($text, "\0")) {
                continue;
            }
            $lines = explode("\n", SecretScanner::redact(mb_scrub($text, 'UTF-8')));
            $focus = match (true) {
                isset($anchors[$path]) => array_keys($anchors[$path]),
                isset($locations[$path]) => [$this->bestLine($lines, ['anchors' => $query['anchors'], 'words' => [], 'domains' => []], $locations[$path])],
                default => [$this->bestLine($lines, $query, assignments: ReviewIndex::isPipeline($path) ? $query['pipeline_versions'] : []) ?? 1],
            };
            foreach ($focus as $line) {
                if ($line === null) {
                    continue;
                }
                if (count($references) >= 40) {
                    break 2;
                }
                $first = max(0, $line - 6);
                $entry = ['path' => $path, 'start_line' => $first + 1, 'text' => ''];
                $left = min($excerptLimit, $budget - self::bytes($entry) - 1);
                if ($left < 80) {
                    continue;
                }
                [$entry['start_line'], $entry['text']] = $this->excerpt($lines, $first, $line, $left);
                if ($entry['text'] !== '') {
                    $references[] = $entry;
                    $budget -= self::bytes($entry) + 1;
                }
            }
        }

        return $references;
    }

    private function excerpt(array $lines, int $first, int $focus, int $limit): array
    {
        $text = '';
        $size = 0;
        foreach (array_slice($lines, $first, 25) as $offset => $line) {
            $addition = ($offset === 0 ? '' : "\n").$line;
            $size += strlen(ReviewPrompt::encode([$addition])) - 4;
            if ($size > $limit) {
                // Do not cut a line and accidentally hide the matching code behind earlier context.
                return $first < $focus - 1 && $first + $offset < $focus
                    ? $this->excerpt($lines, $focus - 1, $focus, $limit) : [$first + 1, $text];
            }
            $text .= $addition;
        }

        return [$first + 1, $text];
    }

    public static function history(array $history, array $query, array $paths, int $budget): array
    {
        $ranked = [];
        foreach ($history as $finding) {
            $entry = [];
            foreach (['path' => 300, 'title' => 120, 'status' => 40, 'severity' => 16, 'description' => 225, 'decision' => 180, 'reference' => 100] as $key => $bytes) {
                if (($value = ReviewText::clean($finding[$key] ?? null, $bytes)) !== '') {
                    $entry[$key] = $value;
                }
            }
            if ($finding['acknowledged'] ?? false) {
                $entry['acknowledged'] = true;
            }
            $score = (isset($paths[$finding['path'] ?? '']) ? 12 : 0) + ($finding['priority'] ?? 0)
                + ReviewIndex::historyScore($query, implode(' ', $entry));
            if ($score > 0) {
                $ranked[] = [$score, $entry];
            }
        }
        usort($ranked, fn ($a, $b) => $b[0] <=> $a[0]);
        $selected = [];
        foreach ($ranked as [, $entry]) {
            $size = self::bytes($entry) + 1;
            if ($size <= $budget) {
                $selected[] = $entry;
                $budget -= $size;
            }
        }

        return $selected;
    }

    public static function usablePath(string $path): bool
    {
        return $path !== '' && $path[0] !== '/' && ! in_array('..', explode('/', $path), true)
            && strlen($path) <= 500 && mb_check_encoding($path, 'UTF-8') && ! preg_match('/[\x00-\x1f\x7f]/', $path)
            && SecretScanner::redact($path) === $path;
    }

    private function bestLine(array $lines, array $query, array $visible = [], array $assignments = []): ?int
    {
        $domainTerms = [];
        foreach (array_slice(array_keys($query['domains']), 0, 128) as $domain) {
            $domainTerms[$domain] = true;
            $domainTerms[str_ends_with($domain, 'y') ? substr($domain, 0, -1).'ies' : $domain.'s'] = true;
        }
        $terms = array_keys($query['anchors'] + $domainTerms + array_slice($query['words'], 0, 16, true));
        if ($terms === []) {
            return null;
        }
        $pattern = '/\b(?:'.implode('|', array_map(fn ($term) => preg_quote($term, '/'), $terms)).')\b/i';
        $assignment = $assignments === [] ? null : '/^\h*(?:-\h+)?(?:export\h+)?(?:'.implode('|', array_keys($assignments)).')\h*[=:]/i';
        $best = null;
        $bestScore = 0;
        foreach ($lines as $offset => $line) {
            if ($assignment !== null && preg_match($assignment, $line)) {
                return $offset + 1;
            }
            if (! isset($visible[$offset + 1]) && preg_match_all($pattern, $line, $matches)) {
                $score = 0;
                foreach (array_unique(array_map(strtolower(...), $matches[0])) as $term) {
                    $score += isset($query['anchors'][$term]) ? 8 : (isset($domainTerms[$term]) ? 3 : 1);
                }
                if ($score > $bestScore) {
                    $bestScore = $score;
                    $best = $offset + 1;
                }
            }
        }

        return $best;
    }

    public static function sourceLines(array $context, string $snapshot = 'head'): array
    {
        $source = [];
        if ($snapshot === 'head') {
            foreach ($context['changed'] as $entry) {
                foreach (GitPatch::headLines($entry['diff']) as $line => $text) {
                    $source[$entry['path']][$line] = $text;
                }
            }
        }
        foreach ($context['references'] as $entry) {
            if (($entry['snapshot'] ?? 'head') !== $snapshot) {
                continue;
            }
            foreach (explode("\n", $entry['text']) as $offset => $text) {
                $source[$entry['path']][$entry['start_line'] + $offset] ??= $text;
            }
        }

        return $source;
    }

    public static function bytes(array $value): int
    {
        return strlen(json_encode($value, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
