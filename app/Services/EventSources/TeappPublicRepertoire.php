<?php

namespace App\Services\EventSources;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

/** A bounded projection of an official theatre's same-host public repertoire. */
final class TeappPublicRepertoire
{
    private array $issues = [];

    public function __construct(private SourceUrlPolicy $urls) {}

    public function reviewIssues(): array { return $this->issues; }

    public function fetch(array $definition, EventSourceFetcher $fetcher): string
    {
        $host = $this->host($definition);
        $deadline = microtime(true) + min(18.0, max(0.1, (float) ($definition['_timeout'] ?? 18)));
        $body = $fetcher->fetch([...$definition, 'format' => 'json',
            '_timeout' => min(8.0, max(0.1, $deadline - microtime(true)))]);
        $data = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        if (! is_array($data) || ! is_array($data['events'] ?? null) || ! array_is_list($data['events'])
            || count($data['events']) > 500) {
            throw new RuntimeException('The official repertoire feed changed its bounded structure.');
        }

        $artwork = [];
        $attempted = 0;
        foreach ($data['events'] as $event) {
            $slug = is_array($event) ? ($event['showEvent']['slug'] ?? null) : null;
            if (! is_string($slug) || ! preg_match('/^[a-z0-9][a-z0-9-]{0,100}$/D', $slug)
                || ($event['hiddenFromRepertoire'] ?? true) !== false || ($event['status'] ?? null) !== 'open'
                || ($event['stage']['isOtherPlace'] ?? true) !== false
                || ! $this->futureDate($event['date'] ?? null) || isset($artwork[$slug])) {
                continue;
            }
            $key = 'events:teapp-artwork:v1:'.hash('sha256', $host.'|'.$slug);
            $cached = Cache::get($key);
            if (is_string($cached)) {
                $artwork[$slug] = $cached;
                continue;
            }
            if ($attempted >= 2 || $deadline - microtime(true) < 3.0) {
                continue;
            }
            $attempted++;
            $detail = 'https://'.$host.'/spektakl/'.$slug;
            try {
                $html = $fetcher->fetch(['url' => $detail, 'allowed_hosts' => [$host],
                    '_timeout' => min(3.0, $deadline - microtime(true) - .2)]);
                $title = $this->meta($html, 'og:title') ?: $this->meta($html, 'twitter:title');
                $expected = VerifiedVenueIdentity::name((string) ($event['title'] ?? ''));
                if ($expected === '' || ! str_contains(VerifiedVenueIdentity::name((string) $title), $expected)) {
                    continue;
                }
                $image = $this->meta($html, 'og:image');
                if ($image === null) {
                    continue;
                }
                $this->urls->validate($image, $definition['artwork_hosts'] ?? []);
                $imageHost = strtolower((string) parse_url($image, PHP_URL_HOST));
                if ($deadline - microtime(true) < 1.5) {
                    continue;
                }
                $raster = $fetcher->fetch(['url' => $image, 'allowed_hosts' => [$imageHost],
                    '_timeout' => min(3.0, $deadline - microtime(true) - .2)]);
                $dimensions = @getimagesizefromstring($raster);
                if (! is_array($dimensions) || ($dimensions[0] ?? 0) < 120 || ($dimensions[1] ?? 0) < 120
                    || ! in_array($dimensions['mime'] ?? '', ['image/jpeg', 'image/png', 'image/webp', 'image/avif'], true)) {
                    continue;
                }
                $artwork[$slug] = $image;
                if (($definition['_dry_run'] ?? false) !== true) {
                    Cache::put($key, $image, now()->addDays(30));
                }
            } catch (Throwable) {
                // One missing show image does not invalidate another official announcement.
            }
        }
        $data['_artwork_by_slug'] = $artwork;

        return json_encode($data, JSON_THROW_ON_ERROR);
    }

