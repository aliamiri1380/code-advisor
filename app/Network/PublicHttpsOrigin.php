<?php

namespace App\Network;

use RuntimeException;

final class PublicHttpsOrigin
{
    private function __construct(
        public readonly string $url,
        private readonly string $host,
        private readonly int $port,
    ) {}

    public static function parse(string $input): ?self
    {
        if (! preg_match('~\A(?:https://)?([a-z0-9.-]+)(?::([0-9]{1,5}))?/?\z~i', trim($input), $parts)) {
            return null;
        }
        $host = strtolower($parts[1]);
        $host = str_ends_with($host, '.') ? substr($host, 0, -1) : $host;
        $port = isset($parts[2]) ? (int) $parts[2] : 443;
        $url = 'https://'.$host.($port === 443 ? '' : ':'.$port);
        if (strlen($url) > 240 || $port < 1 || $port > 65535
            || ! preg_match('/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?\z/', $host)) {
            return null;
        }

        return new self($url, $host, $port);
    }

    public function pinnedAddress(): string
    {
        $addresses = app(PublicDns::class)->addresses($this->host);
        if ($addresses === []) {
            throw new RuntimeException('The hostname could not be resolved.');
        }
        foreach ($addresses as $address) {
            if (! self::isPublic($address)) {
                throw new RuntimeException('The hostname must resolve only to public IP addresses.');
            }
        }
        $pins = array_map(fn (string $ip) => str_contains($ip, ':') ? '['.$ip.']' : $ip, $addresses);

        return $this->host.':'.$this->port.':'.implode(',', $pins);
    }

    private static function isPublic(string $address): bool
    {
        if (! filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE)) {
            return false;
        }
        $bytes = inet_pton($address);
        if (strlen($bytes) === 4) {
            return ord($bytes[0]) < 224; // Exclude multicast.
        }

        // Only global unicast, excluding the documentation block added after PHP 8.3's IP table.
        return (ord($bytes[0]) & 0xe0) === 0x20
            && ! (str_starts_with($bytes, "\x3f\xff") && ord($bytes[2]) < 16);
    }
}
