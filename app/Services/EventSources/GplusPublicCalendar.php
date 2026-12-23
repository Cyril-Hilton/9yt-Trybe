<?php

namespace App\Services\EventSources;

use Carbon\CarbonImmutable;
use InvalidArgumentException;
use RuntimeException;

/** Only the official site's anonymous, public event projection; never customer collections. */
class GplusPublicCalendar
{
    public const ENDPOINT = 'https://firestore.googleapis.com/v1/projects/gplus-admin/databases/(default)/documents:runQuery';

    public function accepts(string $url): bool
    {
        return in_array($url, ['https://tickets.gplusnightclub.com/', 'https://gplusnightclub.com/'], true);
    }

    public function query(): array
    {
        return ['structuredQuery' => [
            'select' => ['fields' => array_map(fn ($field) => ['fieldPath' => $field], [
                'title', 'slug', 'description', 'date', 'time', 'startTime', 'eventTime', 'venue', 'location', 'address',
                'flyerUrl', 'imageUrl', 'visibility', 'hidden', 'cancelled', 'canceled', 'isSecurityCanary', 'status', 'ticketing.enabled',
            ])],
            'from' => [['collectionId' => 'events']],
            'where' => ['compositeFilter' => ['op' => 'AND', 'filters' => [
                ['fieldFilter' => ['field' => ['fieldPath' => 'visibility'], 'op' => 'EQUAL', 'value' => ['stringValue' => 'Public']]],
                ['fieldFilter' => ['field' => ['fieldPath' => 'date'], 'op' => 'GREATER_THAN_OR_EQUAL', 'value' => ['timestampValue' => now()->toIso8601String()]]],
            ]]],
            'orderBy' => [['field' => ['fieldPath' => 'date'], 'direction' => 'ASCENDING']],
            'limit' => 25,
        ]];
    }

    public function parse(string $body, array $defaults): array
    {
        if (($defaults['country_code'] ?? '') !== 'GH' || ($defaults['timezone'] ?? '') !== 'Africa/Accra' || ($defaults['city'] ?? '') !== 'Accra') {
            throw new InvalidArgumentException('The G+ adapter requires its verified Accra, Ghana source context.');
        }
        $documents = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        if (! is_array($documents) || ! array_is_list($documents) || count($documents) > 25) {
            throw new RuntimeException('G+ public event response exceeds its bounded projection.');
        }
        $events = [];
        foreach ($documents as $entry) {
            $document = $entry['document'] ?? null;
            if (! is_array($document) || ! str_starts_with($document['name'] ?? '', 'projects/gplus-admin/databases/(default)/documents/events/')) {
                continue;
            }
            $id = basename($document['name']);
            $fields = [];
            foreach ($document['fields'] ?? [] as $key => $value) {
                $fields[$key] = is_array($value) ? $this->value($value) : null;
            }
            if (($fields['visibility'] ?? '') !== 'Public' || ($fields['hidden'] ?? false) || ($fields['cancelled'] ?? false) || ($fields['canceled'] ?? false)
                || ($fields['isSecurityCanary'] ?? false) || preg_match('/^(security_canary_|synthetic_canary_)/i', $id)
                || in_array(strtolower((string) ($fields['status'] ?? '')), ['draft', 'hidden', 'cancelled', 'canceled', 'deleted', 'archived'], true)) {
                continue;
            }
            $title = $fields['title'] ?? null;
            $slug = $fields['slug'] ?? null;
            if (! is_string($title) || trim($title) === '' || preg_match('/^coming[\s_-]*soon$/i', trim($title)) || ! is_string($slug) || ! preg_match('/^[a-z0-9][a-z0-9-]{0,180}$/D', $slug)) {
                continue;
            }
            $venue = $fields['venue'] ?? $fields['location'] ?? null;
            if (! is_string($venue) || ! preg_match('/G\+\s*Night\s*club.*Accra/i', $venue)) {
                continue;
            }
            if (! is_string($fields['date'] ?? null) || ! preg_match('/^\d{4}-\d{2}-\d{2}T/', $fields['date'])) {
                continue;
            }
            try {
                $timestamp = new \DateTimeImmutable($fields['date']);
                $errors = \DateTimeImmutable::getLastErrors();
                if ($errors !== false && ($errors['warning_count'] || $errors['error_count'])) {
                    continue;
                }
                $date = CarbonImmutable::instance($timestamp)->setTimezone('Africa/Accra')->startOfDay();
            } catch (\Throwable) {
                continue;
            }
            if ($date->lt(now()->startOfDay()) || $date->gt(AnnouncedEventHorizon::limit())) {
                continue;
            }
            // The official frontend formats date and time separately. A date's 23:00 is not an announced event time.
            $time = $fields['time'] ?? $fields['startTime'] ?? $fields['eventTime'] ?? null;
            $knownTime = is_string($time) && preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/D', $time, $match);
            $start = $knownTime ? $date->setTime((int) $match[1], (int) $match[2])->toIso8601String() : $date->toDateString();
            $description = is_string($fields['description'] ?? null) ? trim(strip_tags($fields['description'])) : null;
            $events[] = ['id' => 'gplus-'.$id, 'source_url' => 'https://gplusnightclub.com/e/'.$slug, 'title' => $title,
                'summary' => $description ? mb_substr($description, 0, 500) : null, 'overview' => $description,
                'start_date' => $start, 'end_date' => $date->toDateString(), 'end_time_to_be_confirmed' => true,
                'time_to_be_confirmed' => ! $knownTime, 'timezone' => 'Africa/Accra', 'location_type' => 'venue',
                'venue_name' => 'G+ Nightclub', 'venue_address' => $venue, 'country_code' => 'GH', 'city' => 'Accra',
                'artwork_url' => is_string($fields['flyerUrl'] ?? null) ? $fields['flyerUrl'] : ($fields['imageUrl'] ?? null),
                'external_ticket_url' => ($fields['ticketing']['enabled'] ?? false) === true ? 'https://tickets.gplusnightclub.com/event/'.$id : null];
        }

        return $events;
    }

    private function value(array $value): mixed
    {
        if (isset($value['stringValue'])) {
            return $value['stringValue'];
        }
        if (isset($value['timestampValue'])) {
            return $value['timestampValue'];
        }
        if (array_key_exists('booleanValue', $value)) {
            return $value['booleanValue'];
        }
        if (isset($value['mapValue']['fields'])) {
            $map = [];
            foreach ($value['mapValue']['fields'] as $key => $child) {
                $map[$key] = $this->value($child);
            }

            return $map;
        }

        return null;
    }
}
