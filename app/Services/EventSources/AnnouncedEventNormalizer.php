<?php

namespace App\Services\EventSources;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

class AnnouncedEventNormalizer
{
    public function __construct(private SourceUrlPolicy $urls) {}

    public function normalize(array $row, array $source): array
    {
        $row = app(VerifiedVenueIdentity::class)->bind($row, $source);
        $id = $this->text($row['id'] ?? null, 191, true);
        $title = $this->text($row['title'] ?? null, 191, true);
        $sourceUrl = $this->urls->validate((string) ($row['source_url'] ?? ''), $source['allowed_hosts'] ?? []);
        $timezone = $row['timezone'] ?? 'UTC';
        $announcedOffset = ($source['announced_offsets'] ?? false) && empty($row['recurrence']) && is_string($timezone)
            && preg_match('/^[+-](?:0\d|1[0-3]):[0-5]\d$|^[+-]14:00$/D', $timezone);
        if (! is_string($timezone) || (! in_array($timezone, DateTimeZone::listIdentifiers(), true) && ! $announcedOffset)) {
            throw new InvalidArgumentException('An IANA timezone is required.');
        }
        $dateOnly = is_string($row['start_date'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $row['start_date']);
        if ($dateOnly) {
            $start = $this->calendarDate($row['start_date'], $timezone)->startOfDay()->utc();
            $end = $this->calendarDate($row['end_date'] ?? null, $timezone)->endOfDay()->utc();
        } else {
            $start = $this->date($row['start_date'] ?? null);
            $end = ($row['end_time_to_be_confirmed'] ?? false) === true
                && is_string($row['end_date'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $row['end_date'])
                ? $this->calendarDate($row['end_date'], $timezone)->endOfDay()->utc()
                : $this->date($row['end_date'] ?? null);
        }
        if ($end->lte($start)) {
            throw new InvalidArgumentException('An explicitly announced end time after the start time is required.');
        }
        $locationType = $row['location_type'] ?? 'venue';
        if (! in_array($locationType, ['venue', 'online', 'tba'], true)) {
            throw new InvalidArgumentException('Unsupported event location type.');
        }
        $latitude = $this->coordinate($row['venue_latitude'] ?? null, 90);
        $longitude = $this->coordinate($row['venue_longitude'] ?? null, 180);
        if (($latitude === null) !== ($longitude === null)) {
            throw new InvalidArgumentException('Venue latitude and longitude must be announced together.');
        }
        $ticket = $this->optionalUrl($row['external_ticket_url'] ?? null, $source['ticket_hosts'] ?? [], 500);
        // An editor can verify an exact replacement booking URL on an
        // organizer's own site. Keep the override keyed to the source's
        // stable event ID so no other feed entry gains that booking link.
        $reviewedTickets = $source['reviewed_ticket_urls'] ?? [];
        if (isset($reviewedTickets[$id])) {
            $ticket = $this->optionalUrl($reviewedTickets[$id], $source['reviewed_ticket_hosts'] ?? [], 500);
        }
        $artwork = $this->optionalUrl($row['artwork_url'] ?? null, $source['artwork_hosts'] ?? [], 2048);
        // Some official sites store their posters in a shared object-storage
        // host. A verified host alone would trust every other publisher's
        // bucket, so signed sources can restrict that host to their own path.
        if ($artwork !== null) {
            $artworkHost = strtolower((string) parse_url($artwork, PHP_URL_HOST));
            $restrictions = $source['artwork_host_path_prefixes'] ?? [];
            $prefix = is_array($restrictions) ? ($restrictions[$artworkHost] ?? null) : null;
            if (is_array($restrictions) && array_key_exists($artworkHost, $restrictions)) {
                $prefixes = is_array($prefix) ? $prefix : [$prefix];
                $path = (string) parse_url($artwork, PHP_URL_PATH);
                if (! collect($prefixes)->contains(static fn ($candidate) => is_string($candidate)
                    && $candidate !== '' && str_starts_with($path, $candidate))) {
                    throw new InvalidArgumentException('Event artwork is outside the verified publisher path.');
                }
            }
        }
        $artwork = EventArtwork::isSpecific($artwork) ? $artwork : null;
        $online = $this->optionalUrl($row['online_link'] ?? null, array_merge($source['allowed_hosts'] ?? [], $source['ticket_hosts'] ?? []), 2048);
        $ussd = $this->text($row['external_ussd_code'] ?? null, 50);
        if ($ussd !== null && ! preg_match('/^\*[0-9*]+#$/D', $ussd)) {
            throw new InvalidArgumentException('USSD must be an explicitly announced dial code such as *123*45#.');
        }
        $recurrence = $row['recurrence'] ?? null;
        if ($recurrence !== null) {
            if (! is_array($recurrence) || ! in_array($recurrence['frequency'] ?? null, ['daily', 'weekly'], true)
                || ! is_int($recurrence['interval'] ?? 1) || ($recurrence['interval'] ?? 1) < 1 || ($recurrence['interval'] ?? 1) > 12
                || ! isset($row['timezone']) || ! isset($recurrence['until'])
                || ! is_string($recurrence['until']) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $recurrence['until'])
                || ! DateTimeImmutable::createFromFormat('!Y-m-d', $recurrence['until'])
                || DateTimeImmutable::createFromFormat('!Y-m-d', $recurrence['until'])->format('Y-m-d') !== $recurrence['until']) {
                throw new InvalidArgumentException('Recurring announcements require an explicit daily/weekly rule, interval, timezone and until date.');
            }
            $recurrence = ['frequency' => $recurrence['frequency'], 'interval' => $recurrence['interval'] ?? 1, 'until' => $recurrence['until']];
            if ($recurrence['until'] < $start->setTimezone($timezone)->format('Y-m-d')) {
                throw new InvalidArgumentException('Recurrence end date precedes the announced first occurrence.');
            }
        }
        $status = $row['event_status'] ?? null;
        // Some official venues leave EventScheduled in JSON-LD after clearly
        // changing the visible event title to "CANCELLED - ...". The explicit
        // cancellation label is stronger evidence than that stale metadata;
        // never keep selling it as an upcoming night.
        $titleDeclaresCancellation = preg_match('/^(?:cancelled|canceled)\s*[-:–—]\s*\S/iu', $title) === 1
            || preg_match('/(?:\(\s*(?:cancelled|canceled)\s*\)|[-:–—]\s*(?:cancelled|canceled))\s*$/iu', $title) === 1;
        $cancelled = $titleDeclaresCancellation || in_array($status, ['cancelled', 'https://schema.org/EventCancelled', 'http://schema.org/EventCancelled', 'EventCancelled'], true);
        if ($status !== null && ! $cancelled && ! in_array($status, ['scheduled', 'https://schema.org/EventScheduled', 'http://schema.org/EventScheduled', 'EventScheduled'], true)) {
            throw new InvalidArgumentException('Postponed or rescheduled events need an updated official announcement before publication.');
        }
        if (! $cancelled && $start->gt(AnnouncedEventHorizon::limit())) {
            throw new InvalidArgumentException('The explicitly announced date exceeds the configured planning horizon.');
        }

        return [
            'id' => $id,
            'source_url' => $sourceUrl,
            'title' => $title,
            'summary' => $this->text($row['summary'] ?? null, 500),
            'overview' => $this->text($row['overview'] ?? null, 20000),
            'start_date' => $start->toIso8601String(),
            'end_date' => $end->toIso8601String(),
            'timezone' => $timezone,
            'time_to_be_confirmed' => (bool) ($dateOnly || ($row['time_to_be_confirmed'] ?? false)),
            'end_time_to_be_confirmed' => (bool) ($dateOnly || ($row['end_time_to_be_confirmed'] ?? false)),
            'location_type' => $locationType,
            'venue_name' => $this->text($row['venue_name'] ?? null, 191),
            'venue_address' => $this->text($row['venue_address'] ?? null, 500),
            'venue_latitude' => $latitude,
            'venue_longitude' => $longitude,
            'city' => $this->text($row['city'] ?? null, 191),
            'region' => $this->text($row['region'] ?? null, 191),
            'country_code' => isset($row['country_code']) && preg_match('/^[a-z]{2}$/iD', (string) $row['country_code']) ? strtoupper($row['country_code']) : null,
            'external_ticket_url' => $ticket,
            'external_ussd_code' => $ussd,
            'external_reservation_phone' => $this->text($row['external_reservation_phone'] ?? null, 20),
            'artwork_url' => $artwork,
            'online_link' => $online,
            'recurrence' => $recurrence,
            'cancelled' => $cancelled,
        ];
    }

    private function date(mixed $value): CarbonImmutable
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(?::\d{2})?(?:Z|[+-]\d{2}:\d{2})$/D', $value)) {
            throw new InvalidArgumentException('Dates must be explicitly announced ISO 8601 timestamps with an offset.');
        }
        $date = new DateTimeImmutable($value);
        $errors = DateTimeImmutable::getLastErrors();
        if ($errors !== false && ($errors['warning_count'] || $errors['error_count'])) {
            throw new InvalidArgumentException('The announced date is invalid.');
        }

