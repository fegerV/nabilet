<?php

declare(strict_types=1);

namespace Nabilet\Modules\OAuth\Support;

/** Resolve once, validate all answers and pin the connection to a checked address. */
class CimdNetworkPolicy
{
    /** @return list<string> */
    public function addresses(string $host): array
    {
        $host = strtolower(trim($host, '[]'));
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return self::publicAddress($host) ? [$host] : [];
        }
        if (! function_exists('dns_get_record') || ! preg_match('/^[a-z0-9.-]+$/D', $host)) {
            return [];
        }
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        if (! is_array($records)) {
            return [];
        }
        $addresses = [];
        foreach ($records as $record) {
            $address = $record['ip'] ?? $record['ipv6'] ?? null;
            if ($address === null) {
                continue;
            }
            if (! self::publicAddress($address)) {
                return [];
            }
            $addresses[] = $address;
        }

        return array_values(array_unique($addresses));
    }

    public static function publicAddress(string $address): bool
    {
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false) {
            return false;
        }
        $packed = inet_pton($address);
        if ($packed === false) {
            return false;
        }
        if (strlen($packed) === 4) {
            return ord($packed[0]) < 224;
        }
        // Global unicast only; no multicast, NAT64, IPv4 mapping or 6to4 tunnels.
        return (ord($packed[0]) & 0xe0) === 0x20
            && ! str_starts_with($packed, "\x20\x02")
            && ! str_starts_with($packed, "\x20\x01\x00\x00");
    }
}
