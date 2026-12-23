<?php

namespace App\Services\Discovery;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

final class DeviceEventArea
{
    public function resolve(float $latitude, float $longitude): ?array
    {
        // A 0.01-degree cell avoids repeat requests for small movements. Store
        // only the coarse cell and city, never the visitor's precise position.
        $cell = sprintf('%.2f:%.2f', $latitude, $longitude);
        $key = 'events:device-area:v2:'.hash('sha256', $cell);
        if (Cache::has($key)) {
            return Cache::get($key);
        }
        $apiKey = config('services.geoapify.key');
        if (! is_string($apiKey) || $apiKey === '') {
            return null;
        }
        try {
            $allowed = Cache::lock('places:geoapify:budget-lock', 10)->block(2, function () {
                $day = gmdate('Y-m-d');
                $sharedKey = 'places:geoapify:budget:'.$day;
                $areaKey = 'events:device-area:budget:'.$day;
                $shared = (int) Cache::get($sharedKey, 0);
                $areas = (int) Cache::get($areaKey, 0);
                if ($shared >= 1800 || $areas >= 400) {
                    return false;
                }
                Cache::put($sharedKey, $shared + 1, now()->addDays(2));
                Cache::put($areaKey, $areas + 1, now()->addDays(2));

                return true;
            });
            if (! $allowed) {
                return null;
            }
            $result = Cache::lock('places:geoapify:request-lock', 12)->block(2, function () use ($latitude, $longitude, $apiKey) {
                $last = (float) Cache::get('places:geoapify:last-request', 0);
                $wait = 0.25 - (microtime(true) - $last);
                if ($wait > 0) {
                    usleep((int) ($wait * 1000000));
                }
                Cache::put('places:geoapify:last-request', microtime(true), 60);

                return Http::connectTimeout(2)->timeout(4)->get('https://api.geoapify.com/v1/geocode/reverse', [
                    'lat' => round($latitude, 2), 'lon' => round($longitude, 2),
                    'type' => 'city', 'limit' => 1, 'lang' => 'en', 'apiKey' => $apiKey,
                ]);
            });
            if (! $result->successful()) {
                return null;
            }
            $place = $result->json('features.0.properties', []);
            $city = trim((string) ($place['city'] ?? $place['town'] ?? $place['name'] ?? ''));
            $region = trim((string) ($place['state'] ?? ''));
            $region = trim((string) preg_replace('/\s+(region|state|province)$/iu', '', $region));
            // Reverse geocoders can return an administrative district instead
            // of the metro city. Treat that as a region selection so events
            // throughout the visitor's region remain visible.
            if (preg_match('/\b(district|municipality|county|borough)\b/iu', $city)) {
                $city = '';
            }
            $country = strtoupper((string) ($place['country_code'] ?? ''));
            if (($city === '' && $region === '') || mb_strlen($city) > 120 || mb_strlen($region) > 120 || ! preg_match('/^[A-Z]{2}$/D', $country)) {
                return null;
            }
            $area = ['country' => $country, 'city' => $city ?: null, 'region' => $region ?: null];
            Cache::put($key, $area, now()->addDays(7));

            return $area;
        } catch (\Throwable $e) {
            return null;
        }
    }
}
