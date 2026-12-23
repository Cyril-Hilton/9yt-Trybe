<?php

namespace App\Services\EventSources;

use RuntimeException;

class PublicHostResolver
{
    /** Resolve once and pin these public addresses for the actual HTTPS request. */
    public function resolve(string $host): array
    {
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        $addresses = array_values(array_unique(array_filter(array_map(
            fn (array $record) => $record['ip'] ?? $record['ipv6'] ?? null,
            is_array($records) ? $records : []
        ))));

        if ($addresses === []) {
            throw new RuntimeException('The configured source host has no public address.');
        }
        foreach ($addresses as $address) {
            if (!filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE)
                || str_contains(strtolower($address), '::ffff:')) {
                throw new RuntimeException('Source hosts must resolve only to public addresses.');
            }
        }

        return $addresses;
    }
}
