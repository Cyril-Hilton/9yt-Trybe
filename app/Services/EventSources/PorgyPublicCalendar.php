<?php

namespace App\Services\EventSources;

use DOMDocument;
use DOMXPath;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/** Bounded, independently cross-checked announcements from Porgy & Bess. */
final class PorgyPublicCalendar
{
    public const INDEX = 'https://www.porgy.at/en/events/upcoming';

    private const HOST = 'www.porgy.at';

    private const BATCH = 6;

    private array $issues = [];

    public function __construct(private EventSourceFetcher $fetcher, private SourceUrlPolicy $urls) {}

    public function reviewIssues(): array { return $this->issues; }

    public function parse(string $body, string $sourceUrl, array $defaults): array
    {
        $this->issues = [];
        if ($sourceUrl !== self::INDEX || ($defaults['timezone'] ?? null) !== 'Europe/Vienna'
            || ($defaults['country_code'] ?? null) !== 'AT'
            || ($defaults['allowed_hosts'] ?? null) !== [self::HOST]
            || ($defaults['venue_name'] ?? null) !== 'Jazz- & Music-Club Porgy & Bess') {
            throw new RuntimeException('The official Vienna calendar configuration changed.');
        }
        if (! str_contains($body, 'Porgy &amp; Bess') || ! str_contains($body, 'event_list')) {
            throw new RuntimeException('The official Vienna calendar structure changed.');
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $dom = new DOMDocument;
            if (! $dom->loadHTML('<?xml encoding="UTF-8">'.$body, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                throw new RuntimeException('The official Vienna calendar cannot be read.');
            }
            $xpath = new DOMXPath($dom);
            $items = [];
            $currentDate = '';
            foreach ($xpath->query('//div[contains(concat(" ",normalize-space(@class)," ")," row ") and contains(concat(" ",normalize-space(@class)," ")," event_list ")]') as $node) {
                $date = trim($xpath->evaluate('string(.//div[contains(concat(" ",normalize-space(@class)," ")," date ")][1])', $node));
                if ($date !== '') {
                    $currentDate = $date;
                } else {
                    // The publisher prints the date once above consecutive
                    // performances on the same day.
                    $date = $currentDate;
                }
                $time = trim($xpath->evaluate('string(.//div[contains(concat(" ",normalize-space(@class)," ")," time ")][1])', $node));
                $link = $xpath->query('.//div[contains(concat(" ",normalize-space(@class)," ")," title ")]//a[1]', $node)->item(0);
                if (! $link || ! preg_match('~^/en/events/(\d{1,8})/$~D', $link->getAttribute('href'), $match)) {
                    continue;
                }
                $when = $this->indexDate($date, $time);
                if ($when === null || $when->getTimestamp() < time() - 3600
                    || $when->getTimestamp() > AnnouncedEventHorizon::limit()->getTimestamp()) {
                    continue;
                }
                $id = (int) $match[1];
                $url = 'https://'.self::HOST.'/en/events/'.$id.'/';
                $items[$id] = ['id' => $id, 'url' => $url, 'title' => trim($link->textContent), 'start' => $when];
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if (count($items) < 2 || count($items) > 300) {
            throw new RuntimeException('The official venue index lacks a bounded repeatable programme.');
        }

        $sourceKey = (string) ($defaults['source_key'] ?? '');
        $seen = [];
        if ($sourceKey !== '') {
            $sourceId = DB::table('event_sources')->where('key', $sourceKey)->value('id');
            if ($sourceId) {
                $seen = DB::table('event_source_records')->where('event_source_id', $sourceId)
                    ->whereIn('external_id', array_map(static fn ($id) => $id.'@porgy.at', array_keys($items)))
                    ->pluck('last_seen_at', 'external_id')->all();
            }
        }
        uasort($items, static function ($a, $b) use ($seen) {
            $aSeen = $seen[$a['id'].'@porgy.at'] ?? null;
            $bSeen = $seen[$b['id'].'@porgy.at'] ?? null;
            if ($aSeen === null || $bSeen === null) {
                return $aSeen === $bSeen ? $a['start'] <=> $b['start'] : ($aSeen === null ? -1 : 1);
            }

            return strcmp((string) $aSeen, (string) $bSeen);
        });

        $rows = [];
        $deadline = (float) ($defaults['_deadline'] ?? microtime(true) + 25);
        $attempted = 0;
        foreach ($items as $item) {
            $holdKey = 'events:porgy:detail-hold:'.$item['id'];
            if (Cache::has($holdKey)) {
                continue;
            }
            if ($attempted >= self::BATCH) {
                break;
            }
            $attempted++;
            if ($deadline - microtime(true) < 2.5) {
                break;
            }
            try {
                $detail = $this->fetcher->fetch(['url' => $item['url'], 'allowed_hosts' => [self::HOST],
                    '_timeout' => min(5, $deadline - microtime(true) - 1)]);
                if (! preg_match('~<a\b[^>]*href=["\'](/en/events/export/calendar/'.preg_quote((string) $item['id'], '~').'\.ics)["\']~i', $detail, $icsLink)) {
                    throw new RuntimeException('The event page has no matching calendar export.');
                }
                $icsUrl = 'https://'.self::HOST.$icsLink[1];
                $ics = $this->fetcher->fetch(['url' => $icsUrl, 'allowed_hosts' => [self::HOST],
                    '_timeout' => min(5, $deadline - microtime(true) - .5)]);
                $parsed = app(EventFeedParser::class)->parse($ics, 'ics', $icsUrl, [
                    'timezone' => 'Europe/Vienna', 'country_code' => 'AT', 'city' => 'Vienna',
                    'venue_name' => $defaults['venue_name'], 'organizer_calendar' => true,
                    'allowed_hosts' => [self::HOST],
                ]);
                if (count($parsed) !== 1 || ($parsed[0]['id'] ?? null) !== $item['id'].'@porgy.at'
                    || ($parsed[0]['source_url'] ?? null) !== $item['url']
                    || VerifiedVenueIdentity::name($parsed[0]['title']) !== VerifiedVenueIdentity::name($item['title'])
                    || ! str_contains(VerifiedVenueIdentity::name((string) ($parsed[0]['venue_address'] ?? '')), 'riemergasse111010wien')
                    || (new DateTimeImmutable($parsed[0]['start_date']))->getTimestamp() !== $item['start']->getTimestamp()) {
                    throw new RuntimeException('The linked calendar export conflicts with the official event index.');
                }
                $image = $this->eventImage($detail);
                if ($image === null) {
                    throw new RuntimeException('The official event page has no specific secure image.');
                }
                $rows[] = [...$parsed[0], 'artwork_url' => $image, 'external_ticket_url' => $item['url']];
                Cache::forget($holdKey);
            } catch (Throwable $exception) {
                // A single withdrawn or malformed performance must not block
                // later verified events on every scheduled pass.
                Cache::put($holdKey, true, now()->addHour());
                if (count($this->issues) < 12) {
                    $this->issues[] = 'Official Vienna announcement held: '.mb_substr($exception->getMessage(), 0, 130);
                }
            }
        }

        return $rows;
    }

    private function indexDate(string $date, string $time): ?DateTimeImmutable
    {
        if (! preg_match('/^(Mon|Tue|Wed|Thu|Fri|Sat|Sun) ([A-Za-z]{3,9})\.? (\d{1,2}), (20\d{2})$/D', $date, $parts)
            || ! preg_match('/^([01]?\d|2[0-3]):[0-5]\d$/D', $time)) {
            return null;
        }
        $months = ['jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6,
            'jul' => 7, 'aug' => 8, 'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12];
        $month = $months[strtolower(substr($parts[2], 0, 3))] ?? null;
        if ($month === null) {
            return null;
        }
        $wall = sprintf('%04d-%02d-%02d %s', (int) $parts[4], $month, (int) $parts[3], $time);
        $result = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $wall, new DateTimeZone('Europe/Vienna'));

        return $result && $result->format('Y-m-d H:i') === $wall && $result->format('D') === $parts[1]
            ? $result : null;
    }

    private function eventImage(string $detail): ?string
    {
        if (! preg_match('~<meta\b[^>]*property=["\']og:image["\'][^>]*content=["\']([^"\']+)["\']~i', $detail, $match)) {
            return null;
        }
        $url = html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (str_starts_with($url, 'http://'.self::HOST.'/media/events/')) {
            $url = 'https://'.substr($url, 7);
        }
        try {
            $url = $this->urls->validate($url, [self::HOST]);
        } catch (Throwable) {
            return null;
        }
        if (! str_starts_with((string) parse_url($url, PHP_URL_PATH), '/media/events/')
            || str_contains(strtolower($url), 'pb-galerie') || ! EventArtwork::isSpecific($url)) {
            return null;
        }

        return $url;
    }
}
