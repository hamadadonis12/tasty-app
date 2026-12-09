<?php

declare(strict_types=1);

namespace App\Infrastructure\Partners;

use App\Domain\Providers\HostResolver;

/** The system resolver: A and AAAA records (tracker G-126). */
final class DnsHostResolver implements HostResolver
{
    public function resolve(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }

        $found = [];
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);

        foreach (is_array($records) ? $records : [] as $record) {
            $ip = $record['ip'] ?? $record['ipv6'] ?? null;

            if (is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP) !== false) {
                $found[] = $ip;
            }
        }

        return array_values(array_unique($found));
    }
}