    public function parse(string $body, string $sourceUrl, array $defaults): array
    {
        $this->issues = [];
        $host = $this->host($defaults, $sourceUrl);
        $zone = (string) ($defaults['timezone'] ?? '');
        if (! in_array($zone, DateTimeZone::listIdentifiers(), true)
            || ! preg_match('/^[A-Z]{2}$/D', (string) ($defaults['country_code'] ?? ''))
            || ! is_array($defaults['verified_venue_identity'] ?? null)
            || ($defaults['verified_venue_identity']['country_code'] ?? null) !== $defaults['country_code']) {
            throw new RuntimeException('The repertoire requires a verified physical venue and timezone.');
        }
        $data = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        if (! is_array($data) || ! is_array($data['events'] ?? null) || ! array_is_list($data['events'])
            || count($data['events']) > 500 || ! is_array($data['_artwork_by_slug'] ?? null)) {
            throw new RuntimeException('The official repertoire feed changed its bounded structure.');
        }
        $futureTitles = [];
        foreach ($data['events'] as $event) {
            if (is_array($event) && $this->futureDate($event['date'] ?? null)
                && ($event['hiddenFromRepertoire'] ?? true) === false
                && ($event['status'] ?? null) === 'open') {
                $futureTitles[VerifiedVenueIdentity::name((string) ($event['title'] ?? ''))] = true;
            }
        }
        unset($futureTitles['']);
        if (count($futureTitles) < 2) {
            throw new RuntimeException('The official repertoire no longer has two distinct future shows.');
        }
        $rows = [];
        foreach ($data['events'] as $event) {
            if (! is_array($event) || ! $this->futureDate($event['date'] ?? null)) {
                continue;
            }
            try {
                $slug = $event['showEvent']['slug'] ?? null;
                $stage = $event['stage'] ?? null;
                $id = $event['repertoireEventId'] ?? null;
                $title = trim((string) ($event['title'] ?? ''));
                if (($event['hiddenFromRepertoire'] ?? true) !== false || ($event['status'] ?? null) !== 'open'
                    || ! is_string($id) || ! preg_match('/^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/iD', $id)
                    || ! is_string($slug) || ! preg_match('/^[a-z0-9][a-z0-9-]{0,100}$/D', $slug)
                    || $title === '' || VerifiedVenueIdentity::name($title) !== VerifiedVenueIdentity::name((string) ($event['showEvent']['title'] ?? ''))
                    || ! is_array($stage) || ($stage['isOtherPlace'] ?? true) !== false
                    || ! is_string($stage['name'] ?? null) || trim($stage['name']) === ''
                    || ! is_int($event['duration'] ?? null) || $event['duration'] < 10 || $event['duration'] > 480) {
                    throw new RuntimeException('An announcement has incomplete or off-venue facts.');
                }
                $image = $data['_artwork_by_slug'][$slug] ?? null;
                if (! is_string($image)) {
                    throw new RuntimeException('The specific show artwork has not been verified yet.');
                }
                $this->urls->validate($image, $defaults['artwork_hosts'] ?? []);
                $start = new DateTimeImmutable($event['date']);
                $end = $start->add(new DateInterval('PT'.$event['duration'].'M'));
                $start = $start->setTimezone(new DateTimeZone($zone));
                $end = $end->setTimezone(new DateTimeZone($zone));
                $detail = 'https://'.$host.'/spektakl/'.$slug;
                $this->urls->validate($detail, [$host]);
                $rows[] = [
                    'id' => $id, 'source_url' => $detail, 'title' => $title,
                    'start_date' => $start->format('Y-m-d\TH:i:sP'),
                    'end_date' => $end->format('Y-m-d\TH:i:sP'), 'timezone' => $zone,
                    'location_type' => 'venue', 'venue_name' => $defaults['verified_venue_identity']['name'],
                    'venue_address' => $defaults['default_venue_address'] ?? null,
                    'city' => $defaults['city'] ?? null, 'country_code' => $defaults['country_code'],
                    'external_ticket_url' => $detail, 'artwork_url' => $image,
                ];
            } catch (Throwable $error) {
                if (count($this->issues) < 20) {
                    $this->issues[] = 'Official repertoire announcement held: '.$error->getMessage();
                }
            }
        }

        return $rows;
    }

    private function host(array $definition, ?string $url = null): string
    {
        $hosts = $definition['allowed_hosts'] ?? [];
        $host = count($hosts) === 1 ? $hosts[0] : null;
        $url ??= $definition['url'] ?? null;
        if (! is_string($host) || ! is_string($url) || $url !== 'https://'.$host.'/api/repertoire') {
            throw new RuntimeException('The repertoire endpoint is not on the one verified official host.');
        }

        return $host;
    }

    private function futureDate(mixed $date): bool
    {
        if (! is_string($date) || ! preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/D', $date)) {
            return false;
        }
        try {
            return (new DateTimeImmutable($date))->getTimestamp() > time();
        } catch (Throwable) {
            return false;
        }
    }

    private function meta(string $html, string $property): ?string
    {
        preg_match_all('~<meta\b[^>]*>~i', $html, $tags);
        foreach ($tags[0] as $tag) {
            if (! preg_match('~\b(?:property|name)=["\']'.preg_quote($property, '~').'["\']~i', $tag)
                || ! preg_match('~\bcontent=["\']([^"\']+)["\']~i', $tag, $match)) {
                continue;
            }
            return html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        return null;
    }
}
