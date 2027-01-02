<?php

namespace App\Services\EventSources;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

/** Arena Guadalajara's own page embeds the bounded location=3 public calendar. */
final class ArenaGuadalajaraCalendar
{
    public const URL = 'https://arenaguadalajara.com/cartelera';

    private const API_HOST = 'api.arenamonterrey.warelan.com';
    private const IMAGE_HOST = 'admin.arenamonterrey.warelan.com';
    private const TIMEZONE = 'America/Mexico_City';
    private const VENUE = 'Arena Guadalajara';
    private const ADDRESS = 'Perif. Nte. Ricardo Flores Magón Ote. 401, El Verde (Planetario), 44395, Guadalajara, Jal.';

    private array $issues = [];

    public function reviewIssues(): array { return $this->issues; }

    public function fetch(array $definition, EventSourceFetcher $fetcher): string
    {
        $this->assertDefinition($definition);
        $deadline = microtime(true) + min(19, max(1, (float) ($definition['_timeout'] ?? 19)));
        $page = $fetcher->fetch(['url' => self::URL, 'allowed_hosts' => ['arenaguadalajara.com'],
            'format' => 'json', '_timeout' => min(6, max(.5, $deadline - microtime(true)))]);
        $this->assertPublisher($page);
        $groups = [];
        $ended = false;
        for ($number = 1; $number <= 6 && microtime(true) < $deadline - 1; $number++) {
            $body = $fetcher->fetch(['url' => $this->apiUrl($number), 'allowed_hosts' => [self::API_HOST],
                'format' => 'json', '_timeout' => min(5, max(.5, $deadline - microtime(true)))]);
            $batch = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
            if (! is_array($batch) || ! array_is_list($batch) || count($batch) > 100) {
                throw new RuntimeException('Arena Guadalajara returned an unbounded or invalid calendar page.');
            }
            if ($batch === []) {
                $ended = true;
                break;
            }
            if ($number === 6 || count($groups) + count($batch) > 200) {
                throw new RuntimeException('Arena Guadalajara pagination exceeded the reviewed limit.');
            }
            $groups = [...$groups, ...$batch];
        }
        if (! $ended || $groups === []) {
            throw new RuntimeException('Arena Guadalajara calendar did not reach a bounded nonempty end page.');
        }
        // The publisher emits HTTP image URLs. Each promoted HTTPS variant
        // must actually serve event-specific raster bytes before we use it.
        $approvedImages = [];
        foreach ($groups as $group) {
            if (microtime(true) >= $deadline - 1) {
                break;
            }
            $id = $group['id'] ?? null;
            foreach ([$group['square_banner_aws'] ?? null, $group['banner_aws'] ?? null] as $candidate) {
                $image = $this->imageUrl($candidate, $id);
                if ($image !== null && $this->imageProof($image, $fetcher, $deadline)) {
                    $approvedImages[$image] = true;
                    break;
                }
            }
        }

        return json_encode(['official_page' => $page, 'groups' => $groups,
            'approved_images' => $approvedImages], JSON_THROW_ON_ERROR);
    }

