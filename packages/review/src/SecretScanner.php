<?php

namespace CodeAdvisor\Review;

final class SecretScanner
{
    private const RULES = [
        'gitlab-token' => '/\bglpat-[A-Za-z0-9_-]{20,}\b/',
        'github-token' => '/\b(?:gh[pousr]_[A-Za-z0-9]{36,}|github_pat_[A-Za-z0-9_]{30,})\b/',
        'aws-access-key' => '/\b(?:AKIA|ASIA)[A-Z0-9]{16}\b/',
        'codeadvisor-token' => '/\bca_[A-Za-z0-9]{48}\b/',
        'private-key' => '/-----BEGIN (?:[A-Z0-9]+ )*PRIVATE KEY-----/',
    ];

    public static function redact(string $content): string
    {
        $content = preg_replace('/-----BEGIN (?:[A-Z0-9]+ )*PRIVATE KEY-----.*?-----END (?:[A-Z0-9]+ )*PRIVATE KEY-----/s', '[redacted private key]', $content);

        return preg_replace(array_values(self::RULES), '[redacted credential]', $content);
    }

    public static function locate(array $finding, string|iterable $file): ?int
    {
        $pattern = self::RULES[$finding['rule']] ?? null;
        if (! $pattern) {
            return null;
        }
        $expected = Evidence::normalize($finding['evidence']);
        $location = null;
        $number = 0;
        // Consume the stream before trusting the result: Git may fail or the file may contain binary data.
        foreach (is_string($file) ? explode("\n", $file) : $file as $line) {
            $number++;
            if ($location === null && preg_match($pattern, $line) && Evidence::normalize(ReviewText::clean($line, 200)) === $expected) {
                $location = $number;
            }
        }

        return $location;
    }

    public static function isCredentialRule(string $rule): bool
    {
        return isset(self::RULES[$rule]);
    }

    public function scan(string $path, string $patch): array
    {
        $findings = [];
        foreach (GitPatch::additions($patch) as $line => $code) {
            array_push($findings, ...$this->scanLine($path, $line, $code));
        }

        return $findings;
    }

    public function scanLine(string $path, int $line, string $code): array
    {
        $findings = [];
        foreach (self::RULES as $rule => $pattern) {
            if (preg_match($pattern, $code)) {
                $findings[] = [
                    'title' => 'Potential committed credential',
                    'description' => 'If this is a real credential, revoke or rotate it and load the replacement from a secret store.',
                    'severity' => 'high', 'source' => 'security', 'rule' => $rule,
                    'path' => $path, 'line' => $line, 'evidence' => ReviewText::clean($code, 200),
                ];
            }
        }

        return $findings;
    }
}
