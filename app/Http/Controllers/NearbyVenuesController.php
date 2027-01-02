<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Client\Pool;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;

class NearbyVenuesController extends Controller
{
    private $provider;
    private $mapsEnabled;
    private $apiKey;
    private $legacyApiKey;

    public function __construct()
    {
        $this->middleware('throttle:30,1')->only('searchNearby');
        $this->legacyApiKey = config('services.google.maps_api_key');
        $this->apiKey = config('services.google.places_server_key') ?: $this->legacyApiKey;
        $this->provider = config('services.maps.provider', 'osm');
        $this->mapsEnabled = config('services.maps.enabled', true);
    }

    /**
     * Search nearby venues by category
     */
    public function searchNearby(Request $request)
    {
        // Nearby discovery must never make the page wait on a third-party map API.
        // A short request budget plus cached/fallback results keeps this feature usable
        // even when Overpass or Google Places is under load.
        set_time_limit(25);

        if (!$this->mapsEnabled) {
            return response()->json([
                'places' => [],
                'total_results' => 0,
                'error' => 'Map functionality is currently disabled.',
            ]);
        }

        if ($this->provider === 'google' && !$this->apiKey) {
            // Auto-fallback to OSM when Google key is missing
            $this->provider = 'osm';
        }

        $validated = $request->validate([
            'lat' => 'required|numeric|between:-90,90',
            'lng' => 'required|numeric|between:-180,180',
            'category' => 'required|in:all,bar,club,restaurant,lounge,arcade,hotel,lodging',
            'radius' => 'nullable|integer|min:100|max:50000',
        ]);

        if ($this->provider === 'geoapify') {
            return response()->json($this->photoFirstNearby($validated))->header('Cache-Control', 'private, no-store');
        }

        $cacheKey = sprintf(
            'nearby:lunar:v3:%s:%s:%s:%s',
            round($validated['lat'], 3),
            round($validated['lng'], 3),
            $validated['category'],
            $validated['radius'] ?? 15000
        );

        $cached = $this->provider === 'google' ? null : Cache::get($cacheKey);
        if ($cached) {
            return response()
                ->json($cached)
                ->header('Cache-Control', 'public, max-age=900, stale-while-revalidate=3600');
        }

        if ($this->provider === 'google') {
            $response = $this->fetchFromGooglePlacesNew($validated);
            $newPayload = $response->getData(true);
            // Existing keys may only have the legacy Places API enabled.
            if (($newPayload['status'] ?? '') === 'REQUEST_DENIED') $response = $this->fetchFromGooglePlaces($validated);
            $payload = $response->getData(true);

            if ($this->shouldFallbackToOsm($payload)) {
                $fallbackResponse = $this->fetchFromOSM($validated);
                $fallbackPayload = $fallbackResponse->getData(true);
                $fallbackPayload['fallback_from'] = 'google';
                $response = response()->json($fallbackPayload);
            }
        } else {
            $response = $this->fetchFromOSM($validated);
        }

        $payload = $response->getData(true);
        // Keep a usable result (including a fallback) warm for the browser and server.
        if (($payload['provider'] ?? '') === 'osm' && !empty($payload['places'])) Cache::put($cacheKey, $payload, now()->addMinutes(15));

        return $response->header('Cache-Control', ($payload['provider'] ?? '') === 'google' ? 'private, no-store' : 'public, max-age=900');
    }

    /** A shared cooldown prevents a failed photo provider being hammered by visitors. */
    private function photoFirstNearby(array $params): array
    {
        $photoAvailable = app(\App\Services\GooglePlacesBudget::class)->available('photo');
        $photoRetryAt = (int) Cache::get('places:google:retry-after:v1', 0);
        $primaryKey = 'places:google:new:retry-after:v1';
        $secondaryKey = 'places:google:legacy:retry-after:v1';
        $primaryRetryAt = (int) Cache::get($primaryKey, 0);
        $secondaryRetryAt = (int) Cache::get($secondaryKey, 0);
        if ($photoAvailable && $this->apiKey && time() >= $photoRetryAt &&
            (time() >= $primaryRetryAt || ($this->legacyApiKey && time() >= $secondaryRetryAt))) {
            $lock = Cache::lock('places:google:recovery-probe:v1', 20);
            if ($lock->get()) {
                try {
                    $result = ['places' => [], 'status' => 'UNAVAILABLE'];
                    $primaryFailed = time() < $primaryRetryAt;
                    if (!$primaryFailed) {
                        $result = $this->fetchFromGooglePlacesNew($params)->getData(true);
                        $primaryFailed = empty($result['places']) && !in_array($result['status'] ?? '', ['OK', 'ZERO_RESULTS'], true);
                        if ($primaryFailed) Cache::put($primaryKey, time() + 300, 300);
                        else Cache::forget($primaryKey);
                    }
                    // The second, separately authorized key is used only when the
                    // primary provider fails. An empty but valid result is not an outage.
                    if ($primaryFailed && $this->legacyApiKey && time() >= $secondaryRetryAt) {
                        $result = $this->fetchFromGooglePlaces($params)->getData(true);
                        if (empty($result['places']) && !in_array($result['status'] ?? '', ['OK', 'ZERO_RESULTS'], true))
                            Cache::put($secondaryKey, time() + 300, 300);
                        else Cache::forget($secondaryKey);
                    }
                    if (!empty($result['places'])) {
                        Cache::forget('places:google:retry-after:v1');
                        return $result;
                    }
                } finally {
                    $lock->release();
                }
            }
        }
        $fallback = app(\App\Services\GeoapifyPlaces::class)->nearby($params);
        $fallback['places'] = app(\App\Services\PlaceDiscoveryRanking::class)->rank($fallback['places'] ?? []);
        $fallback['fallback_from'] = 'google';
        $nextGoogleAttempt = max($photoRetryAt, $this->legacyApiKey
            ? min($primaryRetryAt, $secondaryRetryAt) : $primaryRetryAt);
        $fallback['photo_provider_retry_after'] = $photoAvailable
            ? max(30, $nextGoogleAttempt - time()) : 3600;
        return $fallback;
    }

