<?php

namespace CodeAdvisor\Review;

final class Evidence
{
    public static function fingerprint(array $finding): string
    {
        return hash('sha256', implode("\0", [$finding['source'], $finding['rule'], $finding['path'], self::normalize($finding['evidence'])]));
    }

    public static function normalize(string $evidence): string
    {
        return trim(preg_replace('/\s+/u', ' ', $evidence) ?? $evidence);
    }

    public static function matches(array $previous, array $current): bool
    {
        if ($previous['source'] === $current['source'] && $previous['rule'] !== $current['rule']) {
            return false;
        }
        $left = self::normalize($previous['evidence']);
        $right = self::normalize($current['evidence']);

        return $left !== '' && $right !== '' && ($left === $right || ($previous['source'] !== $current['source']
            && min(strlen($left), strlen($right)) >= 8
            && (str_contains($left, $right) || str_contains($right, $left))));
    }
}