    public function parse(string $body, string $url, array $defaults, ?DateTimeImmutable $reference = null): array
    {
        $this->issues = [];
        if ($url !== self::URL || ($defaults['timezone'] ?? null) !== self::TIMEZONE
            || ($defaults['country_code'] ?? null) !== 'MX' || ($defaults['city'] ?? null) !== 'Guadalajara'
            || ($defaults['venue_name'] ?? null) !== self::VENUE) {
            throw new RuntimeException('Arena Guadalajara needs its reviewed origin, location and timezone.');
        }
        $payload = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        if (! is_array($payload) || ! is_string($payload['official_page'] ?? null)
            || ! is_array($payload['groups'] ?? null) || ! array_is_list($payload['groups'])
            || count($payload['groups']) < 1 || count($payload['groups']) > 200
            || ! is_array($payload['approved_images'] ?? null)) {
            throw new RuntimeException('Arena Guadalajara calendar projection is incomplete.');
        }
        $this->assertPublisher($payload['official_page']);
        $zone = new DateTimeZone(self::TIMEZONE);
        $now = ($reference ?? new DateTimeImmutable('now', $zone))->setTimezone($zone);
        $horizon = $now->modify('+'.AnnouncedEventHorizon::days().' days');
        $rows = [];
        $blocked = [];
        foreach ($payload['groups'] as $group) {
            if (! is_array($group) || ($group['active'] ?? null) !== true
                || ! is_int($group['id'] ?? null) || $group['id'] < 1
                || ! in_array($group['location_id'] ?? null, [null, 3], true)
                || ! is_array($group['event_dates'] ?? null) || count($group['event_dates']) > 30) {
                $this->issue();
                continue;
            }
            $title = trim(strip_tags((string) ($group['title'] ?? '')));
            if ($title === '' || mb_strlen($title) > 191
                || preg_match('/\b(?:cancelad[oa]|aplazad[oa]|cancelled|canceled|postponed)\b/iu', $title)) {
                $this->issue();
                continue;
            }
            $image = null;
            foreach ([$group['square_banner_aws'] ?? null, $group['banner_aws'] ?? null] as $candidate) {
                $possible = $this->imageUrl($candidate, $group['id']);
                if ($possible !== null && ($payload['approved_images'][$possible] ?? false) === true) {
                    $image = $possible;
                    break;
                }
            }
            foreach ($group['event_dates'] as $date) {
                $row = $this->dateRow($date, $group['id'], $title, $image, $zone, $now, $horizon);
                if ($row === null) {
                    $this->issue();
                    continue;
                }
                $id = $row['id'];
                if (isset($blocked[$id])) {
                    continue;
                }
                if (isset($rows[$id]) && $rows[$id] !== $row) {
                    unset($rows[$id]);
                    $blocked[$id] = true;
                    $this->issue();
                    continue;
                }
                $rows[$id] = $row;
            }
        }
        if ($rows === []) {
            throw new RuntimeException('No complete upcoming Arena Guadalajara sessions survived the official calendar.');
        }

        return array_values($rows);
    }

    private function dateRow(mixed $date, int $groupId, string $title, ?string $image,
        DateTimeZone $zone, DateTimeImmutable $now, DateTimeImmutable $horizon): ?array
    {
        if (! is_array($date) || ! is_int($date['id'] ?? null) || $date['id'] < 1
            || ($date['event_id'] ?? null) !== $groupId || ($date['location_id'] ?? null) !== 3
            || ! is_string($date['date'] ?? null)
            || ! preg_match('/^20\d{2}-(?:0[1-9]|1[0-2])-(?:0[1-9]|[12]\d|3[01])T(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d[+-]\d{2}:\d{2}$/D', $date['date'])
            || ! is_bool($date['hide_time'] ?? null)) {
            return null;
        }
        try {
            $start = new DateTimeImmutable($date['date']);
        } catch (Throwable) {
            return null;
        }
        if ($start->format(DATE_ATOM) !== $date['date'] || $start->setTimezone($zone)->format(DATE_ATOM) !== $date['date']
            || ($date['hide_time'] ? $start->format('Y-m-d') < $now->format('Y-m-d') : $start <= $now)
            || $start > $horizon) {
            return null;
        }
        $ticket = $date['link_to_tickets'] ?? null;
        if (! is_string($ticket) || ! preg_match('~^https://www\.superboletos\.com/landing-evento/[A-Za-z0-9_-]{8,100}$~D', $ticket)) {
            return null;
        }

        return ['id' => 'arena-guadalajara-'.$groupId.'-'.$date['id'],
            'source_url' => self::URL,
            'title' => $title, 'start_date' => $date['hide_time'] ? $start->format('Y-m-d') : $date['date'],
            'end_date' => $start->format('Y-m-d'), 'time_to_be_confirmed' => $date['hide_time'],
            'end_time_to_be_confirmed' => true, 'timezone' => self::TIMEZONE,
            'location_type' => 'venue', 'venue_name' => self::VENUE,
            'venue_address' => self::ADDRESS, 'city' => 'Guadalajara', 'region' => 'Jalisco',
            'country_code' => 'MX', 'external_ticket_url' => $ticket,
            'artwork_url' => $image];
    }

