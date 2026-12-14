<?php

namespace CodeAdvisor\Review;

use RuntimeException;

final class SecurityScan
{
    private const FILES_PER_SLICE = 100;

    private const MAX_FINDINGS = 250;

    private const SEVERITY_ORDER = ['critical' => 0, 'high' => 1, 'medium' => 2, 'low' => 3];

    public function run(GitRepository $git, ReviewIndex $index, array $paths, array $scanners, array $result, int $deadline, ?array &$progress): array
    {
        $available = ['credentials' => new SecretScanner(), 'transport' => new TransportScanner()];
        $selected = array_intersect_key($available, array_fill_keys($scanners, true));
        $external = array_values(array_intersect(ExternalScan::TOOLS, $scanners));
        $result['context']['scanners'] = [...array_keys($selected), ...$external];
        if (! $selected && $external === []) {
            $result['stages']['security'] = 'unavailable';
            $result['errors']['security'] = 'No security scanners are enabled for this review.';

            return $result;
        }

        $scan = $progress['security'] ?? ['next' => 0, 'scanned' => 0, 'findings' => array_fill_keys(array_keys($selected), [])];
        $scan['findings'] += array_fill_keys(array_keys($selected), []);
        $start = $scan['next'];
        foreach (array_slice($paths, $start, self::FILES_PER_SLICE) as $path) {
            if (hrtime(true) >= $deadline) {
                break;
            }
            $scan['next']++;
            if (! isset($index->head['files'][$path]) && ! isset($index->base['files'][$path])) {
                continue;
            }
            try {
                $rows = $git->patchRows($result['base'], $result['head'], $path);
                if ($selected !== []) {
                    $scan['findings'] = $this->scanLines($path, GitPatch::additions($rows), $selected, $scan['findings']);
                } else {
                    foreach ($rows as $_) {
                        // Consume the patch so unreadable or binary rows fail before a scanner runs.
                    }
                }
                $scan['scanned']++;
            } catch (RuntimeException) {
                // Binary or unreadable patches cannot contribute even partially read findings.
            }
        }
        $finished = $scan['next'] >= count($paths);
        if ($progress !== null) {
            $progress['security'] = $scan;
            $progress['pending'] = $scan['next'] > $start && ! $finished;
        }

        $findings = array_merge(...array_values($scan['findings']));
        if ($finished) {
            if ($external !== [] && ! isset($scan['external'])) {
                $scan['external'] = (new ExternalScan())->run($git, $result['base'], $result['head'], $paths, $external, $deadline, $index->head['files']);
                if ($progress !== null) {
                    $progress['security'] = $scan;
                }
            }
            $findings = array_merge($findings, $scan['external']['findings'] ?? []);
            $result['context']['scanner_status'] = $scan['external']['status'] ?? [];
        }
        $findings = $this->dedupe($findings);
        usort($findings, fn ($left, $right) => self::SEVERITY_ORDER[$left['severity']] <=> self::SEVERITY_ORDER[$right['severity']]);
        $result['context']['omitted'] = count($paths) - $scan['scanned'];
        $toolProblem = false;
        $problems = [];
        foreach ($result['context']['scanner_status'] ?? [] as $name => $status) {
            // Optional external tools are not a review failure when their binary is absent. The
            // per-tool status still reports that the scanner did not run.
            if (! in_array($status['status'], ['completed', 'skipped', 'unavailable'], true)) {
                $toolProblem = true;
            }
            if (($status['error'] ?? null) !== null && $status['status'] !== 'unavailable') {
                $problems[] = str_contains($status['error'], $name) ? $status['error'] : $name.': '.$status['error'];
            }
        }
        $overLimit = count($findings) > self::MAX_FINDINGS;
        $unavailable = $findings === [] && $selected === [] && ! in_array('completed', array_column($result['context']['scanner_status'] ?? [], 'status'), true)
            && ! in_array('partial', array_column($result['context']['scanner_status'] ?? [], 'status'), true);
        $result['stages']['security'] = $unavailable ? 'unavailable'
            : ($result['context']['omitted'] || $overLimit || $toolProblem ? 'partial' : 'completed');
        $result['findings'] = array_slice($findings, 0, self::MAX_FINDINGS);
        if ($problems !== []) {
            $result['errors']['security'] = ReviewText::clean(implode(' ', array_slice($problems, 0, 4)), 350);
        }

        return $result;
    }

    private function dedupe(array $findings): array
    {
        $unique = [];
        foreach ($findings as $finding) {
            $evidence = Evidence::normalize($finding['evidence']);
            $key = $finding['path']."\0".$finding['line']."\0"
                .($evidence !== '' ? 'evidence:'.$evidence : 'rule:'.$finding['rule']);
            if (! isset($unique[$key])) {
                $unique[$key] = $finding;
            }
        }

        return array_values($unique);
    }

    private function scanLines(string $path, iterable $additions, array $scanners, array $findings): array
    {
        foreach ($additions as $line => $text) {
            foreach ($scanners as $name => $scanner) {
                if (count($findings[$name]) <= self::MAX_FINDINGS) {
                    array_push($findings[$name], ...$scanner->scanLine($path, $line, $text));
                }
            }
        }

        return $findings;
    }
}
