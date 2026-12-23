<?php

namespace App\Services\EventSources;

use DateTimeImmutable;
use DateTimeZone;
use DOMDocument;
use DOMXPath;
use RuntimeException;
use Throwable;

/** The publisher's dated schedule and matching detail blocks on one official page. */
final class TheaterPhoenixCalendar
{
    public const INDEX = 'https://www.theater-phoenix.at/termine';

    private const HOST = 'www.theater-phoenix.at';

    private array $issues = [];

    public function __construct(private SourceUrlPolicy $urls) {}

    public function reviewIssues(): array { return $this->issues; }

    public function parse(string $body, string $sourceUrl, array $defaults): array
    {
        $this->issues = [];
        if ($sourceUrl !== self::INDEX || ($defaults['timezone'] ?? null) !== 'Europe/Vienna'
            || ($defaults['country_code'] ?? null) !== 'AT'
            || ($defaults['venue_name'] ?? null) !== 'Theater Phönix'
            || ($defaults['allowed_hosts'] ?? null) !== [self::HOST]) {
            throw new RuntimeException('The official Linz calendar configuration changed.');
        }
        if (strlen($body) > EventSourceFetcher::MAX_BYTES || ! str_contains($body, 'termininfo')
            || ! str_contains($body, 'terminlink')) {
            throw new RuntimeException('The official Linz calendar structure changed.');
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $dom = new DOMDocument;
            if (! $dom->loadHTML('<?xml encoding="UTF-8">'.$body, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                throw new RuntimeException('The official Linz calendar cannot be read.');
            }
            $xpath = new DOMXPath($dom);
            $index = $xpath->query('//div[contains(concat(" ",normalize-space(@class)," ")," terminlink ")][@rel]');
            $details = $xpath->query('//div[contains(concat(" ",normalize-space(@class)," ")," termininfo ")][@slug]');
            if ($index->length < 2 || $index->length > 200 || $details->length < 2 || $details->length > 200) {
                throw new RuntimeException('The official venue lacks a bounded repeatable programme.');
            }
            $bySlug = [];
            foreach ($details as $detail) {
                $slug = $detail->getAttribute('slug');
                if (preg_match('/^[a-z0-9-]+_20\d{2}-\d{2}-\d{2}_[0-2]\d-[0-5]\d$/D', $slug)) {
                    $bySlug[$slug] = $detail;
                }
            }
            $rows = [];
            foreach ($index as $entry) {
                if (! preg_match('~^/termine/([a-z0-9-]+_(20\d{2}-\d{2}-\d{2})_([01]\d|2[0-3])-([0-5]\d))$~D', $entry->getAttribute('rel'), $parts)) {
                    $this->note('A schedule link did not have a complete date and time.');
                    continue;
                }
                [$unused, $slug, $date, $hour, $minute] = $parts;
                $detail = $bySlug[$slug] ?? null;
                if ($detail === null) {
                    $this->note('A schedule entry has no matching official detail block.');
                    continue;
                }
                $time = $hour.':'.$minute;
                $indexTitle = trim($xpath->evaluate('string(.//div[contains(concat(" ",normalize-space(@class)," ")," terminetitel ")][1])', $entry));
                $indexTime = trim($xpath->evaluate('string(.//span[contains(concat(" ",normalize-space(@class)," ")," zeit ")][1])', $entry));
                $indexRoom = trim($xpath->evaluate('string(.//span[contains(concat(" ",normalize-space(@class)," ")," ort ")][1])', $entry));
                $detailTitle = trim($xpath->evaluate('string(.//h1[contains(concat(" ",normalize-space(@class)," ")," termindetail ")][1])', $detail));
                $detailDate = trim($xpath->evaluate('string(.//div[contains(concat(" ",normalize-space(@class)," ")," termindetaildatumzeit ")]/div[1])', $detail));
                $detailTimeRoom = trim($xpath->evaluate('string(.//div[contains(concat(" ",normalize-space(@class)," ")," termindetaildatumzeit ")]/div[2])', $detail));
                $day = substr($date, 8, 2).'.'.substr($date, 5, 2).'.'.substr($date, 0, 4);
                if ($indexTitle === '' || mb_strlen($indexTitle) > 191
                    || VerifiedVenueIdentity::name($indexTitle) !== VerifiedVenueIdentity::name($detailTitle)
                    || ! preg_match('/^'.preg_quote($time, '/').'\s*Uhr$/uD', $indexTime)
                    || ! preg_match('/(?<!\d)'.preg_quote($day, '/').'(?!\d)/u', $detailDate)
                    || ! str_contains($detailTimeRoom, $time.' Uhr')
                    || ! in_array($indexRoom, ['Phönix:Saal', 'Phönix:Studio', 'Phönix:Bar', 'Phönix:Balkon'], true)
                    || ! str_contains($detailTimeRoom, $indexRoom)) {
                    $this->note('An official schedule entry conflicts with its detail block.');
                    continue;
                }
                $wall = $date.' '.$time;
                $start = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $wall, new DateTimeZone('Europe/Vienna'));
                if (! $start || $start->format('Y-m-d H:i') !== $wall
                    || $start->getTimestamp() < time() - 3600
                    || $start->getTimestamp() > AnnouncedEventHorizon::limit()->getTimestamp()) {
                    continue;
                }
                $image = $xpath->query('.//div[contains(concat(" ",normalize-space(@class)," ")," termindetailbeschreibung ")]//img[@src][1]', $detail)->item(0)?->getAttribute('src');
                if (! is_string($image) || ! preg_match('~^/static/titelbildquadrat/[a-z0-9][a-z0-9._-]+\.(?:png|jpe?g|webp)$~iD', $image)) {
                    $this->note('An official performance lacks specific artwork.');
                    continue;
                }
                try {
                    $artwork = $this->urls->validate('https://'.self::HOST.$image, [self::HOST]);
                } catch (Throwable) {
                    $this->note('An official performance has an invalid artwork link.');
                    continue;
                }
                if (! EventArtwork::isSpecific($artwork)) {
                    $this->note('An official performance has generic artwork.');
                    continue;
                }
                $rows[] = ['id' => 'phoenix-'.$slug, 'source_url' => 'https://'.self::HOST.'/termine/'.$slug,
                    'title' => $indexTitle, 'summary' => 'Theater Phönix performance in Linz.',
                    'start_date' => $start->format(DATE_ATOM), 'end_date' => $date,
                    'end_time_to_be_confirmed' => true, 'timezone' => 'Europe/Vienna',
                    'country_code' => 'AT', 'city' => 'Linz', 'venue_name' => 'Theater Phönix',
                    'venue_address' => 'Wiener Straße 25, 4020 Linz, Austria',
                    'artwork_url' => $artwork];
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return $rows;
    }

    private function note(string $reason): void
    {
        if (count($this->issues) < 12) {
            $this->issues[] = $reason;
        }
    }
}
