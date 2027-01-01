<?php

namespace App\Services\EventSources;

use InvalidArgumentException;
use Illuminate\Support\Str;

class VerifiedVenueIdentity
{
    public static function name(string $name): string
    {
        return preg_replace('/[^\pL\pN]+/u', '', mb_strtolower(html_entity_decode(strip_tags($name), ENT_QUOTES | ENT_HTML5, 'UTF-8'))) ?? '';
    }

    /** Compare complete names despite a publisher's missing accent. */
    public static function foldedName(string $name): string
    {
        return self::name(Str::ascii($name));
    }

    /** Treat the complete theater/theatre spelling as the same venue name. */
    public static function theaterSpellingName(string $name): string
    {
        return str_replace('theatre', 'theater', self::name($name));
    }

    /** Accept a publisher's reordered full venue name, but never a generic partial token match. */
    public static function reorderedNameMatches(string $publisherName, string $claimedName): bool
    {
        $words = static function (string $value): array {
            preg_match_all('/[\pL\pN]+/u', mb_strtolower(html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8')), $matches);
            $tokens = $matches[0] ?? [];
            sort($tokens, SORT_STRING);

            return $tokens;
        };
        $publisher = $words($publisherName);
        $claim = $words($claimedName);

        return count($claim) >= 3 && count($publisher) === count($claim)
            && count(array_filter($claim, static fn ($token) => mb_strlen($token) >= 4)) >= 2
            && $publisher === $claim;
    }

    /** A shortened public name is useful only with an independently matched full street address. */
    public static function distinctiveNameTokenMatches(string $publisherName, string $claimedName): bool
    {
        $tokens = static function (string $value): array {
            preg_match_all('/[\pL\pN]+/u', mb_strtolower(html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8')), $matches);

            return array_values(array_filter($matches[0] ?? [], static fn ($token) => mb_strlen($token) >= 7
                && ! in_array($token, ['theatre', 'theater', 'cinema', 'concert', 'festival', 'cultural', 'stadium', 'gallery', 'college', 'university', 'community', 'national', 'central', 'downtown', 'performing', 'entertainment'], true)));
        };

        return array_intersect($tokens($publisherName), $tokens($claimedName)) !== [];
    }

    public static function distance(float $latA, float $lonA, float $latB, float $lonB): float
    {
        $a = sin(deg2rad($latB - $latA) / 2) ** 2 + cos(deg2rad($latA)) * cos(deg2rad($latB)) * sin(deg2rad($lonB - $lonA) / 2) ** 2;

        return 6371 * 2 * asin(min(1, sqrt($a)));
    }

    /** Bind future feed rows to the venue identity attested by the discovery worker. */
    public function bind(array $row, array $source): array
    {
        $identity = $source['verified_venue_identity'] ?? null;
        if (! is_array($identity)) {
            return $row;
        }
        $venueName = is_string($row['venue_name'] ?? null) ? self::name($row['venue_name']) : '';
        $verifiedNames = array_values(array_filter((array) ($identity['names'] ?? []), 'is_string'));
        // A publisher can spell the exact same hall "theater" on one page
        // and "theatre" on another. Compare the complete normalized name;
        // a shared token or an approximate name is still insufficient.
        $nameMatched = in_array($venueName, $verifiedNames, true)
            || ($venueName !== '' && in_array(self::theaterSpellingName($venueName),
                array_map([self::class, 'theaterSpellingName'], $verifiedNames), true))
            || ($venueName !== '' && in_array(self::foldedName($row['venue_name']),
                array_map([self::class, 'foldedName'], $verifiedNames), true));
        if (($row['location_type'] ?? 'venue') !== 'venue' || ! is_string($row['venue_name'] ?? null)
            || ! $nameMatched) {
            throw new InvalidArgumentException('Discovered calendar announcement does not identify the verified venue.');
        }
        if (! empty($row['country_code']) && strtoupper($row['country_code']) !== $identity['country_code']) {
            throw new InvalidArgumentException('Announced country conflicts with the verified venue identity.');
        }
        if (is_string($row['announced_country'] ?? null) && trim($row['announced_country']) !== ''
            && ! in_array(self::name($row['announced_country']), $identity['country_names'] ?? [self::name($identity['country_code'])], true)) {
            throw new InvalidArgumentException('The structured country name conflicts with the verified venue identity.');
        }
        if (is_numeric($row['venue_latitude'] ?? null) && is_numeric($row['venue_longitude'] ?? null)
            && self::distance((float) $row['venue_latitude'], (float) $row['venue_longitude'], $identity['latitude'], $identity['longitude']) > 2) {
            throw new InvalidArgumentException('Announced venue coordinates conflict with its verified identity.');
        }
        $row['country_code'] = $identity['country_code'];
        $row['city'] = $row['city'] ?? $identity['city'] ?? null;
        $row['venue_latitude'] = $row['venue_latitude'] ?? $identity['latitude'];
        $row['venue_longitude'] = $row['venue_longitude'] ?? $identity['longitude'];
        $row['online_link'] = null; // A physical Place.url is its website, not an online meeting.
        // JSON-LD Event.url may point at a ticket vendor; provenance is the actual fetched calendar.
        if (! is_string($row['source_url'] ?? null) || ! in_array(strtolower((string) parse_url($row['source_url'], PHP_URL_HOST)), $source['allowed_hosts'] ?? [], true)) {
            $row['source_url'] = $source['url'];
        }
        // A stated timestamp offset is factual; never guess an IANA zone from a country.
        if (($source['announced_offsets'] ?? false) && is_string($row['start_date'] ?? null)
            && preg_match('/(Z|[+-]\d{2}:\d{2})$/D', $row['start_date'], $match)) {
            $timezone = $row['timezone'] ?? 'UTC';
            if ($timezone === 'UTC' || ! in_array($timezone, \DateTimeZone::listIdentifiers(), true)) {
                if (is_string($row['end_date'] ?? null) && preg_match('/(Z|[+-]\d{2}:\d{2})$/D', $row['end_date'], $end)
                    && str_replace('Z', '+00:00', $end[1]) !== str_replace('Z', '+00:00', $match[1])) {
                    throw new InvalidArgumentException('An announcement spanning an offset change requires its explicit IANA timezone.');
                }
                $row['timezone'] = in_array($match[1], ['Z', '+00:00', '-00:00'], true) ? 'UTC' : $match[1];
            }
        }

        return $row;
    }
}