    private function imageProof(string $url, EventSourceFetcher $fetcher, float $deadline): bool
    {
        $cacheKey = 'events:arena-guadalajara:image:'.hash('sha256', $url);
        if (Cache::has($cacheKey)) {
            return Cache::get($cacheKey) === true;
        }
        try {
            $remaining = $deadline - microtime(true) - .5;
            if ($remaining < 1) {
                return false;
            }
            $bytes = $fetcher->fetch(['url' => $url, 'allowed_hosts' => [self::IMAGE_HOST],
                'format' => 'json', '_timeout' => min(2, $remaining)]);
            $image = @getimagesizefromstring($bytes);
            $valid = is_array($image) && in_array($image['mime'] ?? null, ['image/webp', 'image/jpeg', 'image/png'], true)
                && ($image[0] ?? 0) >= 200 && ($image[1] ?? 0) >= 200;
            Cache::put($cacheKey, $valid, $valid ? now()->addDays(2) : now()->addMinutes(15));

            return $valid;
        } catch (Throwable) {
            Cache::put($cacheKey, false, now()->addMinutes(15));

            return false;
        }
    }

    private function imageUrl(mixed $value, mixed $groupId): ?string
    {
        if (! is_string($value) || ! is_int($groupId) || $groupId < 1
            || ! preg_match('~^https?://admin\.arenamonterrey\.warelan\.com/uploads/event/(?:square_banner|banner)/'.preg_quote((string) $groupId, '~').'/[A-Za-z0-9_.%-]{4,180}\.(?:webp|jpe?g|png)(?:\?v=\d{1,12})?$~iD', $value)) {
            return null;
        }

        return preg_replace('~^http://~i', 'https://', $value);
    }

    private function apiUrl(int $page): string
    {
        return 'https://'.self::API_HOST.'/next_events?page='.$page
            .'&zignia=false&page_size=30&month_filter=0&year_filter=0&location=3&pinned=false&category_filter=0&priority=false';
    }

    private function assertDefinition(array $definition): void
    {
        if (($definition['url'] ?? null) !== self::URL
            || ($definition['default_timezone'] ?? null) !== self::TIMEZONE
            || ($definition['default_country_code'] ?? null) !== 'MX'
            || ($definition['default_city'] ?? null) !== 'Guadalajara'
            || ($definition['default_venue_name'] ?? null) !== self::VENUE
            || ($definition['allowed_hosts'] ?? null) !== ['arenaguadalajara.com']) {
            throw new RuntimeException('Arena Guadalajara fetch requires its reviewed venue definition.');
        }
    }

    private function assertPublisher(string $html): void
    {
        if (strlen($html) > EventSourceFetcher::MAX_BYTES
            || ! preg_match('~<title>\s*Arena Guadalajara\s*</title>~iu', $html)
            || ! preg_match('~Perif\.\s*Nte\.\s*Ricardo Flores Mag[oó]n Ote\.\s*401,\s*El Verde\s*\(Planetario\),\s*<br\s*/?>\s*44395,\s*Guadalajara,\s*Jal\.~iu', $html)) {
            throw new RuntimeException('The official Arena Guadalajara page did not corroborate the venue and address.');
        }
    }

    private function issue(): void
    {
        if (count($this->issues) < 20) {
            $this->issues[] = 'A Guadalajara calendar entry lacks an exact future session, venue, booking link or reviewed date.';
        }
    }
}
