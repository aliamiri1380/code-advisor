<?php

namespace CodeAdvisor\Review;

final class ReviewText
{
    public static function clean(mixed $value, int $bytes): string
    {
        if (! is_string($value)) {
            return '';
        }

        return trim(mb_strcut(preg_replace('/[\x00-\x08\x0b-\x1f\x7f]/', '', SecretScanner::redact(mb_scrub($value, 'UTF-8'))), 0, $bytes, 'UTF-8'));
    }

    public static function sha(mixed $value): bool
    {
        return is_string($value) && preg_match('/^(?:[0-9a-f]{40}|[0-9a-f]{64})$/D', $value) === 1;
    }
}
