<?php

namespace CodeAdvisor\Review;

final class TransportScanner
{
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
        $manifest = in_array(basename($path), ['package-lock.json', 'npm-shrinkwrap.json', 'composer.lock', 'pnpm-lock.yaml', 'yarn.lock'], true);
        if ($manifest && preg_match('/^\s*["\']?(?:resolved|tarball|url)["\']?\s*[: ]\s*["\']?http:\/\//i', $code)) {
            $finding = ['rule' => 'insecure-dependency-source', 'title' => 'Dependency source uses HTTP',
                'description' => 'Use an HTTPS dependency source and regenerate the lockfile.', 'severity' => 'medium'];
        } elseif (preg_match('/\bcurl_setopt\([^,]+,\s*CURLOPT_SSL_VERIFYPEER\s*,\s*(?:false|0)\s*\)|\bNODE_TLS_REJECT_UNAUTHORIZED\s*=\s*[\'\"]?0[\b\'\";\s]?$/i', $code)) {
            $finding = ['rule' => 'tls-verification-disabled', 'title' => 'TLS peer verification is disabled',
                'description' => 'Keep peer verification enabled and trust the intended certificate authority.', 'severity' => 'high'];
        } else {
            return [];
        }

        return [$finding + ['path' => $path, 'line' => $line, 'source' => 'security', 'evidence' => ReviewText::clean($code, 200)]];
    }
}