    /**
     * Fetch from OpenStreetMap using Overpass API
     */
    private function fetchFromOSM($params)
    {
        $userLat = $params['lat'];
        $userLng = $params['lng'];
        $radiusMeters = $params['radius'] ?? 15000;

        // Map categories to OSM tags
        $tagConfigs = $this->getOSMTagConfigs($params['category']);

        // List of Overpass API servers for redundancy
        $overpassServers = [
            'https://overpass-api.de/api/interpreter',
            'https://overpass.kumi.systems/api/interpreter',
        ];

        $allPlaces = [];
        $lastException = null;

        // Try servers until one works
        foreach ($overpassServers as $overpassUrl) {
            try {
                // Build Overpass QL query
                $query = "[out:json][timeout:4];\n(\n";
                foreach ($tagConfigs as $config) {
                    $tagValue = $config['value'];
                    $tagName = $config['name'];
                    $query .= "  node[\"{$tagName}\"=\"{$tagValue}\"](around:{$radiusMeters}, {$userLat}, {$userLng});\n";
                    $query .= "  way[\"{$tagName}\"=\"{$tagValue}\"](around:{$radiusMeters}, {$userLat}, {$userLng});\n";
                    $query .= "  relation[\"{$tagName}\"=\"{$tagValue}\"](around:{$radiusMeters}, {$userLat}, {$userLng});\n";
                }
                $query .= ");\nout center;";

                $response = Http::connectTimeout(2)
                    ->timeout(4)
                    ->when(app()->environment('local'), fn($h) => $h->withoutVerifying())
                    ->asForm()
                    ->post($overpassUrl, ['data' => $query]);

                if ($response->failed()) {
                    continue; // Try next server
                }

                $data = $response->json();
                $elements = $data['elements'] ?? [];

                foreach ($elements as $element) {
                    $lat = $element['lat'] ?? ($element['center']['lat'] ?? null);
                    $lon = $element['lon'] ?? ($element['center']['lon'] ?? null);

                    if ($lat === null || $lon === null) continue;

                    $distance = $this->calculateDistance($userLat, $userLng, $lat, $lon);
                    $tags = $element['tags'] ?? [];
                    if ($distance * 1000 > $radiusMeters) continue;
                    
                    // Construct address from tags
                    $addressParts = [];
                    if (isset($tags['addr:street'])) {
                        $street = $tags['addr:street'];
                        if (isset($tags['addr:housenumber'])) {
                            $street .= ' ' . $tags['addr:housenumber'];
                        }
                        $addressParts[] = $street;
                    }
                    
                    if (isset($tags['addr:suburb'])) $addressParts[] = $tags['addr:suburb'];
                    if (isset($tags['addr:neighbourhood'])) $addressParts[] = $tags['addr:neighbourhood'];
                    if (isset($tags['addr:city'])) $addressParts[] = $tags['addr:city'];
                    if (isset($tags['addr:postcode'])) $addressParts[] = $tags['addr:postcode'];
                    
                    $address = implode(', ', $addressParts);
                    if (empty($address)) {
                        // Better fallback for address
                        $address = ($tags['amenity'] ?? $tags['tourism'] ?? $tags['leisure'] ?? $params['category']) . ' near ' . round($lat, 4) . ', ' . round($lon, 4);
                    }

                    $venueName = $tags['name'] ?? 'Unnamed ' . ucfirst($params['category']);

                    $allPlaces[] = [
                        'id' => $element['type'] . '/' . $element['id'],
                        'name' => $venueName,
                        'address' => $address,
                        'latitude' => $lat,
                        'longitude' => $lon,
                        'rating' => isset($tags['rating']) ? (float)$tags['rating'] : null,
                        'user_ratings_total' => 0,
                        'price_level' => null,
                        'phone' => $tags['phone'] ?? ($tags['contact:phone'] ?? null),
                        'maps_url' => "https://www.google.com/maps/search/?api=1&query=" . urlencode($venueName . " @ " . $lat . "," . $lon),
                        'photo_reference' => null,
                        'photo_url' => null,
                        'photo_is_placeholder' => true,
                        'distance_km' => round($distance, 2),
                        'is_open_now' => null,
                        'category' => $params['category'] === 'all' ? match ($tags['amenity'] ?? '') { 'nightclub' => 'club', 'bar', 'pub' => 'bar', 'restaurant', 'cafe' => 'restaurant', default => 'arcade' } : $params['category'],
                    ];
                }

                $sortedPlaces = app(\App\Services\PlaceDiscoveryRanking::class)->rank(array_values($allPlaces));

                return response()->json([
                    'places' => $sortedPlaces,
                    'total_results' => count($sortedPlaces),
                'provider' => 'osm',
                'cached' => false,
                ]);

            } catch (\Exception $e) {
                $lastException = $e;
                continue; // Try next server
            }
        }

        // if we get here, all servers failed
        \Log::error('OSM/Overpass Error (All servers failed): ' . ($lastException ? $lastException->getMessage() : 'Unknown error'));
        
        // Return fallback venues so the UI is not empty
        $fallbackVenues = []; // Never present static sample venues as nearby results.
        
        return response()->json([
            'places' => $fallbackVenues,
            'total_results' => count($fallbackVenues),
            'provider' => 'unavailable',
            'error' => 'Nearby discovery is temporarily unavailable. Please retry.',
            'cached' => false,
        ]);
    }

