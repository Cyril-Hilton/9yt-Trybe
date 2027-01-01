<?php

namespace App\Services\EventSources;

use DOMDocument;
use DOMXPath;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Corroborate a publisher's visible address against independent coordinates. */
class VerifiedVenueAddress
{
    private string $lastRejectionReason = 'unavailable';

    public function lastRejectionReason(): string
    {
        return $this->lastRejectionReason;
    }

    public function resolve(string $body, array $venue, string $page, float $deadline): ?array
    {
        $this->lastRejectionReason = 'unavailable';
        if ($deadline - microtime(true) < 3.0) {
            return $this->reject('deadline');
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $dom = new DOMDocument;
            if (! $dom->loadHTML('<?xml encoding="UTF-8">'.$body, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                return $this->reject('invalid_html');
            }
            $xpath = new DOMXPath($dom);
            $headings = [];
            foreach ($xpath->query('//title | //meta[translate(@property,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz")="og:site_name"]') as $node) {
                if ($node->nodeName === 'meta') {
                    array_unshift($headings, $node->getAttribute('content'));
                } else {
                    $headings[] = $node->textContent;
                }
            }
            $names = array_values(array_unique(array_filter(array_map([VerifiedVenueIdentity::class, 'name'],
                [$venue['name'], ...($venue['aliases'] ?? [])]))));
            // A venue can have a dedicated page on its operator's website,
            // whose site title names the operator rather than the room. Use
            // only an exact venue-name H1 here; the independently matching
            // street, number, postcode, city and coordinates below still
            // decide whether that heading attests the claimed place.
            foreach ($xpath->query('//h1') as $node) {
                $heading = trim((string) $node->textContent);
                if (in_array(VerifiedVenueIdentity::name($heading), $names, true)) {
                    $headings[] = $heading;
                }
            }
            $matchedName = null;
            $publisherName = null;
            foreach ($headings as $heading) {
                $candidate = VerifiedVenueIdentity::name($heading);
                $withoutPageLabel = preg_replace('/^(?:home|contact|kontakt|about|faq|faqs|impressum)\s*[-–|:]\s*/iu', '', trim($heading));
                foreach ([$venue['name'], ...($venue['aliases'] ?? [])] as $claimed) {
                    $name = VerifiedVenueIdentity::name((string) $claimed);
                    $theaterName = VerifiedVenueIdentity::theaterSpellingName((string) $claimed);
                    $theaterHeading = VerifiedVenueIdentity::theaterSpellingName($withoutPageLabel);
                    if ((mb_strlen($name) >= 6 && VerifiedVenueIdentity::name($withoutPageLabel) === $name)
                        || (mb_strlen($name) >= 8 && str_contains($candidate, $name))
                        // Only the complete theater/theatre spelling changes;
                        // the independent full address below is still required.
                        || (mb_strlen($theaterName) >= 8
                            && ($theaterName !== $name || $theaterHeading !== VerifiedVenueIdentity::name($withoutPageLabel))
                            && str_contains($theaterHeading, $theaterName))
                        || VerifiedVenueIdentity::reorderedNameMatches($withoutPageLabel, (string) $claimed)
                        || VerifiedVenueIdentity::distinctiveNameTokenMatches($withoutPageLabel, (string) $claimed)) {
                        $matchedName = $venue['name'];
                        $publisherName = $withoutPageLabel;
                        break 2;
                    }
                }
            }
            if ($matchedName === null) {
                return $this->reject('publisher_name');
            }
            foreach ($xpath->query('//script | //style | //noscript | //template') as $node) {
                $node->parentNode?->removeChild($node);
            }
            $pieces = [];
            foreach ($xpath->query('//body//text()') as $node) {
                $part = trim($node->textContent);
                if ($part !== '') {
                    $pieces[] = $part;
                }
            }
            // Adjacent block and <br> nodes have no separator in body.textContent.
            // Preserve their rendered word boundary for street/postcode checks.
            $text = $this->plain(implode(' ', $pieces));
            if ($text === '' || ! preg_match('/\d/u', $text)) {
                return $this->reject('visible_address');
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        $address = $this->reverse((float) $venue['latitude'], (float) $venue['longitude'], $deadline);
        if ($address === null || strtoupper((string) ($address['country_code'] ?? '')) !== $venue['country_code']
            || ! in_array($address['result_type'] ?? '', ['amenity', 'building', 'street'], true)
            || ! is_numeric($address['lat'] ?? null) || ! is_numeric($address['lon'] ?? null)
            || VerifiedVenueIdentity::distance((float) $venue['latitude'], (float) $venue['longitude'],
                (float) $address['lat'], (float) $address['lon']) > .5
            || (is_numeric($address['distance'] ?? null) && (float) $address['distance'] > 500)) {
            return $this->reject('independent_location');
        }
        $contactPath = (string) parse_url($page, PHP_URL_PATH);
        $contactPage = preg_match('~/(?:contact|contact-us|kontakt|kontakt-und-team|faq|faqs|faq-contact|faq-kontakt|kontakta-oss|contacto|contato|contatti|contactos|nous-contacter|contactez-nous|impressum|informations|location|directions|your-visit|find-us|finding-us|getting-here|how-to-find-us|visit-us|localizacao|como-chegar|endereco|ubicacion|como-llegar|acces|acesso|aanfahrt)/?$~iD', $contactPath) === 1;
        $forwardMatched = false;
        $reverseName = VerifiedVenueIdentity::name((string) ($address['name'] ?? ''));
        // Reverse geocoding can select a neighbouring business or an unnamed
        // street. Only on an official contact page, seek an independently
        // named venue at the candidate coordinates; the same visible address
        // proof below still applies. An empty or similar result never qualifies.
        if ($contactPage && ! in_array($reverseName, $names, true)) {
            $exact = $this->forwardExactVenue($venue, $names, $deadline);
            if ($exact !== null) {
                $address = $exact;
                $forwardMatched = true;
            }
        }
        // A named amenity can have a campus or plaza address without a street
        // number. In that case, accept only an exact independently mapped
        // venue name within 100 metres, and still require the publisher to
        // print the map's city and postcode together. A generic nearby street
        // or a merely similar name is insufficient for this shorter proof.
        $mapName = VerifiedVenueIdentity::name((string) ($address['name'] ?? ''));
        $compactNamedLocation = (trim((string) ($address['street'] ?? '')) === ''
                || trim((string) ($address['housenumber'] ?? '')) === '')
            && $mapName !== '' && mb_strlen($mapName) >= 8 && in_array($mapName, $names, true)
            && VerifiedVenueIdentity::distance((float) $venue['latitude'], (float) $venue['longitude'],
                (float) $address['lat'], (float) $address['lon']) <= .1
            && is_numeric($address['distance'] ?? null) && (float) $address['distance'] <= 100;
        if ((trim((string) ($address['street'] ?? '')) === '' || trim((string) ($address['housenumber'] ?? '')) === '')
            && ! $compactNamedLocation) {
            return $this->reject('street_or_number');
        }
        // A reverse geocoder sometimes identifies the exact named venue and
        // street address but supplies no postcode. On an official contact or
        // location page, the same visible street, number and city still form
        // a tight address proof. This never relaxes a conflicting postcode:
        // if the map supplies one, the original strict proof remains required.
        $mapNameMatches = $mapName !== '' && mb_strlen($mapName) >= 8 && in_array($mapName, $names, true);
        $closeNamedLocation = $mapNameMatches
            && VerifiedVenueIdentity::distance((float) $venue['latitude'], (float) $venue['longitude'],
                (float) $address['lat'], (float) $address['lon']) <= .1
            && is_numeric($address['distance'] ?? null) && (float) $address['distance'] <= 100;
        $postcodeMissingOnMap = trim((string) ($address['postcode'] ?? '')) === '';
        $contactWithoutPostcode = $contactPage && $closeNamedLocation && $postcodeMissingOnMap
            && ! $compactNamedLocation;
        $parts = [];
        $requiredFields = $compactNamedLocation ? ['postcode', 'city']
            : ($contactWithoutPostcode ? ['street', 'housenumber', 'city']
                : ['street', 'housenumber', 'postcode', 'city']);
        foreach ($requiredFields as $field) {
            $part = $this->plain((string) ($address[$field] ?? ''));
            if ($part === '') {
                return $this->reject('address_field_missing_'.$field);
            }
            $variants = [$part];
            // The exact street, building number, postcode and coordinates
            // remain mandatory. Allow the official German city name where the
            // independent Austrian reverse geocoder uses its English exonym.
            if ($field === 'city' && strtoupper((string) $address['country_code']) === 'AT'
                && strcasecmp($part, 'Vienna') === 0) {
                $variants[] = 'Wien';
            }
            // An independent map can spell a person-named street in full
            // while the venue prints its established surname-only form
            // ("Aleksandra Fredry" / "Fredry"). Keep the house number,
            // exact postcode, city, compact cluster and nearby coordinates
            // mandatory; generic street-type words never qualify.
            if ($field === 'street') {
                $variants = [...$variants, ...$this->streetAbbreviationVariants($part, $venue['country_code'])];
                $words = explode(' ', $part);
                $last = end($words);
                if (count($words) === 2 && mb_strlen($words[0]) >= 7 && mb_strlen($last) >= 6
                    && ! in_array($last, ['avenue', 'street', 'road', 'route', 'place', 'plaza', 'boulevard',
                        'drive', 'straat', 'strasse', 'avenida', 'square'], true)) {
                    $variants[] = $last;
                }
            }
            $occurrences = [];
            foreach ($variants as $variant) {
                preg_match_all('/(?<![\pL\pN])'.preg_quote($variant, '/').'(?![\pL\pN])/iu',
                    $text, $matches, PREG_OFFSET_CAPTURE);
                $occurrences = [...$occurrences, ...$matches[0]];
            }
            if ($occurrences === []) {
                return $this->reject('address_field_mismatch_'.$field);
            }
            $parts[$field] = array_map(fn ($match) => [$match[1], $match[1] + strlen($match[0])],
                array_slice($occurrences, 0, 80));
        }
        $addressCluster = false;
        foreach ($parts[$requiredFields[0]] as $anchor) {
            $cluster = [$anchor];
            $center = ($anchor[0] + $anchor[1]) / 2;
            foreach (array_slice($requiredFields, 1) as $field) {
                usort($parts[$field], fn ($a, $b) => abs(($a[0] + $a[1]) / 2 - $center)
                    <=> abs(($b[0] + $b[1]) / 2 - $center));
                $cluster[] = $parts[$field][0];
            }
            if (max(array_column($cluster, 1)) - min(array_column($cluster, 0)) <= 180) {
                $addressCluster = true;
                break;
            }
        }
        if (! $addressCluster) {
            return $this->reject('address_fields_scattered');
        }

        $acceptedNames = array_values(array_unique([...$names,
            VerifiedVenueIdentity::name($venue['name'].' '.$address['city']),
            VerifiedVenueIdentity::name((string) $publisherName)]));

        return ['names' => $acceptedNames, 'name' => $matchedName, 'country_code' => $venue['country_code'],
            'country_names' => array_values(array_unique(array_filter(array_map([VerifiedVenueIdentity::class, 'name'],
                [$venue['country_code'], $venue['country_name']])))),
            'city' => (string) $address['city'], 'latitude' => (float) $venue['latitude'],
            'longitude' => (float) $venue['longitude'], 'document_url' => $page,
            'document_sha256' => hash('sha256', $body),
            'verified_address' => ['street' => (string) ($address['street'] ?? ''),
                'housenumber' => (string) ($address['housenumber'] ?? ''),
                'postcode' => (string) ($address['postcode'] ?? ''),
                'state_code' => (string) ($address['state_code'] ?? '')],
            'address_provider' => $forwardMatched ? 'geoapify-forward-exact-v1'
                : ($contactWithoutPostcode ? 'geoapify-reverse-contact-v1' : 'geoapify-reverse-v1')];
    }

    /** Match only standard whole-word street abbreviations, never a fuzzy address. */
    private function streetAbbreviationVariants(string $street, string $countryCode): array
    {
        $words = explode(' ', $street);
        if (count($words) < 2) {
            return [];
        }
        $directions = ['north' => 'n', 'south' => 's', 'east' => 'e', 'west' => 'w'];
        $types = ['street' => 'st', 'avenue' => 'ave', 'road' => 'rd', 'boulevard' => 'blvd',
            'drive' => 'dr', 'lane' => 'ln', 'place' => 'pl', 'parkway' => 'pkwy'];
        $directions += array_flip($directions);
        $types += array_flip($types);
        $first = $directions[$words[0]] ?? null;
        $lastIndex = count($words) - 1;
        $last = $types[$words[$lastIndex]] ?? null;
        $variants = [];
        if ($first !== null) {
            $copy = $words;
            $copy[0] = $first;
            $variants[] = implode(' ', $copy);
        }
        if ($last !== null) {
            $copy = $words;
            $copy[$lastIndex] = $last;
            $variants[] = implode(' ', $copy);
        }
        if ($first !== null && $last !== null) {
            $copy = $words;
            $copy[0] = $first;
            $copy[$lastIndex] = $last;
            $variants[] = implode(' ', $copy);
        }

        // Portuguese publishers commonly shorten Avenida and Doutor in a
        // printed street address. Expand only these whole address tokens for
        // PT/BR; the independent house number, postcode, city and coordinates
        // still have to match in the same compact address cluster.
        if (in_array(strtoupper($countryCode), ['PT', 'BR'], true)) {
            $forms = [
                'avenida' => 'av', 'av' => 'avenida',
                'doutor' => 'dr', 'dr' => 'doutor',
            ];
            $candidates = [$words];
            $changes = 0;
            foreach ($words as $index => $word) {
                if (! isset($forms[$word]) || $changes >= 2) {
                    continue;
                }
                $expanded = $candidates;
                foreach ($candidates as $candidate) {
                    $candidate[$index] = $forms[$word];
                    $expanded[] = $candidate;
                }
                $candidates = array_slice($expanded, 0, 4);
                $changes++;
            }
            foreach (array_slice($candidates, 1, 3) as $candidate) {
                $variants[] = implode(' ', $candidate);
            }
        }

        return array_values(array_unique($variants));
    }

    private function reject(string $reason): null
    {
        $this->lastRejectionReason = $reason;

        return null;
    }

    /** Use one bounded lookup only after reverse geocoding named another place. */
    private function forwardExactVenue(array $venue, array $names, float $deadline): ?array
    {
        if ($deadline - microtime(true) < 4.0) {
            return null;
        }
        $key = config('services.geoapify.key');
        if (! is_string($key) || $key === '') {
            return null;
        }
        $cacheKey = 'events:verified-venue-forward:v1:'.hash('sha256',
            VerifiedVenueIdentity::name((string) $venue['name']).sprintf('%.5f,%.5f', $venue['latitude'], $venue['longitude']));
        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            $results = $cached;
        } else {
            $allowed = Cache::lock('places:geoapify:budget-lock', 10)->block(2, function (): bool {
                $day = gmdate('Y-m-d');
                $allKey = 'places:geoapify:budget:'.$day;
                $addressKey = 'events:geoapify-address:budget:'.$day;
                $forwardKey = 'events:geoapify-forward:budget:'.$day;
                if ((int) Cache::get($allKey, 0) >= 1800 || (int) Cache::get($addressKey, 0) >= 400
                    || (int) Cache::get($forwardKey, 0) >= 80) {
                    return false;
                }
                foreach ([$allKey, $addressKey, $forwardKey] as $budgetKey) {
                    Cache::put($budgetKey, (int) Cache::get($budgetKey, 0) + 1, now()->addDays(2));
                }

                return true;
            });
            if (! $allowed || $deadline - microtime(true) < 2.0) {
                return null;
            }
            $json = Http::withHeaders(['x-api-key' => $key])->connectTimeout(2)
                ->timeout(min(5.0, $deadline - microtime(true)))
                ->get('https://api.geoapify.com/v1/geocode/search', [
                    'text' => trim((string) $venue['name'].' '.(string) ($venue['country_name'] ?? '')),
                    'bias' => sprintf('proximity:%.6f,%.6f', $venue['longitude'], $venue['latitude']),
                    'limit' => 5, 'format' => 'json',
                ])->throw()->json();
            $results = array_slice((array) ($json['results'] ?? []), 0, 5);
            Cache::put($cacheKey, $results, now()->addDays(30));
        }
        foreach ($results as $result) {
            if (! is_array($result) || ! is_numeric($result['lat'] ?? null)
                || ! is_numeric($result['lon'] ?? null) || ! in_array($result['result_type'] ?? '', ['amenity', 'building'], true)
                || strtoupper((string) ($result['country_code'] ?? '')) !== strtoupper((string) $venue['country_code'])
                || ! in_array(VerifiedVenueIdentity::name((string) ($result['name'] ?? '')), $names, true)
                || VerifiedVenueIdentity::distance((float) $venue['latitude'], (float) $venue['longitude'],
                    (float) $result['lat'], (float) $result['lon']) > .1) {
                continue;
            }
            // The forward endpoint need not include a distance field; compute
            // it from the independent coordinate used above.
            $result['distance'] = VerifiedVenueIdentity::distance((float) $venue['latitude'],
                (float) $venue['longitude'], (float) $result['lat'], (float) $result['lon']) * 1000;

            return $result;
        }

        return null;
    }

    private function reverse(float $lat, float $lon, float $deadline): ?array
    {
        if (! is_finite($lat) || ! is_finite($lon) || abs($lat) > 90 || abs($lon) > 180) {
            return null;
        }
        $cacheKey = 'events:verified-venue-address:v1:'.hash('sha256', sprintf('%.5f,%.5f', $lat, $lon));
        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }
        $key = config('services.geoapify.key');
        if (! is_string($key) || $key === '') {
            return null;
        }
        $allowed = Cache::lock('places:geoapify:budget-lock', 10)->block(2, function (): bool {
            $day = gmdate('Y-m-d');
            $allKey = 'places:geoapify:budget:'.$day;
            $addressKey = 'events:geoapify-address:budget:'.$day;
            $all = (int) Cache::get($allKey, 0);
            $addresses = (int) Cache::get($addressKey, 0);
            // Discovery can examine up to 500 official hosts a day. Keep a
            // separate reserve for visitor maps and other Geoapify uses,
            // while the shared 1,800-credit guard remains the final limit.
            if ($all >= 1800 || $addresses >= 400) {
                return false;
            }
            Cache::put($allKey, $all + 1, now()->addDays(2));
            Cache::put($addressKey, $addresses + 1, now()->addDays(2));

            return true;
        });
        if (! $allowed || $deadline - microtime(true) < 2.0) {
            return null;
        }
        $json = Http::withHeaders(['x-api-key' => $key])->connectTimeout(2)
            ->timeout(min(5.0, $deadline - microtime(true)))
            ->get('https://api.geoapify.com/v1/geocode/reverse',
                ['lat' => $lat, 'lon' => $lon, 'limit' => 1, 'format' => 'json'])->throw()->json();
        $result = $json['results'][0] ?? null;
        if (! is_array($result)) {
            throw new RuntimeException('The venue address could not be independently resolved.');
        }
        Cache::put($cacheKey, $result, now()->addDays(30));

        return $result;
    }

    private function plain(string $value): string
    {
        $value = mb_strtolower(html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        // Match Latin accents in independent address data without folding
        // unrelated non-Latin scripts or requiring the intl extension.
        $value = strtr($value, [
            'á'=>'a', 'à'=>'a', 'â'=>'a', 'ä'=>'a', 'ã'=>'a', 'å'=>'a', 'ą'=>'a',
            'ć'=>'c', 'č'=>'c', 'ç'=>'c', 'ď'=>'d', 'đ'=>'d',
            'é'=>'e', 'è'=>'e', 'ê'=>'e', 'ë'=>'e', 'ę'=>'e', 'ě'=>'e',
            'í'=>'i', 'ì'=>'i', 'î'=>'i', 'ï'=>'i', 'ł'=>'l', 'ń'=>'n', 'ň'=>'n', 'ñ'=>'n',
            'ó'=>'o', 'ò'=>'o', 'ô'=>'o', 'ö'=>'o', 'õ'=>'o', 'ő'=>'o', 'ø'=>'o',
            'ř'=>'r', 'ś'=>'s', 'š'=>'s', 'ş'=>'s', 'ť'=>'t', 'ț'=>'t',
            'ú'=>'u', 'ù'=>'u', 'û'=>'u', 'ü'=>'u', 'ű'=>'u', 'ů'=>'u',
            'ý'=>'y', 'ÿ'=>'y', 'ž'=>'z', 'ź'=>'z', 'ż'=>'z',
        ]);
        $value = preg_replace('/[^\pL\pN]+/u', ' ', $value) ?? '';

        return trim(preg_replace('/\s+/u', ' ', $value) ?? '');
    }
}
