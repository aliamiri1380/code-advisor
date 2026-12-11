<?php

namespace CodeAdvisor\Review;

use RuntimeException;

final class SecurityScan
{
    private const FILES_PER_SLICE = 100;

    private const MAX_FINDINGS = 200;

    public function run(GitRepository $git, ReviewIndex $index, array $paths, array $scanners, array $result, int $deadline, ?array &$progress): array
    {
        $available = ['credentials' => new SecretScanner(), 'transport' => new TransportScanner()];
        $selected = array_intersect_key($available, array_fill_keys($scanners, true));
        $result['context']['scanners'] = array_keys($selected);
        if (! $selected) {
            $result['stages']['security'] = 'unavailable';
            $result['errors']['security'] = 'No security scanners are enabled for this review.';

            return $result;
        }

        $scan = $progress['security'] ?? ['next' => 0, 'scanned' => 0, 'findings' => array_fill_keys(array_keys($selected), [])];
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
                $scan['findings'] = $this->scanLines($path, GitPatch::additions($rows), $selected, $scan['findings']);
                $scan['scanned']++;
            } catch (RuntimeException) {
                // Binary or unreadable patches cannot contribute even partially read findings.
            }
        }
        if ($progress !== null) {
            $progress['security'] = $scan;
            $progress['pending'] = $scan['next'] > $start && $scan['next'] < count($paths);
        }

        $findings = array_merge(...array_values($scan['findings']));
        $result['context']['omitted'] = count($paths) - $scan['scanned'];
        $result['stages']['security'] = $result['context']['omitted'] || count($findings) > self::MAX_FINDINGS ? 'partial' : 'completed';
        $result['findings'] = array_slice($findings, 0, self::MAX_FINDINGS);

        return $result;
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
