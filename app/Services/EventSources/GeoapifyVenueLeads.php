<?php

namespace App\Services\EventSources;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/** Nearby map records are leads only. The official publisher verifier admits sources. */
class GeoapifyVenueLeads
{
    private const BACKOFF_KEY = 'events:geoapify-leads:retry-after';

    public function batch(float $deadline): array
    {
        $settings = (array) config('event_discovery.geoapify_venue_pilot', []);
        $apiKey = (string) config('services.geoapify.key', '');
        if (! ($settings['enabled'] ?? false) || $apiKey === '' || microtime(true) >= $deadline - 9
            || (int) Cache::get(self::BACKOFF_KEY, 0) > now()->timestamp) {
            return [];
        }
        $centers = (array) ($settings['centers'] ?? []);
        $categories = (array) ($settings['categories'] ?? []);
        $slots = [];
        foreach ($centers as $center) {
            foreach ($categories as $category) {
                if (is_array($center) && is_string($category) && $category !== '') {
                    $slots[] = [$center, $category];
                }
            }
        }
        if ($slots === []) {
            return [];
        }
        $cursor = (int) Cache::get('events:geoapify-leads:cursor:v1', 0);
        $choice = null;
        for ($offset = 0; $offset < count($slots); $offset++) {
            $index = ($cursor + $offset) % count($slots);
            [$center, $category] = $slots[$index];
            $slotKey = 'events:geoapify-leads:slot:v1:'.strtoupper((string) ($center['country_code'] ?? '')).':'.(string) ($center['city'] ?? '').':'.$category;
            if (! Cache::has($slotKey)) {
                $choice = [$center, $category, $slotKey, $index];
                break;
            }
        }
        if ($choice === null) {
            return [];
        }
        [$center, $category, $slotKey, $index] = $choice;
        $latitude = (float) ($center['latitude'] ?? 999);
        $longitude = (float) ($center['longitude'] ?? 999);
        $countryCode = strtoupper((string) ($center['country_code'] ?? ''));
        if (abs($latitude) > 90 || abs($longitude) > 180 || ! preg_match('/^[A-Z]{2}$/D', $countryCode)) {
            return [];
        }
        if (! Cache::add($slotKey.':working', true, now()->addMinutes(2))) {
            return [];
        }
        try {
            return $this->querySlot($settings, $apiKey, $center, $category, $slotKey, $index,
                $latitude, $longitude, $countryCode);
        } catch (Throwable $exception) {
            // A discovery supplement must never break the main scheduler.
            Cache::put('events:geoapify-leads:last-error', 'batch '.class_basename($exception), now()->addDay());
            return [];
        } finally {
            Cache::forget($slotKey.':working');
        }
    }