    /** Resolve a user-selected city/neighbourhood, without assuming it is GPS. */
    public function resolveLocation(Request $request)
    {
        $validated = $request->validate(['q' => 'required|string|min:2|max:100']);
        if ($this->provider === 'geoapify') {
            try {
                return response()->json(app(\App\Services\GeoapifyPlaces::class)->resolve($validated['q']))
                    ->header('Cache-Control', 'private, no-store');
            } catch (\Throwable $e) {
                // The free geocoder can time out or reach its shared daily cap.
                // Reuse the existing bounded Google Places allowance only then.
            }
        }
        if (!$this->apiKey) return response()->json(['error' => 'Location search is unavailable. Use your device location.'], 503);
        $fallbackKey = 'places:resolve-google:v1:'.hash('sha256', mb_strtolower(trim($validated['q'])));
        if (is_array($cached = Cache::get($fallbackKey))) {
            return response()->json($cached)->header('Cache-Control', 'private, no-store');
        }
        foreach (array_unique(array_filter([$this->apiKey, $this->legacyApiKey])) as $key) {
            if (! app(\App\Services\GooglePlacesBudget::class)->reserve('rated_nearby')) break;
            try {
                $response = Http::connectTimeout(2)->timeout(5)->withHeaders([
                    'X-Goog-Api-Key' => $key,
                    'X-Goog-FieldMask' => 'places.displayName,places.formattedAddress,places.location',
                ])->post('https://places.googleapis.com/v1/places:searchText', [
                    'textQuery' => $validated['q'], 'languageCode' => 'en', 'maxResultCount' => 1,
                ]);
                $place = $response->successful() ? $response->json('places.0') : null;
                if (! isset($place['location']['latitude'], $place['location']['longitude'])) continue;
                $resolved = [
                    'label' => $place['displayName']['text'] ?? $validated['q'],
                    'address' => $place['formattedAddress'] ?? '',
                    'latitude' => $place['location']['latitude'], 'longitude' => $place['location']['longitude'],
                ];
                Cache::put($fallbackKey, $resolved, now()->addDays(7));
                return response()->json($resolved)->header('Cache-Control', 'private, no-store');
            } catch (\Throwable $e) {
                // Try the separately configured legacy key when available.
            }
        }
        return response()->json(['error' => 'Location search is temporarily unavailable. Try a city and country again shortly.'], 503);
    }

    private function fetchFromGooglePlacesNew(array $params)
    {
        if (!app(\App\Services\GooglePlacesBudget::class)->available('photo') || !app(\App\Services\GooglePlacesBudget::class)->reserve('rated_nearby')) return response()->json(['places'=>[], 'provider'=>'google', 'status'=>'OVER_QUERY_LIMIT']);
        $types = match ($params['category']) {
            'bar' => ['bar', 'pub'],
            'club' => ['night_club'],
            'lounge' => ['bar', 'wine_bar'],
            'restaurant' => ['restaurant', 'cafe'],
            'arcade' => ['amusement_center', 'bowling_alley', 'movie_theater', 'tourist_attraction'],
            'hotel' => ['hotel'],
            'lodging' => ['guest_house', 'bed_and_breakfast'],
            default => ['bar', 'night_club', 'restaurant', 'amusement_center', 'tourist_attraction', 'hotel', 'guest_house'],
        };
        try {
            $response = Http::connectTimeout(2)->timeout(5)->withHeaders([
                'X-Goog-Api-Key' => $this->apiKey,
                'X-Goog-FieldMask' => 'places.id,places.displayName,places.formattedAddress,places.location,places.types,places.googleMapsUri,places.photos,places.attributions,places.businessStatus,places.rating,places.userRatingCount',
            ])->post('https://places.googleapis.com/v1/places:searchNearby', [
                'includedTypes' => $types,
                'maxResultCount' => 20,
                // Discover established venues inside the chosen radius, then rank locally by proximity and quality.
                'rankPreference' => 'POPULARITY',
                'languageCode' => 'en',
                'locationRestriction' => ['circle' => [
                    'center' => ['latitude' => (float) $params['lat'], 'longitude' => (float) $params['lng']],
                    'radius' => (float) ($params['radius'] ?? 15000),
                ]],
            ]);
            if (!$response->successful()) {
                return response()->json(['places' => [], 'total_results' => 0, 'provider' => 'google', 'status' => 'REQUEST_DENIED', 'error_message' => 'Google Places is unavailable or not enabled for this key.']);
            }
            $places = [];
            foreach ($response->json('places', []) as $place) {
                if (($place['businessStatus'] ?? '') === 'CLOSED_PERMANENTLY') continue;
                $lat = $place['location']['latitude'] ?? null;
                $lng = $place['location']['longitude'] ?? null;
                if ($lat === null || $lng === null) continue;
                $distance = $this->calculateDistance($params['lat'], $params['lng'], $lat, $lng);
                if ($distance * 1000 > ($params['radius'] ?? 15000)) continue;
                $photo = $place['photos'][0] ?? null;
                $photoToken = $photo ? 'new_' . rtrim(strtr(base64_encode($photo['name']), '+/', '-_'), '=') : null;
                $category = $params['category'];
                if ($category === 'all') {
                    $placeTypes = $place['types'] ?? [];
                    $category = in_array('night_club', $placeTypes) ? 'club' : (in_array('bar', $placeTypes) ? 'bar' : (in_array('hotel', $placeTypes) ? 'hotel' : (in_array('guest_house', $placeTypes) || in_array('bed_and_breakfast', $placeTypes) ? 'lodging' : (in_array('restaurant', $placeTypes) ? 'restaurant' : 'arcade'))));
                }
                $places[] = [
                    'id' => $place['id'], 'name' => $place['displayName']['text'] ?? 'Venue',
                    'address' => $place['formattedAddress'] ?? '',
                    'latitude' => $lat, 'longitude' => $lng, 'distance_km' => round($distance, 2),
                    'category' => $category, 'rating' => $place['rating'] ?? null, 'user_ratings_total' => $place['userRatingCount'] ?? 0, 'is_open_now' => $place['currentOpeningHours']['openNow'] ?? null,
                    'maps_url' => $place['googleMapsUri'] ?? ('https://www.google.com/maps/search/?api=1&query=' . urlencode($place['displayName']['text'] ?? 'Venue') . '&query_place_id=' . urlencode($place['id'])),
                    'photo_url' => $photoToken ? url('/api/venue-photo/' . $photoToken) : null,
                    'photo_is_placeholder' => !$photo,
                    'photo_attributions' => $photo['authorAttributions'] ?? [],
                    'attributions' => $place['attributions'] ?? [],
                ];
            }
            $places = app(\App\Services\PlaceDiscoveryRanking::class)->rank($places);
            return response()->json(['places' => $places, 'total_results' => count($places), 'provider' => 'google', 'api_version' => 'new', 'status' => count($places) ? 'OK' : 'ZERO_RESULTS']);
        } catch (\Throwable $e) {
            return response()->json(['places' => [], 'total_results' => 0, 'provider' => 'google', 'status' => 'UNAVAILABLE', 'error_message' => 'Google Places did not respond in time.']);
        }
    }

