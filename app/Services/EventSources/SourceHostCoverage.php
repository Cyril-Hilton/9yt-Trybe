<?php

namespace App\Services\EventSources;

use Illuminate\Support\Facades\DB;

/** Keep discovered calendars separate from existing refreshing or paused sources. */
class SourceHostCoverage
{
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
