<?php

namespace App\GitLab;

use App\Network\PublicHttpsOrigin;
use RuntimeException;

final class GitLabOrigin
{
    public readonly string $url;

    private function __construct(private readonly PublicHttpsOrigin $origin)
    {
        $this->url = $origin->url;
    }

    public static function parse(string $input): ?self
    {
        $origin = PublicHttpsOrigin::parse($input);

        return $origin === null ? null : new self($origin);
    }

    public function pinnedAddress(): string
    {
        try {
            return $this->origin->pinnedAddress();
        } catch (RuntimeException $error) {
            throw new GitLabOriginException($error->getMessage());
        }
    }
}