        return CarbonImmutable::instance($date)->utc();
    }

    private function calendarDate(mixed $value, string $timezone): CarbonImmutable
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)
            || ! ($date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone($timezone)))
            || $date->format('Y-m-d') !== $value) {
            throw new InvalidArgumentException('Date-only announcements require valid, explicit start and end calendar dates.');
        }

        return CarbonImmutable::instance($date);
    }

    private function text(mixed $value, int $limit, bool $required = false): ?string
    {
        if ($value === null && ! $required) {
            return null;
        }
        if (! is_string($value) && ! is_int($value)) {
            throw new InvalidArgumentException('Event text fields must be strings.');
        }
        $value = trim(strip_tags(html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        if (($required && $value === '') || mb_strlen($value) > $limit || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $value)) {
            throw new InvalidArgumentException("Event text is missing or exceeds its {$limit} character limit.");
        }

        return $value === '' ? null : $value;
    }

    private function optionalUrl(mixed $url, array $hosts, int $limit): ?string
    {
        if ($url === null || $url === '') {
            return null;
        }
        if (! is_string($url) || strlen($url) > $limit) {
            throw new InvalidArgumentException('An event URL exceeds the supported length.');
        }

        return $this->urls->validate($url, $hosts);
    }

    private function coordinate(mixed $coordinate, int $limit): ?float
    {
        if ($coordinate === null || $coordinate === '') {
            return null;
        }
        if (! is_numeric($coordinate) || ! is_finite((float) $coordinate) || abs((float) $coordinate) > $limit) {
            throw new InvalidArgumentException('Venue coordinates must be valid announced latitude and longitude values.');
        }

        return (float) $coordinate;
    }
}