    private function fetchFromGooglePlaces($params)
    {
        if (!$this->legacyApiKey || !app(\App\Services\GooglePlacesBudget::class)->available('photo')) return response()->json(['places'=>[], 'provider'=>'google', 'status'=>'UNAVAILABLE']);
        $configs = $this->getSearchConfigs($params['category']);
        $allPlaces = [];
        $photoReferences = [];
        $lastStatus = 'UNAVAILABLE';
        $lastErrorMessage = 'Google Places did not return a usable response.';

        $url = 'https://maps.googleapis.com/maps/api/place/nearbysearch/json';
        $requests = array_map(function (array $config) use ($params) {
            $query = [
                'location' => "{$params['lat']},{$params['lng']}",
                'rankby' => 'distance',
                'language' => 'en',
                'key' => $this->legacyApiKey,
            ];

            if (isset($config['type'])) $query['type'] = $config['type'];
            if (isset($config['keyword'])) $query['keyword'] = $config['keyword'];

            return $query;
        }, $configs);

        $requests = array_values(array_filter($requests, fn() => app(\App\Services\GooglePlacesBudget::class)->reserve('legacy')));
        if (!$requests) return response()->json(['places'=>[], 'provider'=>'google', 'status'=>'OVER_QUERY_LIMIT']);
        try {
            // Categories may have several useful Google searches. Run them concurrently
            // so a broader result set does not multiply the time the user waits.
            $responses = Http::pool(function (Pool $pool) use ($requests, $url) {
                return array_map(function (array $query) use ($pool, $url) {
                    $request = $pool->connectTimeout(1)->timeout(3);
                    if (app()->environment('local')) {
                        $request = $request->withoutVerifying();
                    }

                    return $request->get($url, $query);
                }, $requests);
            });

            foreach ($responses as $response) {
                if (!$response instanceof \Illuminate\Http\Client\Response) {
                    continue;
                }
                
                if ($response->successful()) {
                    $payload = $response->json();
                    $status = $payload['status'] ?? null;
                    $lastStatus = $status ?? $lastStatus;
                    $lastErrorMessage = $payload['error_message'] ?? (($status === 'OK' || $status === 'ZERO_RESULTS') ? null : $lastErrorMessage);

                    if (!empty($status) && $status !== 'OK' && $status !== 'ZERO_RESULTS') {
                        continue;
                    }

                    $results = $payload['results'] ?? [];
                    
                    foreach ($results as $place) {
                        if (!isset($allPlaces[$place['place_id']])) {
                            $distance = $this->calculateDistance(
                                $params['lat'], 
                                $params['lng'], 
                                $place['geometry']['location']['lat'], 
                                $place['geometry']['location']['lng']
                            );

                            if ($distance * 1000 > ($params['radius'] ?? 15000) || ($place['business_status'] ?? '') === 'CLOSED_PERMANENTLY') continue;

                            $allPlaces[$place['place_id']] = [
                                'id' => $place['place_id'],
                                'name' => $place['name'],
                                'address' => $place['vicinity'] ?? '',
                                'latitude' => $place['geometry']['location']['lat'],
                                'longitude' => $place['geometry']['location']['lng'],
                                'rating' => $place['rating'] ?? null,
                                'user_ratings_total' => $place['user_ratings_total'] ?? 0,
                                'price_level' => $place['price_level'] ?? null,
                                'photo_reference' => $place['photos'][0]['photo_reference'] ?? null,
                                'photo_url' => isset($place['photos'][0]['photo_reference']) ? url('/api/venue-photo/' . $place['photos'][0]['photo_reference']) : null,
                                'photo_attributions' => $place['photos'][0]['html_attributions'] ?? [],
                                'photo_is_placeholder' => empty($place['photos']),
                                'distance_km' => round($distance, 2),
                                'is_open_now' => $place['opening_hours']['open_now'] ?? null,
                                'category' => $params['category'],
                                'maps_url' => "https://www.google.com/maps/search/?api=1&query=".urlencode($place['name'])."&query_place_id=".$place['place_id']
                            ];
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            \Log::warning('Google Places Error: ' . $e->getMessage());
            $lastErrorMessage = 'Places provider unavailable.';
        }

        $sortedPlaces = app(\App\Services\PlaceDiscoveryRanking::class)->rank(array_values($allPlaces));

        return response()->json([
            'places' => $sortedPlaces,
            'total_results' => count($sortedPlaces),
            'provider' => 'google',
            'api_version' => 'legacy',
            'status' => $lastStatus,
            'error_message' => $lastErrorMessage,
        ]);
    }

    private function shouldFallbackToOsm(array $payload): bool
    {
        $total = (int) ($payload['total_results'] ?? 0);
        if ($total > 0) {
            return false;
        }

        $status = strtoupper((string) ($payload['status'] ?? ''));
        $errorMessage = (string) ($payload['error_message'] ?? '');

        if ($this->isBillingDisabled($errorMessage)) {
            return true;
        }

        if (in_array($status, ['REQUEST_DENIED', 'OVER_QUERY_LIMIT', 'INVALID_REQUEST'], true)) {
            return true;
        }

        if ($status === 'ZERO_RESULTS') {
            return true;
        }

        return $errorMessage !== '' || $status === 'UNAVAILABLE';
    }

    private function getOSMTagConfigs($category)
    {
        return match($category) {
            'all' => [
                ['name' => 'amenity', 'value' => 'nightclub'], ['name' => 'amenity', 'value' => 'bar'],
                ['name' => 'amenity', 'value' => 'pub'], ['name' => 'amenity', 'value' => 'restaurant'],
                ['name' => 'leisure', 'value' => 'amusement_arcade'], ['name' => 'tourism', 'value' => 'attraction'],
            ],
            'bar' => [
                ['name' => 'amenity', 'value' => 'bar'],
                ['name' => 'amenity', 'value' => 'pub'],
            ],
            'club' => [
                ['name' => 'amenity', 'value' => 'nightclub']
            ],
            'restaurant' => [
                ['name' => 'amenity', 'value' => 'restaurant'],
                ['name' => 'amenity', 'value' => 'cafe']
            ],
            'lounge' => [
                ['name' => 'amenity', 'value' => 'bar'],
                ['name' => 'amenity', 'value' => 'pub']
            ],
            'arcade' => [
                ['name' => 'leisure', 'value' => 'amusement_arcade']
            ],
            'hotel' => [
                ['name' => 'tourism', 'value' => 'hotel']
            ],
            'lodging' => [
                ['name' => 'tourism', 'value' => 'guest_house'],
                ['name' => 'tourism', 'value' => 'hostel'],
                ['name' => 'tourism', 'value' => 'apartment']
            ],
            default => [
                ['name' => 'amenity', 'value' => 'restaurant']
            ]
        };
    }

    /**
     * Get search configurations for comprehensive results
     * Each category can have multiple search strategies
     * Using multiple types and keywords to maximize location discovery
     */
    private function getSearchConfigs($category)
    {
        return match($category) {
        'all' => [['type' => 'night_club'], ['type' => 'bar'], ['type' => 'restaurant'], ['keyword' => 'arcade']],
        'bar' => [
            ['type' => 'bar'],
            ['keyword' => 'pub'],
        ],
        'club' => [
            ['type' => 'night_club'],
            ['type' => 'bar', 'keyword' => 'nightclub'],
            ['keyword' => 'dance club'],
        ],
        'restaurant' => [
            ['type' => 'restaurant'],
            ['type' => 'cafe'],
            ['keyword' => 'food'],
        ],
        'lounge' => [
            ['type' => 'bar', 'keyword' => 'lounge'],
            ['keyword' => 'cocktail lounge'],
        ],
        'arcade' => [
            ['type' => 'amusement_center'],
            ['keyword' => 'arcade games'],
        ],
        'hotel' => [
            ['type' => 'lodging', 'keyword' => 'hotel'],
        ],
        'lodging' => [
            ['type' => 'lodging'],
            ['keyword' => 'airbnb'],
            ['keyword' => 'guest house'],
        ],
        default => [
            ['type' => 'restaurant']
        ]
        };
    }

    /**
     * Calculate distance between two coordinates using Haversine formula
     * Returns distance in kilometers
     */
    private function calculateDistance($lat1, $lon1, $lat2, $lon2)
    {
        $earthRadius = 6371; // Earth's radius in kilometers

        $latDiff = deg2rad($lat2 - $lat1);
        $lonDiff = deg2rad($lon2 - $lon1);

        $a = sin($latDiff / 2) * sin($latDiff / 2) +
             cos(deg2rad($lat1)) * cos(deg2rad($lat2)) *
             sin($lonDiff / 2) * sin($lonDiff / 2);

        $c = 2 * atan2(sqrt($a), sqrt(1 - $a));

        return $earthRadius * $c;
    }

    /**
     * Get photo URL from reference (Legacy API)
     */
    public function getPhoto($photoReference)
    {
        if (!$this->apiKey) abort(404);
        $new = str_starts_with($photoReference, 'new_');
        $name = $new ? base64_decode(strtr(substr($photoReference, 4), '-_', '+/'), true) : null;
        if ($new ? (!$name || !preg_match('~^places/[A-Za-z0-9_-]+/photos/[A-Za-z0-9_-]+$~', $name)) : !preg_match('/^[A-Za-z0-9_-]{10,2048}$/', $photoReference)) abort(404);
        if (!app(\App\Services\GooglePlacesBudget::class)->reserve('photo')) {
            Cache::put('places:google:retry-after:v1', time()+300, 300);
            abort(429);
        }
        try {
            $response = $new
                ? Http::connectTimeout(2)->timeout(5)->withHeaders(['X-Goog-Api-Key'=>$this->apiKey])->get('https://places.googleapis.com/v1/'.$name.'/media', ['maxWidthPx'=>800])
                : Http::connectTimeout(2)->timeout(5)->get('https://maps.googleapis.com/maps/api/place/photo', ['maxwidth'=>800,'photo_reference'=>$photoReference,'key'=>$this->legacyApiKey]);
            if ($response->successful() && str_starts_with($response->header('Content-Type') ?? '', 'image/')) {
                return response($response->body())->header('Content-Type', $response->header('Content-Type'))->header('Cache-Control','private, no-store');
            }
            if ($response->status() !== 404) Cache::put('places:google:retry-after:v1', time()+300, 300);
        } catch (\Throwable $e) {
            Cache::put('places:google:retry-after:v1', time()+300, 300);
        }
        abort(404);
    }

    /** A location-accurate, clearly labelled map when a licensed venue photo is unavailable. */
    public function getMapPreview(Request $request)
    {
        $point = $request->validate(['lat' => 'required|numeric|between:-90,90', 'lng' => 'required|numeric|between:-180,180']);
        $lat = round((float) $point['lat'], 5);
        $lng = round((float) $point['lng'], 5);
        $directory = storage_path('app/private/venue-map-previews');
        $path = $directory.'/'.hash('sha256', $lat.','.$lng.',v1').'.jpg';
        if (!is_file($path)) {
            $lock = Cache::lock('venue-map-preview:'.hash('sha256', $path), 15);
            if (!$lock->block(2)) abort(503);
            try {
                if (!is_file($path)) {
                    $key = config('services.geoapify.key');
                    if (!$key) abort(503);
                    // A failed static-map provider must not make every visible card
                    // wait for the same network timeout on a slow connection.
                    if ((int) Cache::get('places:geoapify:static-retry-after', 0) > time()) abort(503);
                    $allowed = Cache::lock('places:geoapify:budget-lock', 10)->block(2, function () {
                        $day = 'places:geoapify:map-budget:'.gmdate('Y-m-d');
                        $used = (int) Cache::get($day, 0);
                        if ($used >= 200) return false;
                        Cache::put($day, $used + 1, now()->addDays(2));
                        return true;
                    });
                    if (!$allowed) abort(429);
                    try {
                        $response = Http::connectTimeout(2)->timeout(5)->get('https://maps.geoapify.com/v1/staticmap', [
                            'style' => 'osm-carto', 'width' => 600, 'height' => 360,
                            'center' => 'lonlat:'.$lng.','.$lat, 'zoom' => 16, 'apiKey' => $key,
                        ]);
                    } catch (\Illuminate\Http\Client\ConnectionException $e) {
                        Cache::put('places:geoapify:static-retry-after', time() + 60, 60);
                        abort(503, 'Map preview provider temporarily unavailable.');
                    }
                    if (!$response->successful() || !str_starts_with((string) $response->header('Content-Type'), 'image/jpeg')
                        || strlen($response->body()) > 500000) {
                        Cache::put('places:geoapify:static-retry-after', time() + 60, 60);
                        abort(503, 'Map preview provider temporarily unavailable.');
                    }
                    if (!is_dir($directory)) mkdir($directory, 0700, true);
                    $temp = tempnam($directory, 'map-');
                    if (!$temp || file_put_contents($temp, $response->body()) === false) abort(503);
                    chmod($temp, 0600);
                    rename($temp, $path);
                }
            } finally {
                $lock->release();
            }
        }
        return response()->file($path, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'public, max-age=604800',
            'X-Content-Type-Options' => 'nosniff']);
    }

    /** An approximate city for visitors whose device location is unavailable. */
    public function getLocationFromIP(Request $request)
    {
        $ip = $request->ip();
        if (! $ip || ! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return response()->json(['error' => 'Approximate location unavailable. Choose a city.'], 503)->header('Cache-Control', 'private, no-store');
        }
        $key = 'approximate-city:'.hash_hmac('sha256', $ip, (string) config('app.key'));
        $cached = Cache::get($key);
        if (is_array($cached)) return response()->json($cached)->header('Cache-Control', 'private, no-store');
        if (Cache::get('approximate-city:provider-pause')) {
            return response()->json(['error' => 'Approximate location is temporarily unavailable. Choose a city.'], 503)->header('Cache-Control', 'private, no-store');
        }

        // Leave headroom under the provider's free daily request allowance.
        $budgetKey = 'approximate-city:requests:'.gmdate('Y-m-d');
        Cache::add($budgetKey, 0, now()->addDays(2));
        if (Cache::increment($budgetKey) > 700) {
            return response()->json(['error' => 'Approximate location is temporarily unavailable. Choose a city.'], 503)->header('Cache-Control', 'private, no-store');
        }
        try {
            $response = Http::timeout(4)->get('https://ipwho.is/'.$ip);
            $data = $response->successful() ? $response->json() : null;
        } catch (\Throwable $exception) {
            $data = null;
        }
        $latitude = is_array($data) ? filter_var($data['latitude'] ?? null, FILTER_VALIDATE_FLOAT) : false;
        $longitude = is_array($data) ? filter_var($data['longitude'] ?? null, FILTER_VALIDATE_FLOAT) : false;
        if (! is_array($data) || ($data['success'] ?? false) !== true
            || ! is_string($data['city'] ?? null) || trim($data['city']) === ''
            || ! is_string($data['country'] ?? null) || trim($data['country']) === ''
            || ! preg_match('/^[A-Z]{2}$/', (string) ($data['country_code'] ?? ''))
            || $latitude === false || $longitude === false
            || $latitude < -90 || $latitude > 90 || $longitude < -180 || $longitude > 180) {
            Cache::put('approximate-city:provider-pause', true, now()->addMinutes(3));
            return response()->json(['error' => 'Approximate location is temporarily unavailable. Choose a city.'], 503)->header('Cache-Control', 'private, no-store');
        }
        $place = [
            'latitude' => (float) $latitude,
            'longitude' => (float) $longitude,
            'city' => trim($data['city']),
            'country' => trim($data['country']),
            'country_code' => $data['country_code'],
            'source' => 'ip_approximate',
        ];
        Cache::put($key, $place, now()->addHours(24));
        return response()->json($place)->header('Cache-Control', 'private, no-store');
    }

    private function isBillingDisabled(string $errorMessage): bool
    {
        $message = strtolower($errorMessage);

        if (!str_contains($message, 'billing')) {
            return false;
        }

        return str_contains($message, 'not been enabled')
            || str_contains($message, 'billing account')
            || str_contains($message, 'billing must be enabled')
            || str_contains($message, 'activate billing')
            || str_contains($message, 'enable billing');
    }

    private function getCategoryPlaceholderImage($category, $seed = null): string
    {
        $placeholders = [
            'club' => [
                'https://images.unsplash.com/photo-1566737236500-c8ac43014a67?w=800&q=80',
                'https://images.unsplash.com/photo-1570872626485-d8ffea69f463?w=800&q=80',
                'https://images.unsplash.com/photo-1545128485-c400e7702796?w=800&q=80',
                'https://images.unsplash.com/photo-1571266028243-e4733b0f0bb1?w=800&q=80',
                'https://images.unsplash.com/photo-1470225620780-dba8ba36b745?w=800&q=80',
            ],
            'restaurant' => [
                'https://images.unsplash.com/photo-1517248135467-4c7edcad34c4?w=800&q=80',
                'https://images.unsplash.com/photo-1552566626-52f8b828add9?w=800&q=80',
                'https://images.unsplash.com/photo-1555396273-367ea4eb4db5?w=800&q=80',
                'https://images.unsplash.com/photo-1514315384763-ba401779410f?w=800&q=80',
                'https://images.unsplash.com/photo-1559339352-11d035aa65de?w=800&q=80',
                'https://images.unsplash.com/photo-1467003909585-2f8a72700288?w=800&q=80',
            ],
            'lounge' => [
                'https://images.unsplash.com/photo-1572116469696-31de0f17cc34?w=800&q=80',
                'https://images.unsplash.com/photo-1574096079513-d8259312b785?w=800&q=80',
                'https://images.unsplash.com/photo-1560624052-449f5ddf0c31?w=800&q=80',
                'https://images.unsplash.com/photo-1597075095400-b31046162232?w=800&q=80',
            ],
            'arcade' => [
                'https://images.unsplash.com/photo-1511512578047-dfb367046420?w=800&q=80',
                'https://images.unsplash.com/photo-1511884642898-4c92249e20b6?w=800&q=80',
                'https://images.unsplash.com/photo-1550745165-9bc0b252726f?w=800&q=80',
                'https://images.unsplash.com/photo-1627850604058-52e40de1b8ed?w=800&q=80',
            ],
            'hotel' => [
                'https://images.unsplash.com/photo-1566073771259-6a8506099945?w=800&q=80',
                'https://images.unsplash.com/photo-1542314831-068cd1dbfeeb?w=800&q=80',
                'https://images.unsplash.com/photo-1571896349842-33c89424de2d?w=800&q=80',
                'https://images.unsplash.com/photo-1564501049412-61c2a3083791?w=800&q=80',
            ],
            'lodging' => [
                'https://images.unsplash.com/photo-1522708323590-d24dbb6b0267?w=800&q=80',
                'https://images.unsplash.com/photo-1502672260266-1c1ef2d93688?w=800&q=80',
                'https://images.unsplash.com/photo-1493809842364-78817add7ffb?w=800&q=80',
                'https://images.unsplash.com/photo-1560185007-cde436f6a4d0?w=800&q=80',
            ],
            'default' => [
                'https://images.unsplash.com/photo-1501281668745-f7f57925c3b4?w=800&q=80',
                'https://images.unsplash.com/photo-1533174072545-7a4b6ad7a6c3?w=800&q=80',
                'https://images.unsplash.com/photo-1514525253344-a812ca920d0f?w=800&q=80',
            ]
        ];

        $images = $placeholders[$category] ?? $placeholders['default'];
        
        // Use seed to consistently pick the same image for the same venue
        if ($seed !== null) {
            // Simple hash of the seed to an index
            $index = abs(crc32($seed)) % count($images);
            return $images[$index];
        }

        return $images[0];
    }

    /**
     * Get fallback venues for demo/offline purposes
     */
    private function getFallbackVenues($category)
    {
        // Default hardcoded venues for Accra (Top Locations)
        $venues = [
            [
                'id' => 'fallback_1',
                'name' => 'Twist Night Club',
                'address' => 'Labone, Accra, Ghana',
                'latitude' => 5.5760,
                'longitude' => -0.1683,
                'rating' => 4.5,
                'user_ratings_total' => 350,
                'price_level' => 3,
                'distance_km' => 2.5,
                'is_open_now' => true,
                'category' => 'club',
                'maps_url' => 'https://maps.google.com/?q=Twist+Night+Club+Accra',
                'photo_reference' => null,
                'photo_url' => $this->getCategoryPlaceholderImage('club', 'twist'),
            ],
            [
                'id' => 'fallback_2',
                'name' => 'Sandbox Beach Club',
                'address' => 'Labadi, Accra',
                'latitude' => 5.5647,
                'longitude' => -0.1624,
                'rating' => 4.4,
                'user_ratings_total' => 520,
                'price_level' => 4,
                'distance_km' => 3.1,
                'is_open_now' => true,
                'category' => 'club',
                'maps_url' => 'https://maps.google.com/?q=Sandbox+Beach+Club',
                'photo_reference' => null,
                'photo_url' => $this->getCategoryPlaceholderImage('club', 'sandbox'),
            ],
            [
                'id' => 'fallback_9',
                'name' => 'Bloom Bar',
                'address' => 'Oxford Street, Osu, Accra',
                'latitude' => 5.5583,
                'longitude' => -0.1818,
                'rating' => 4.6,
                'user_ratings_total' => 1200,
                'price_level' => 3,
                'distance_km' => 0.5,
                'is_open_now' => true,
                'category' => 'club',
                'maps_url' => 'https://maps.google.com/?q=Bloom+Bar+Accra',
                'photo_reference' => null,
                'photo_url' => $this->getCategoryPlaceholderImage('club', 'bloom'),
            ],
            [
                'id' => 'fallback_10',
                'name' => 'Front/Back',
                'address' => 'Osu, Accra',
                'latitude' => 5.5562,
                'longitude' => -0.1834,
                'rating' => 4.7,
                'user_ratings_total' => 280,
                'price_level' => 4,
                'distance_km' => 0.6,
                'is_open_now' => true,
                'category' => 'club',
                'maps_url' => 'https://maps.google.com/?q=Front+Back+Accra',
                'photo_reference' => null,
                'photo_url' => $this->getCategoryPlaceholderImage('club', 'frontback'),
            ],
            [
                'id' => 'fallback_11',
                'name' => 'Carbon Night Club',
                'address' => 'Airport Residential Area, Accra',
                'latitude' => 5.6015,
                'longitude' => -0.1822,
                'rating' => 4.4,
                'user_ratings_total' => 150,
                'price_level' => 5,
                'distance_km' => 1.4,
                'is_open_now' => true,
                'category' => 'club',
                'maps_url' => 'https://maps.google.com/?q=Carbon+Night+Club+Accra',
                'photo_reference' => null,
                'photo_url' => $this->getCategoryPlaceholderImage('club', 'carbon'),
            ],
            [
                'id' => 'fallback_12',
                'name' => 'Ace Tantra Night Club',
                'address' => 'Oxford Street, Osu, Accra',
                'latitude' => 5.5570,
                'longitude' => -0.1820,
                'rating' => 4.3,
                'user_ratings_total' => 410,
                'price_level' => 4,
                'distance_km' => 0.4,
                'is_open_now' => true,
                'category' => 'club',
                'maps_url' => 'https://maps.google.com/?q=Ace+Tantra+Accra',
                'photo_reference' => null,
                'photo_url' => $this->getCategoryPlaceholderImage('club', 'ace'),
            ],
            [
                'id' => 'fallback_13',
                'name' => 'The Alley',
                'address' => 'North Labone, Accra',
                'latitude' => 5.5720,
                'longitude' => -0.1710,
                'rating' => 4.5,
                'user_ratings_total' => 180,
                'price_level' => 3,
                'distance_km' => 2.2,
                'is_open_now' => true,
                'category' => 'lounge',
                'maps_url' => 'https://maps.google.com/?q=The+Alley+Accra',
                'photo_reference' => null,
                'photo_url' => $this->getCategoryPlaceholderImage('lounge', 'alley'),
            ],
            [
                'id' => 'fallback_3',
                'name' => 'Santoku',
                'address' => 'Villaggio Vista, North Airport Rd, Accra',
                'latitude' => 5.6025,
                'longitude' => -0.1837,
                'rating' => 4.7,
                'user_ratings_total' => 120,
                'price_level' => 4,
                'distance_km' => 1.5,
                'is_open_now' => true,
                'category' => 'restaurant',
                'maps_url' => 'https://maps.google.com/?q=Santoku+Accra',
                'photo_reference' => null,
                'photo_url' => $this->getCategoryPlaceholderImage('restaurant', 'santoku'),
            ],
            [
                'id' => 'fallback_4',
                'name' => 'Skybar 25',
                'address' => 'Alto Tower, Villaggio Vista, Accra',
                'latitude' => 5.6025,
                'longitude' => -0.1837,
                'rating' => 4.6,
                'user_ratings_total' => 210,
                'price_level' => 4,
                'distance_km' => 1.5,
                'is_open_now' => true,
                'category' => 'lounge',
                'maps_url' => 'https://maps.google.com/?q=Skybar+25+Accra',
                'photo_reference' => null,
                'photo_url' => $this->getCategoryPlaceholderImage('lounge', 'skybar'),
            ],
             [
                'id' => 'fallback_5',
                'name' => 'Kempinski Hotel Gold Coast City',
                'address' => 'Gamel Abdul Nasser Ave, Accra',
                'latitude' => 5.5517,
                'longitude' => -0.1923,
                'rating' => 4.8,
                'user_ratings_total' => 850,
                'price_level' => 5,
                'distance_km' => 4.2,
                'is_open_now' => true,
                'category' => 'hotel',
                'maps_url' => 'https://maps.google.com/?q=Kempinski+Accra',
                'photo_reference' => null,
                'photo_url' => $this->getCategoryPlaceholderImage('hotel', 'kempinski'),
            ],
            [
                'id' => 'fallback_6',
                'name' => 'Potbelly Shack',
                'address' => 'East Legon, Accra',
                'latitude' => 5.6356,
                'longitude' => -0.1601,
                'rating' => 4.2,
                'user_ratings_total' => 300,
                'price_level' => 2,
                'distance_km' => 1.8,
                'is_open_now' => true,
                'category' => 'restaurant',
                'maps_url' => 'https://maps.google.com/?q=Potbelly+Shack+Accra',
                'photo_reference' => null,
                'photo_url' => $this->getCategoryPlaceholderImage('restaurant', 'potbelly'),
            ],
            [
                 'id' => 'fallback_7',
                'name' => 'Game It Up',
                'address' => 'Accra Mall, Accra',
                'latitude' => 5.6200,
                'longitude' => -0.1700,
                'rating' => 4.3,
                'user_ratings_total' => 150,
                'price_level' => 2,
                'distance_km' => 2.0,
                'is_open_now' => true,
                'category' => 'arcade',
                'maps_url' => 'https://maps.google.com/?q=Accra+Mall',
                'photo_reference' => null,
                'photo_url' => $this->getCategoryPlaceholderImage('arcade', 'gameitup'),
            ],
            [
                'id' => 'fallback_8',
                'name' => 'The Apartment',
                'address' => 'Osu, Accra',
                'latitude' => 5.5500,
                'longitude' => -0.1800,
                'rating' => 4.1,
                'user_ratings_total' => 90,
                'price_level' => 3,
                'distance_km' => 3.5,
                'is_open_now' => true,
                'category' => 'lodging',
                'maps_url' => 'https://maps.google.com/?q=The+Apartment+Accra',
                'photo_reference' => null,
                'photo_url' => $this->getCategoryPlaceholderImage('lodging', 'apartment'),
            ]
        ];

        // Filter: match category exactly
        $filtered = array_filter($venues, function($v) use ($category) {
            return $v['category'] === $category;
        });

        // If no items match, return nothing (UI has empty state)
        return array_values($filtered);
    }
}
