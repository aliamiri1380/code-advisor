<?php

namespace CodeAdvisor\Review;

final class GitPatch
{
    private const HUNK = '/^@@ -(\d+)(?:,(\d+))? \+(\d+)(?:,(\d+))? @@/';

    public static function additions(string|iterable $patch): iterable
    {
        yield from self::headLines($patch, additionsOnly: true);
    }

    public static function headLines(string|iterable $patch, bool $additionsOnly = false): iterable
    {
        $line = null;
        foreach (is_string($patch) ? explode("\n", $patch) : $patch as $row) {
            if (str_starts_with($row, 'diff --git ')) {
                $line = null;
            } elseif (preg_match(self::HUNK, $row, $match)) {
                $line = (int) $match[3];
            } elseif ($line !== null && (str_starts_with($row, '+') || str_starts_with($row, ' '))) {
                if (! $additionsOnly || $row[0] === '+') {
                    yield $line => substr($row, 1);
                }
                $line++;
            }
        }
    }

    /** Yield diff fragments; null marks a row that cannot fit on its own. */
    public static function sections(string $patch, int $limit): iterable
    {
        if (self::encodedLength($patch) <= $limit) {
            yield $patch;

            return;
        }

        $hunks = preg_split('/(?=^@@ -\d+(?:,\d+)? \+\d+(?:,\d+)? @@)/m', $patch);
        array_shift($hunks); // Each fragment already carries its path separately.
        if ($hunks === []) {
            yield null;
        }
        $section = '';
        foreach ($hunks as $hunk) {
            if ($section !== '' && self::encodedLength($section.$hunk) > $limit) {
                yield $section;
                $section = '';
            }
            if (self::encodedLength($hunk) <= $limit) {
                $section .= $hunk;
            } else {
                yield from self::splitHunk($hunk, $limit);
            }
        }
        if ($section !== '') {
            yield $section;
        }
    }

    private static function splitHunk(string $hunk, int $limit): iterable
    {
        [$header, $body] = explode("\n", $hunk, 2);
        preg_match(self::HUNK, $header, $range);
        $old = (int) $range[1] + (int) ($range[2] === '0');
        $new = (int) $range[3] + (int) (($range[4] ?? '') === '0');
        $rows = preg_split('/\n(?!\\\\ No newline at end of file)/', rtrim($body, "\n"));
        $section = '';
        $size = 0;
        $oldStart = $old;
        $newStart = $new;
        foreach ($rows as $row) {
            $row .= "\n";
            $length = self::encodedLength($row);
            if ($size + $length > $limit - 64 && $section !== '') {
                yield self::numberedHunk($section, $oldStart, $newStart, $old, $new);
                $section = '';
                $size = 0;
            }
            if ($section === '') {
                $oldStart = $old;
                $newStart = $new;
            }
            $old += (int) ($row[0] === '-' || $row[0] === ' ');
            $new += (int) ($row[0] === '+' || $row[0] === ' ');
            if ($length > $limit - 64) {
                yield null;
            } else {
                $section .= $row;
                $size += $length;
            }
        }
        if ($section !== '') {
            yield self::numberedHunk($section, $oldStart, $newStart, $old, $new);
        }
    }

    private static function numberedHunk(string $body, int $oldStart, int $newStart, int $old, int $new): string
    {
        $removed = $old - $oldStart;
        $added = $new - $newStart;

        return sprintf("@@ -%d,%d +%d,%d @@\n", $removed ? $oldStart : $oldStart - 1, $removed,
            $added ? $newStart : $newStart - 1, $added).$body;
    }

    private static function encodedLength(string $text): int
    {
        return strlen(ReviewPrompt::encode([$text])) - 4;
    }
}