    private function querySlot(array $settings, string $apiKey, array $center, string $category,
        string $slotKey, int $index, float $latitude, float $longitude, string $countryCode): array
    {
        $allowed = Cache::lock('places:geoapify:budget-lock', 10)->block(2, function () use ($settings) {
            $day = gmdate('Y-m-d');
            $sharedKey = 'places:geoapify:budget:'.$day;
            $laneKey = 'events:geoapify-leads:budget:'.$day;
            $shared = (int) Cache::get($sharedKey, 0);
            $lane = (int) Cache::get($laneKey, 0);
            if ($shared >= min(1000, max(1, (int) ($settings['shared_budget_ceiling'] ?? 1000)))
                || $lane >= min(40, max(1, (int) ($settings['daily_credit_limit'] ?? 24)))) {
                return false;
            }
            Cache::put($sharedKey, $shared + 1, now()->addDays(2));
            Cache::put($laneKey, $lane + 1, now()->addDays(2));

            return true;
        });
        if (! $allowed) {
            return [];
        }
        try {
            $response = Cache::lock('places:geoapify:request-lock', 12)->block(2, function () use ($apiKey, $category, $latitude, $longitude) {
                $last = (float) Cache::get('places:geoapify:last-request', 0);
                $wait = .21 - (microtime(true) - $last);
                if ($wait > 0) {
                    usleep((int) ($wait * 1000000));
                }
                Cache::put('places:geoapify:last-request', microtime(true), 60);

                return Http::withHeaders(['x-api-key' => $apiKey])->acceptJson()->connectTimeout(3)->timeout(8)
                    ->post('https://api.geoapify.com/v2/places', [
                        'categories' => [$category],
                        'filter' => ['type' => 'circle', 'lat' => $latitude, 'lon' => $longitude, 'radius' => 20000],
                        'bias' => ['type' => 'proximity', 'lat' => $latitude, 'lon' => $longitude],
                        'limit' => 20,
                    ]);
            });
            if (in_array($response->status(), [429, 503], true)) {
                $header = (string) $response->header('Retry-After');
                $retry = ctype_digit($header) ? (int) $header : max(0, (strtotime($header) ?: 0) - now()->timestamp);
                Cache::put(self::BACKOFF_KEY, now()->timestamp + min(86400, max(60, $retry)), now()->addDay());

                return [];
            }
            if (in_array($response->status(), [401, 403], true)) {
                Cache::put(self::BACKOFF_KEY, now()->timestamp + 86400, now()->addDay());

                return [];
            }
            if (! $response->successful() || ! is_array($response->json('features'))) {
                return [];
            }
            Cache::put($slotKey, true, now()->addDays(7));
            Cache::put('events:geoapify-leads:cursor:v1', $index + 1, now()->addDays(30));
            $leads = [];
            foreach ($response->json('features') as $feature) {
                $properties = $feature['properties'] ?? [];
                $coordinates = $feature['geometry']['coordinates'] ?? [];
                $lat = $properties['lat'] ?? ($coordinates[1] ?? null);
                $lon = $properties['lon'] ?? ($coordinates[0] ?? null);
                $name = trim((string) ($properties['name'] ?? ''));
                $placeId = (string) ($properties['place_id'] ?? '');
                $website = trim((string) ($properties['website'] ?? ''));
                if (! is_numeric($lat) || ! is_numeric($lon) || abs((float) $lat) > 90 || abs((float) $lon) > 180
                    || $name === '' || mb_strlen($name) > 150 || $placeId === '' || strlen($placeId) > 200
                    || strtoupper((string) ($properties['country_code'] ?? '')) !== $countryCode
                    || VerifiedVenueIdentity::distance($latitude, $longitude, (float) $lat, (float) $lon) > 20) {
                    continue;
                }
                $website = preg_replace('~^http://~i', 'https://', $website);
                $host = strtolower((string) parse_url($website, PHP_URL_HOST));
                if ($host === '' || preg_match('/(?:^|\.)(?:facebook\.com|instagram\.com|tiktok\.com|x\.com|twitter\.com|linktr\.ee|eventbrite\.[a-z.]+|tripadvisor\.[a-z.]+|google\.[a-z.]+|booking\.com)$/iD', $host)) {
                    continue;
                }
                try {
                    app(SourceUrlPolicy::class)->validate($website, [$host]);
                } catch (Throwable) {
                    continue;
                }
                $leads[] = [
                    'id' => 'gp-'.substr(hash('sha256', $placeId), 0, 24),
                    'provider_authority' => 'geoapify-venue-worker-v1',
                    'provider_place_id' => $placeId,
                    'name' => $name, 'aliases' => [], 'local_aliases_checked' => true,
                    'website' => $website, 'country_code' => $countryCode,
                    'country_name' => (string) ($center['country_name'] ?? $countryCode),
                    'latitude' => (float) $lat, 'longitude' => (float) $lon,
                    'discovery_lane' => 'geoapify-venue-pilot',
                ];
            }

            return $leads;
        } catch (Throwable $exception) {
            Cache::put('events:geoapify-leads:last-error', 'query '.class_basename($exception), now()->addDay());
            return [];
        }
    }
}
