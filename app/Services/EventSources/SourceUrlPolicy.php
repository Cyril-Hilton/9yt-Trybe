<?php

namespace App\Services\EventSources;

use InvalidArgumentException;

class SourceUrlPolicy
{
    /** Exact hosts only: no wildcard domains, credentials, non-HTTPS or IP literals. */
    public function validate(string $url, array $allowedHosts): string
    {
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));
        $allowedHosts = array_map(fn ($host) => strtolower(trim((string) $host)), $allowedHosts);

        if (strlen($url) > 2048 || !filter_var($url, FILTER_VALIDATE_URL)
            || ($parts['scheme'] ?? '') !== 'https' || $host === ''
            || isset($parts['user']) || isset($parts['pass'])
            || (isset($parts['port']) && $parts['port'] !== 443)
            || !preg_match('/^[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?$/D', $host)
            || !str_contains($host, '.') || str_contains($host, '..')
            || filter_var(trim($host, '[]'), FILTER_VALIDATE_IP)
            || preg_match('/(?:^|\.)(?:localhost|local|internal|invalid|test)$/D', $host)
            || !in_array($host, $allowedHosts, true)) {
            throw new InvalidArgumentException('URL must use HTTPS on an explicitly configured public host.');
        }

        return $url;
    }
}
