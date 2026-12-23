<?php

namespace App\Services\SEO;

use App\Models\Event;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/** Only publish city guides backed by current, approved event listings. */
final class CityEventGuideCatalog
{
    public function entries(): array
    {
        return Cache::remember('seo:city-event-guides:v1', now()->addMinutes(15), function (): array {
            $countries = collect(config('event_discovery.countries', []))
                ->filter(fn ($row) => is_array($row) && preg_match('/^[A-Z]{2}$/D', $row['code'] ?? ''))
                ->pluck('name', 'code')->all();
            $rows = Event::approved()->upcoming()
                ->whereNotNull('country_code')->whereNotNull('city')->where('city', '!=', '')
                ->whereNotNull('slug')->where('slug', '!=', '')
                ->selectRaw('country_code, city, COUNT(*) as total')
                ->groupBy('country_code', 'city')->havingRaw('COUNT(*) >= 3')
                ->orderByDesc('total')->limit(1000)->get();
            $entries = [];
            $seen = [];
            foreach ($rows as $row) {
                $country = strtoupper((string) $row->country_code);
                $city = trim((string) $row->city);
                $slug = Str::slug($city);
                if (! isset($countries[$country]) || $slug === '' || mb_strlen($city) > 80) {
                    continue;
                }
                $key = $country.'/'.$slug;
                // Ambiguous spellings do not receive two competing canonical URLs.
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $entries[] = ['country_code' => $country, 'country_name' => $countries[$country],
                    'city' => $city, 'slug' => $slug, 'events' => (int) $row->total];
            }

            return $entries;
        });
    }

    public function find(string $country, string $citySlug): ?array
    {
        foreach ($this->entries() as $entry) {
            if ($entry['country_code'] === strtoupper($country) && $entry['slug'] === $citySlug) {
                return $entry;
            }
        }

        return null;
    }
}
