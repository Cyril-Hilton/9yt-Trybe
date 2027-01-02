<?php

namespace App\Services\EventSources;

use Illuminate\Support\Facades\DB;

/** Keep discovered calendars separate from existing refreshing or paused sources. */
class SourceHostCoverage
{
    /** @return array{provider_items: array<string, bool>, websites: array<string, bool>} */
    public function reservedVenueClaims(): array
    {
        $items = [];
        $websites = [];
        foreach (DB::table('event_sources')->get(['key', 'url', 'verification_evidence']) as $source) {
            $static = config('event_sources.sources.'.$source->key);
            if (is_array($static) && ($static['fetch_enabled'] ?? true) === false) {
                continue;
            }
            $evidence = json_decode((string) ($source->verification_evidence ?? ''), true);
            if (is_array($evidence) && preg_match('/^(?:Q\d+|gp-[a-f0-9]{24})$/D', (string) ($evidence['provider_item'] ?? ''))) {
                $items[$evidence['provider_item']] = true;
            }
            foreach ([$source->url, is_array($evidence) ? ($evidence['claim_website'] ?? null) : null] as $url) {
                $claim = self::websiteClaim($url);
                if ($claim !== null) {
                    $websites[$claim] = true;
                }
            }
        }

        return ['provider_items' => $items, 'websites' => $websites];
    }

    public static function websiteClaim(mixed $url): ?string
    {
        if (! is_string($url)) {
            return null;
        }
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if ($host === '') {
            return null;
        }
        $path = rtrim((string) parse_url($url, PHP_URL_PATH), '/');

        return preg_replace('/^www\./', '', $host).$path;
    }

    public function reservedHosts(): array
    {
        $hosts = [];
        foreach (DB::table('event_sources')->get(['key', 'url']) as $source) {
            $static = config('event_sources.sources.'.$source->key);
            // A reviewed one-off listing has no refreshable calendar. Its host
            // may still publish an independently verifiable official calendar.
            if (is_array($static) && ($static['fetch_enabled'] ?? true) === false) {
                continue;
            }
            $host = strtolower((string) parse_url((string) $source->url, PHP_URL_HOST));
            if ($host !== '') {
                $hosts[preg_replace('/^www\./', '', $host)] = true;
            }
        }

        return $hosts;
    }
}
