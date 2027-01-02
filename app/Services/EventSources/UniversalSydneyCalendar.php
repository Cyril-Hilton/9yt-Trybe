<?php

namespace App\Services\EventSources;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

/** The current public event feed on Universal Sydney's own website. */
final class UniversalSydneyCalendar
{
    public const URL = 'https://www.universal.sydney/api/public/bootstrap';
    private const IMAGE_PREFIX = 'https://lttqljiwvihatwenlcrh.supabase.co/storage/v1/object/public/universal-media/';
    private const ADDRESS = '85–95 Oxford Street, Darlinghurst NSW 2010, Australia';
    private array $issues = [];

    public function reviewIssues(): array { return $this->issues; }

    public function parse(string $body, string $sourceUrl, array $defaults, ?DateTimeImmutable $reference = null): array
    {
        if ($sourceUrl !== self::URL || ($defaults['timezone'] ?? null) !== 'Australia/Sydney'
            || ($defaults['country_code'] ?? null) !== 'AU'
            || ($defaults['venue_name'] ?? null) !== 'Universal Sydney') {
            throw new RuntimeException('Universal Sydney requires its reviewed first-party endpoint and identity.');
        }
        $data = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        if (! is_array($data) || ! is_array($data['venues'] ?? null)
            || ! array_is_list($data['venues']) || count($data['venues']) !== 1
            || ($data['venues'][0]['id'] ?? null) !== 'venue-universal-sydney'
            || ($data['venues'][0]['name'] ?? null) !== 'Universal Sydney'
            || ($data['venues'][0]['address'] ?? null) !== '85–95 Oxford Street, Darlinghurst NSW 2010'
            || ($data['venues'][0]['active'] ?? null) !== true
            || ! is_array($data['events'] ?? null) || ! array_is_list($data['events'])
            || count($data['events']) > 300) {
            throw new RuntimeException('Universal Sydney public feed lost its reviewed venue or event structure.');
        }
        $this->issues = [];
        $zone = new DateTimeZone('Australia/Sydney');
        $now = ($reference ?? new DateTimeImmutable('now'))->setTimezone($zone);
        $rows = [];
        $seen = [];
        foreach ($data['events'] as $event) {
            if (! is_array($event)) { $this->issue('A malformed event was held.'); continue; }
            if (($event['status'] ?? null) !== 'published' || ($event['approvalStatus'] ?? null) !== 'approved') continue;
            $id = $event['id'] ?? null;
            $slug = $event['slug'] ?? null;
            $title = trim((string) ($event['title'] ?? ''));
            $date = $event['date'] ?? null;
            $startTime = $event['startTime'] ?? null;
            $endTime = $event['endTime'] ?? null;
            $image = $event['coverImage'] ?? null;
            if (! is_string($id) || ! preg_match('/^evt-[a-z0-9-]{3,70}$/D', $id)
                || isset($seen[$id]) || ! is_string($slug) || ! preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $slug)
                || $title === '' || mb_strlen($title) > 191
                || preg_match('/cancel|postpon|resched/i', $title)
                || ! is_string($date) || ! preg_match('/^20\d\d-\d\d-\d\d$/D', $date)
                || ! is_string($startTime) || ! preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $startTime)
                || ! is_string($endTime) || ! preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $endTime)
                || ! is_string($image) || ! str_starts_with($image, self::IMAGE_PREFIX)
                || ! preg_match('~^https://lttqljiwvihatwenlcrh\.supabase\.co/storage/v1/object/public/universal-media/[a-zA-Z0-9/_%.\-]+\.(?:jpe?g|png|webp)$~iD', $image)
                || ! EventArtwork::isSpecific($image)) {
                $this->issue('An incomplete, changed-status or generic-artwork event was held.');
                continue;
            }
            $start = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $date.' '.$startTime, $zone);
            $end = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $date.' '.$endTime, $zone);
            if (! $start || ! $end || $start->format('Y-m-d H:i') !== $date.' '.$startTime
                || $end->format('Y-m-d H:i') !== $date.' '.$endTime) {
                $this->issue('An invalid event date or local time was held.');
                continue;
            }
            if ($end <= $start) $end = $end->modify('+1 day');
            if ($end <= $now || $end->getTimestamp() - $start->getTimestamp() > 24 * 3600) continue;
            $seen[$id] = true;
            $url = 'https://www.universal.sydney/events/'.$slug;
            $rows[] = [
                'id' => 'universal-sydney-'.$id,
                'source_url' => $url, 'title' => $title,
                'summary' => trim((string) ($event['excerpt'] ?? '')) ?: 'At Universal Sydney on Oxford Street, Darlinghurst.',
                'start_date' => $start->format(DATE_ATOM), 'end_date' => $end->format(DATE_ATOM),
                'timezone' => 'Australia/Sydney', 'location_type' => 'venue',
                'venue_name' => 'Universal Sydney', 'venue_address' => self::ADDRESS,
                'city' => 'Sydney', 'region' => 'New South Wales', 'country_code' => 'AU',
                'event_status' => 'scheduled', 'artwork_url' => $image,
                // The publisher has reused some vendor ticket URLs for other dates.
                // Send visitors to its date-specific event page for the current booking link.
                'external_ticket_url' => $url,
            ];
        }
        if ($rows === []) throw new RuntimeException('No complete upcoming Universal Sydney event survived review.');

        return $rows;
    }

    private function issue(string $message): void { if (count($this->issues) < 20) $this->issues[] = $message; }
}
