<?php

namespace App\Services\EventSources;

use DateTimeZone;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** A bounded timezone lookup for an already corroborated physical venue. */
class VerifiedVenueTimezone
{
    public function resolve(float $lat, float $lon, float $deadline): array
    {
        if (! is_finite($lat) || ! is_finite($lon) || abs($lat) > 90 || abs($lon) > 180) {
            throw new RuntimeException('The verified venue has invalid coordinates.');
        }
        $cacheKey = 'events:verified-venue-timezone:v1:'.hash('sha256', sprintf('%.5f,%.5f', $lat, $lon));
        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }
        if ($deadline - microtime(true) < 3.0) {
            throw new RuntimeException('Timezone verification needs another bounded pass.');
        }

        return Cache::lock($cacheKey.':lock', 10)->block(2, function () use ($lat, $lon, $deadline, $cacheKey): array {
            $cached = Cache::get($cacheKey);
            if (is_array($cached)) {
                return $cached;
            }
            $key = config('services.geoapify.key');
            if (! is_string($key) || $key === '') {
                throw new RuntimeException('Timezone verification is unavailable.');
            }
            $allowed = Cache::lock('places:geoapify:budget-lock', 10)->block(2, function (): bool {
                $day = gmdate('Y-m-d');
                $allKey = 'places:geoapify:budget:'.$day;
                $zoneKey = 'events:geoapify-timezone:budget:'.$day;
                $all = (int) Cache::get($allKey, 0);
                $zones = (int) Cache::get($zoneKey, 0);
                if ($all >= 1800 || $zones >= 100) {
                    return false;
                }
                Cache::put($allKey, $all + 1, now()->addDays(2));
                Cache::put($zoneKey, $zones + 1, now()->addDays(2));

                return true;
            });
            if (! $allowed) {
                throw new RuntimeException('Timezone lookup budget reached.');
            }
            $remaining = $deadline - microtime(true);
            if ($remaining < 2.0) {
                throw new RuntimeException('Timezone verification needs another bounded pass.');
            }
            $json = Http::withHeaders(['x-api-key' => $key])->connectTimeout(2)
                ->timeout(min(5.0, $remaining))
                ->get('https://api.geoapify.com/v1/timezone', ['lat' => $lat, 'lon' => $lon])->throw()->json();
            $zones = $json['timezones'] ?? null;
            $zone = is_array($zones) && count($zones) === 1 ? $zones[0]['name'] ?? null : null;
            if (! is_numeric($json['lat'] ?? null) || ! is_numeric($json['lon'] ?? null)
                || abs((float) $json['lat'] - $lat) > .01 || abs((float) $json['lon'] - $lon) > .01
                || ! is_string($zone) || str_starts_with($zone, 'Etc/')
                || ! in_array($zone, DateTimeZone::listIdentifiers(), true)) {
                throw new RuntimeException('The venue timezone was not uniquely verified.');
            }
            $result = ['name' => $zone, 'provider' => 'geoapify-timezone-v1',
                'tzdb_version' => is_string($json['tzdb_version'] ?? null) ? $json['tzdb_version'] : null];
            Cache::put($cacheKey, $result, now()->addDays(30));

            return $result;
        });
    }
}
