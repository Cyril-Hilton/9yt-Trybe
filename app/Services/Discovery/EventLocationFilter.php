<?php

namespace App\Services\Discovery;

use App\Models\Event;
use App\Services\Localization\CountryLookup;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class EventLocationFilter
{
    private const SESSION_KEY = 'events.location.v1';

    private const ATTRIBUTE_KEY = '_events_location';

    public function resolve(Request $request): array
    {
        if ($request->attributes->has(self::ATTRIBUTE_KEY)) {
            return $request->attributes->get(self::ATTRIBUTE_KEY);
        }
        $values = Validator::make($request->query(), [
            'scope' => 'nullable|in:local,world,gps', 'country' => 'nullable|string|alpha|size:2',
            'city' => 'nullable|string|max:120', 'region' => 'nullable|string|max:120', 'location' => 'nullable|string|max:120',
            'lat' => 'nullable|required_if:scope,gps|numeric|between:-90,90|required_with:lon', 'lon' => 'nullable|required_if:scope,gps|numeric|between:-180,180|required_with:lat',
            'radius' => 'nullable|numeric|min:5|max:200',
            'location_source' => 'nullable|in:device,area,ip_approximate',
        ])->validate();
        $knownCountries = class_exists(WorldLocationCatalog::class) ? array_column(app(WorldLocationCatalog::class)->countries(), 'code') : [];
        if (! empty($values['country']) && $knownCountries !== [] && ! in_array(strtoupper($values['country']), $knownCountries, true)) {
            throw ValidationException::withMessages(['country' => 'Choose an available country.']);
        }
        $explicit = collect(['scope', 'country', 'city', 'region', 'location', 'lat', 'lon'])->contains(fn ($key) => $request->query->has($key));
        $remembered = $request->hasSession() ? $request->session()->get(self::SESSION_KEY) : null;
        // Worldwide discovery is a deliberate one-page choice, not a sticky
        // location for a visitor who returns to the local homepage later.
        if (! $explicit && is_array($remembered) && ($remembered['scope'] ?? '') !== 'world' && ! empty($remembered['selected'])) {
            $context = $remembered;
        } else {
            $country = app(CountryLookup::class)->country((string) $request->ip()) ?: 'GH';
            if (in_array($country, ['ZZ', 'XX'], true) || ($knownCountries !== [] && ! in_array($country, $knownCountries, true))) {
                $country = 'GH';
            }
            $context = ['scope' => 'local', 'country' => $country, 'region' => null, 'city' => null,
                'location' => null, 'lat' => null, 'lon' => null, 'radius' => 75, 'coordinate_source' => null,
                'selected' => false];
            if (($values['scope'] ?? '') === 'world') {
                $context = [...$context, 'scope' => 'world', 'country' => null, 'city' => null, 'selected' => true];
            } elseif (isset($values['lat'], $values['lon'])) {
                $context = [...$context, 'scope' => 'gps', 'country' => null, 'city' => null,
                    'lat' => round((float) $values['lat'], 4), 'lon' => round((float) $values['lon'], 4), 'radius' => (float) ($values['radius'] ?? 75),
                    'coordinate_source' => $values['location_source'] ?? 'device', 'selected' => true];
                // Most imported announcements have a verified city but no
                // venue coordinates. Resolve the device's city so they remain
                // discoverable instead of returning an empty nearby feed.
                $area = app(DeviceEventArea::class)->resolve($context['lat'], $context['lon']);
                if ($area) {
                    $context['country'] = $area['country'];
                    $context['city'] = $area['city'];
                    $context['region'] = $area['city'] ? null : ($area['region'] ?? null);
                }
            } elseif ($explicit && ($values['scope'] ?? '') !== 'local') {
                $context['country'] = ! empty($values['country']) ? strtoupper($values['country']) : ($remembered['country'] ?? $country);
                $context['region'] = $this->text($values['region'] ?? null);
                if ($context['country'] && $context['region'] && class_exists(WorldLocationCatalog::class)) {
                    $canonical = collect(app(WorldLocationCatalog::class)->regions($context['country']))->first(fn ($region) => mb_strtolower($region['code']) === mb_strtolower($context['region']) || mb_strtolower($region['name']) === mb_strtolower($context['region']));
                    $context['region'] = $canonical['name'] ?? $context['region'];
                }
                $context['city'] = $this->text($values['city'] ?? null);
                $context['location'] = $this->text($values['location'] ?? null);
                if ($context['location'] && empty($values['country']) && ! $context['region'] && ! $context['city']) {
                    $context['country'] = null;
                }
                $context['selected'] = true;
            }
        }
        // Stored preferences come from this validated resolver; never derive a city from an IP address.
        $context['label'] = $this->label($context);
        $context['cache_key'] = hash('sha256', json_encode(['version' => 4, ...array_intersect_key($context, array_flip(['scope', 'country', 'region', 'city', 'location', 'lat', 'lon', 'radius', 'coordinate_source', 'selected']))], JSON_THROW_ON_ERROR));
        if ($explicit && $request->hasSession()) {
            if ($context['scope'] === 'world') {
                $request->session()->forget(self::SESSION_KEY);
            } else {
                $request->session()->put(self::SESSION_KEY, $context);
            }
        }
        $request->attributes->set(self::ATTRIBUTE_KEY, $context);

        return $context;
    }

    public function apply(Builder $query, Request $request): array
    {
        $context = $this->resolve($request);
        $this->applyContext($query, $context);

        return $context;
    }

    public function applyContext(Builder $query, array $context): void
    {
        if (! empty($context['empty'])) {
            $query->whereRaw('1 = 0');

            return;
        }
        if (($context['scope'] ?? '') === 'world') {
            return;
        }
        if (! empty($context['country'])) {
            $query->where('country_code', $context['country']);
        }
        if (! empty($context['region'])) {
            $catalog = class_exists(WorldLocationCatalog::class) ? app(WorldLocationCatalog::class) : null;
            $aliases = $catalog && $context['country'] ? $catalog->regionAliases($context['country'], $context['region']) : [$context['region']];
            $cityMatchesCatalog = $catalog && $context['country'] && $context['city']
                && in_array(mb_strtolower($context['city']), array_map('mb_strtolower', $catalog->cities($context['country'], $context['region'])), true);
            if (! $cityMatchesCatalog) {
                $query->where(function ($region) use ($aliases, $context) {
                    $region->whereIn('region', $aliases)->orWhereIn(DB::raw('LOWER(region)'), array_map('mb_strtolower', $aliases));
                    if (! empty($context['city'])) {
                        $region->orWhereNull('region')->orWhere('region', '');
                    }
                });
            }
        }
        if (! empty($context['city'])) {
            $query->whereRaw('LOWER(city) = ?', [mb_strtolower($context['city'])]);
        }
        if (! empty($context['location'])) {
            $term = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower($context['location'])).'%';
            $query->where(function ($area) use ($term) {
                foreach (['city', 'region', 'venue_name', 'venue_address'] as $field) {
                    $area->orWhereRaw('LOWER('.$field.') LIKE ?', [$term]);
                }
            });
        }
        if (($context['scope'] ?? '') !== 'gps' || ! empty($context['city']) || ! empty($context['region'])) {
            return;
        }
        $lat = $context['lat'];
        $lon = $context['lon'];
        $radius = $context['radius'];
        $dy = $radius / 111.195;
        $dx = min(180, $dy / max(.01, cos(deg2rad($lat))));
        $query->whereBetween('venue_latitude', [max(-90, $lat - $dy), min(90, $lat + $dy)])->whereNotNull('venue_longitude');
        if ($dx < 180) {
            $lo = $lon - $dx;
            $hi = $lon + $dx;
            $query->where(function ($area) use ($lo, $hi) {
                if ($lo < -180) {
                    $area->where('venue_longitude', '>=', $lo + 360)->orWhere('venue_longitude', '<=', $hi);
                } elseif ($hi > 180) {
                    $area->where('venue_longitude', '>=', $lo)->orWhere('venue_longitude', '<=', $hi - 360);
                } else {
                    $area->whereBetween('venue_longitude', [$lo, $hi]);
                }
            });
        }
    }

    public function forEvent(Event $event): array
    {
        return ['scope' => 'local', 'country' => $event->country_code, 'region' => $event->city ? null : $event->region, 'city' => $event->city,
            'location' => null, 'lat' => null, 'lon' => null, 'radius' => 75, 'empty' => ! $event->city && ! $event->region];
    }

    private function label(array $context): string
    {
        if ($context['scope'] === 'world') {
            return 'Worldwide · selected';
        }
        $countryName = $context['country'];
        if ($countryName && class_exists(WorldLocationCatalog::class)) {
            $countryName = collect(app(WorldLocationCatalog::class)->countries())->firstWhere('code', $countryName)['name'] ?? $countryName;
        }
        if ($context['scope'] === 'gps') {
            $area = ($context['city'] ?: ($context['region'] ?? null)) ? ($context['city'] ?: $context['region']).', '.$countryName : null;
            return match ($context['coordinate_source'] ?? 'device') {
                'area' => $area ? 'Near '.$area.' · selected area' : 'Near your selected area',
                'ip_approximate' => $area ? 'Near '.$area.' · approximate connection area' : 'Near your approximate connection area',
                default => $area ? 'Near '.$area.' · device location' : 'Near your device location',
            };
        }
        $parts = array_values(array_unique(array_filter([$context['city'], $context['region'], $countryName])));

        $suffix = $context['selected'] ? ' · selected' : ' · country estimate';

        return implode(', ', $parts).$suffix;
    }

    private function text(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
