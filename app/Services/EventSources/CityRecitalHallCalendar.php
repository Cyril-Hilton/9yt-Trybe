<?php

namespace App\Services\EventSources;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

/** Reviewed public WhatsOn feed for the physical City Recital Hall in Sydney. */
final class CityRecitalHallCalendar
{
    public const URL = 'https://www.cityrecitalhall.com/umbraco/Api/SearchApi/WhatsOn?dates=&genres=&range=upcoming&page=1&pageSize=100&isOpenEnded=false';
    private const VENUE_ID = 'umb://document/8e5b55a5bf6146f0ab14c0ab6be51935';

    private array $issues = [];

    public function reviewIssues(): array { return $this->issues; }

    public function parse(string $body, string $url, array $defaults): array
    {
        $this->issues = [];
        if ($url !== self::URL || ($defaults['allowed_hosts'] ?? null) !== ['www.cityrecitalhall.com']
            || ($defaults['timezone'] ?? null) !== 'Australia/Sydney'
            || ($defaults['country_code'] ?? null) !== 'AU'
            || strlen($body) > EventSourceFetcher::MAX_BYTES) {
            throw new RuntimeException('The reviewed City Recital Hall feed scope changed.');
        }
        $data = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        $items = $data['items'] ?? null;
        $paging = $data['paging'] ?? null;
        if (! is_array($items) || ! array_is_list($items) || count($items) < 1 || count($items) > 100
            || ! is_array($paging) || ($paging['currentPage'] ?? null) !== 1
            || ($paging['hasNextPage'] ?? null) !== false
            || ($paging['totalItems'] ?? null) !== count($items)) {
            throw new RuntimeException('The official calendar response is incomplete or changed pagination.');
        }
        $zone = new DateTimeZone('Australia/Sydney');
        $rows = [];
        foreach ($items as $item) {
            try {
                $values = $item['values'] ?? null;
                if (! is_array($values) || ($values['__NodeTypeAlias'] ?? null) !== 'event'
                    || ($values['__Published'] ?? null) !== 'y'
                    || ($values['venue'] ?? null) !== self::VENUE_ID) {
                    throw new RuntimeException('A feed entry does not belong to the verified physical hall.');
                }
                $eventId = (string) ($values['id'] ?? '');
                $title = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) ($values['eventName'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
                $path = (string) ($values['url'] ?? '');
                $art = (string) ($values['imageTileLarge'] ?? '');
                if (! preg_match('/^[1-9][0-9]{0,11}$/D', $eventId) || $title === '' || mb_strlen($title) > 191
                    || ! preg_match('~^/whats-on/events/[a-z0-9][a-z0-9-]{0,150}/$~D', $path)
                    || ! preg_match('~^/media/[a-zA-Z0-9_-]+/[a-zA-Z0-9_.%+-]+\.(?:jpe?g|png|webp)(?:\?[^#]{1,300})?$~iD', $art)
                    || ! EventArtwork::isSpecific($art)) {
                    throw new RuntimeException('A hall event has an incomplete title, detail URL or official poster.');
                }
                $times = $this->times((string) ($values['eventTimesUpdated'] ?? ''), $zone);
                foreach ($times as [$start, $performanceId]) {
                    if ($start->getTimestamp() <= time() || $start->getTimestamp() > time() + 1095 * 86400) {
                        continue;
                    }
                    $id = 'city-recital-'.hash('sha256', $eventId.'|'.($performanceId ?: $start->format('Y-m-d\TH:i:sP')));
                    $detail = 'https://www.cityrecitalhall.com'.$path;
                    $rows[$id] = [
                        'id' => $id, 'source_url' => $detail, 'title' => $title,
                        'start_date' => $start->format('Y-m-d\TH:i:sP'),
                        'end_date' => $start->format('Y-m-d'), 'end_time_to_be_confirmed' => true,
                        'timezone' => 'Australia/Sydney', 'location_type' => 'venue',
                        'venue_name' => 'City Recital Hall', 'venue_address' => '2 Angel Place, Sydney NSW 2000, Australia',
                        'venue_latitude' => -33.867, 'venue_longitude' => 151.208,
                        'city' => 'Sydney', 'region' => 'New South Wales', 'country_code' => 'AU',
                        'external_ticket_url' => $detail,
                        'artwork_url' => 'https://www.cityrecitalhall.com'.$art,
                    ];
                }
            } catch (RuntimeException $exception) {
                if (count($this->issues) < 20) {
                    $this->issues[] = $exception->getMessage();
                }
            }
        }
        if ($rows === []) {
            throw new RuntimeException('No complete, upcoming City Recital Hall performance survived review.');
        }

        return array_values($rows);
    }

    /** Each official performance is date, title and optional numeric ticket-system ID. */
    private function times(string $value, DateTimeZone $zone): array
    {
        $lines = preg_split('/\R+/u', trim($value));
        if (! is_array($lines) || count($lines) < 2 || count($lines) > 600) {
            throw new RuntimeException('A hall event has no bounded performance schedule.');
        }
        $times = [];
        for ($i = 0; $i < count($lines);) {
            $date = trim($lines[$i++]);
            $show = isset($lines[$i]) ? trim($lines[$i++]) : '';
            if (! preg_match('/^(?:[1-9]|1[0-2])\/(?:[1-9]|[12][0-9]|3[01])\/[12][0-9]{3} (?:[1-9]|1[0-2]):[0-5][0-9]:[0-5][0-9] (?:AM|PM)$/D', $date)
                || $show === '' || mb_strlen($show) > 191) {
                throw new RuntimeException('A hall performance lacks an exact date or title.');
            }
            $performanceId = null;
            if (isset($lines[$i]) && preg_match('/^[1-9][0-9]{0,11}$/D', trim($lines[$i]))) {
                $performanceId = trim($lines[$i++]);
            }
            $start = DateTimeImmutable::createFromFormat('!n/j/Y g:i:s A', $date, $zone);
            if (! $start || $start->format('n/j/Y g:i:s A') !== $date) {
                throw new RuntimeException('A hall performance has an invalid wall time.');
            }
            $wall = $start->format('Y-m-d H:i:s');
            $nominal = (new DateTimeImmutable($wall, new DateTimeZone('UTC')))->getTimestamp();
            $possible = [];
            foreach (array_unique(array_column($zone->getTransitions($nominal - 172800, $nominal + 172800), 'offset')) as $offset) {
                $candidate = (new DateTimeImmutable('@'.($nominal - $offset)))->setTimezone($zone);
                if ($candidate->format('Y-m-d H:i:s') === $wall) {
                    $possible[$candidate->getTimestamp()] = true;
                }
            }
            if (count($possible) !== 1) {
                throw new RuntimeException('A hall performance time is ambiguous at a daylight-saving transition.');
            }
            $times[] = [$start, $performanceId];
        }

        return $times;
    }
}
