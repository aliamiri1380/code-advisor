<?php

namespace App\Reviews;

use App\Network\PublicHttpsOrigin;
use RuntimeException;

final class OpenAiEndpoint
{
    public const MAX_LENGTH = 500;

    private function __construct(public readonly string $url, private readonly PublicHttpsOrigin $origin) {}

    public static function parse(string $input): self
    {
        if (! preg_match('#\A((?:https://)?[a-z0-9.:-]+)(/[a-z0-9._~/-]*)?\z#i', trim($input), $parts)
            || ! ($origin = PublicHttpsOrigin::parse($parts[1]))) {
            throw new RuntimeException('Enter a public HTTPS hostname or API base URL without credentials, a query, or a fragment.');
        }

        $path = rtrim($parts[2] ?? '', '/');
        $url = $origin->url.($path === '' ? '/v1' : $path);
        if (strlen($url) > self::MAX_LENGTH) {
            throw new RuntimeException('The provider base URL is too long.');
        }

        return new self($url, $origin);
    }

    public function pinnedAddress(): string
    {
        return $this->origin->pinnedAddress();
    }
}
