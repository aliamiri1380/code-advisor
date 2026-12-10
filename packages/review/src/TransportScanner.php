<?php

namespace CodeAdvisor\Review;

final class TransportScanner
{
    public function scan(string $path, string $patch): array
    {
        $findings = [];
        $manifest = in_array(basename($path), ['package-lock.json', 'npm-shrinkwrap.json', 'composer.lock', 'pnpm-lock.yaml', 'yarn.lock'], true);
        foreach (GitPatch::additions($patch) as $line => $code) {
            if ($manifest && preg_match('/^\s*["\']?(?:resolved|tarball|url)["\']?\s*[: ]\s*["\']?http:\/\//i', $code)) {
                $findings[] = ['rule' => 'insecure-dependency-source', 'title' => 'Dependency source uses HTTP',
                    'description' => 'Use an HTTPS dependency source and regenerate the lockfile.', 'severity' => 'medium'];
            } elseif (preg_match('/\bcurl_setopt\([^,]+,\s*CURLOPT_SSL_VERIFYPEER\s*,\s*(?:false|0)\s*\)|\bNODE_TLS_REJECT_UNAUTHORIZED\s*=\s*[\'\"]?0[\b\'\";\s]?$/i', $code)) {
                $findings[] = ['rule' => 'tls-verification-disabled', 'title' => 'TLS peer verification is disabled',
                    'description' => 'Keep peer verification enabled and trust the intended certificate authority.', 'severity' => 'high'];
            } else {
                continue;
            }
            $findings[array_key_last($findings)] += ['path' => $path, 'line' => $line, 'source' => 'security', 'evidence' => ReviewText::clean($code, 200)];
        }

        return $findings;
    }
}
