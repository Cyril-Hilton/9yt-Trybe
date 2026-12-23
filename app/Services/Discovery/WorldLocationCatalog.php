<?php

namespace App\Services\Discovery;

use Illuminate\Support\Facades\Cache;

/** Offline public geography, separate from event inventory and customer data. */
final class WorldLocationCatalog
{
    public function countries(): array
    {
        return $this->read('countries');
    }

    public function regions(string $country): array
    {
        return array_map(fn ($region) => ['code' => $region['code'], 'name' => $region['name']], $this->readCountry($country)['regions'] ?? []);
    }

    public function regionAliases(string $country, string $region): array
    {
        foreach ($this->regions($country) as $candidate) {
            if (mb_strtolower($candidate['code']) === mb_strtolower($region) || mb_strtolower($candidate['name']) === mb_strtolower($region)) {
                return array_values(array_unique([$candidate['code'], $candidate['name']]));
            }
        }

        return [$region];
    }

    public function cities(string $country, string $region, string $query = ''): array
    {
        $aliases = array_map('mb_strtolower', $this->regionAliases($country, $region));
        $cities = [];
        foreach ($this->readCountry($country)['regions'] ?? [] as $candidate) {
            if ($region !== '' && !in_array(mb_strtolower($candidate['code']), $aliases, true) && !in_array(mb_strtolower($candidate['name']), $aliases, true)) {
                continue;
            }
            foreach ($candidate['cities'] as $city) {
                if ($query === '' || mb_stripos($city, $query) !== false) {
                    $cities[$city] = $city;
                }
            }
        }
        natcasesort($cities);

        return array_values($cities);
    }

    private function readCountry(string $country): array
    {
        $country = strtoupper($country);

        return preg_match('/^[A-Z]{2}$/D', $country) ? $this->read($country) : [];
    }

    private function read(string $key): array
    {
        $path = public_path('data/event-locations/'.$key.'.json');
        if (!is_file($path)) {
            return [];
        }

        return Cache::remember('geography:v6.2:'.$key.':'.filemtime($path), now()->addDays(7), static function () use ($path) {
            return json_decode(file_get_contents($path), true, 16, JSON_THROW_ON_ERROR);
        });
    }
}
