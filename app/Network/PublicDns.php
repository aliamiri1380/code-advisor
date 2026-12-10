<?php

namespace App\Network;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class PublicDns
{
    public function addresses(string $host): array
    {
        // The root dot keeps the server's DNS search suffixes out of the lookup.
        $name = $host.'.';
        if (config('codeadvisor.dns_over_https')) {
            return $this->httpsAddresses($name);
        }
        $ipv4 = gethostbynamel($name) ?: [];
        $ipv6 = @dns_get_record($name, DNS_AAAA) ?: [];

        return array_values(array_unique([...$ipv4, ...array_column($ipv6, 'ipv6')]));
    }

    private function httpsAddresses(string $name): array
    {
        $addresses = [];
        foreach (['A' => 1, 'AAAA' => 28] as $type => $recordType) {
            try {
                // A fixed HTTPS resolver needs no bootstrap lookup through the local VPN.
                $response = Http::accept('application/dns-json')->withoutRedirecting()->connectTimeout(2)->timeout(4)
                    ->withOptions(['verify' => true, 'proxy' => ''])
                    ->get('https://1.1.1.1/dns-query', ['name' => $name, 'type' => $type]);
            } catch (ConnectionException) {
                return [];
            }
            $reply = $response->json();
            if (! $response->ok() || ($reply['Status'] ?? null) !== 0 || ($reply['TC'] ?? null) !== false
                || ! is_array($reply['Answer'] ?? [])) {
                return [];
            }
            foreach ($reply['Answer'] ?? [] as $record) {
                if (($record['type'] ?? null) === $recordType) {
                    $ip = $record['data'] ?? null;
                    if (! is_string($ip) || ! filter_var($ip, FILTER_VALIDATE_IP, $type === 'A' ? FILTER_FLAG_IPV4 : FILTER_FLAG_IPV6)) {
                        return [];
                    }
                    $addresses[] = $ip;
                }
            }
        }

        return array_values(array_unique($addresses));
    }
}
