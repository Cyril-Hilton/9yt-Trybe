<?php

namespace App\Services\EventSources;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class EventSourceFetcher
{
    public const MAX_BYTES = 2_000_000;

    public function __construct(private SourceUrlPolicy $urls, private PublicHostResolver $resolver) {}

    public function fetch(array $definition): string
    {
        if (($definition['programme_adapter'] ?? null) === 'mood-weekly-reviewed-v1' && ($definition['url'] ?? null) === MoodWeeklyProgramme::URL) {
            return json_encode(['events' => app(MoodWeeklyProgramme::class)->fetch($definition)], JSON_THROW_ON_ERROR);
        }
        if (($definition['format'] ?? '') === 'egotickets-public') {
            return app(EgoticketsPublicCalendar::class)->fetch($definition, $this);
        }
        if (($definition['format'] ?? '') === 'mc93-public') {
            return app(Mc93Calendar::class)->fetch($definition, $this);
        }
        if (($definition['format'] ?? '') === 'tnp-villeurbanne-public') {
            return app(TnpVilleurbanneCalendar::class)->fetch($definition, $this);
        }
        if (($definition['format'] ?? '') === 'afas-live-public') {
            return app(AfasLiveCalendar::class)->fetch($definition, $this);
        }
        if (($definition['format'] ?? '') === 'esplanade-huayi-public') {
            return app(EsplanadeHuayiCalendar::class)->fetch($definition, $this);
        }
        if (($definition['format'] ?? '') === 'rockhal-luxembourg-public') {
            return app(RockhalLuxembourgCalendar::class)->fetch($definition, $this);
        }
        if (($definition['format'] ?? '') === 'gam-santiago-public') {
            return app(GamSantiagoCalendar::class)->fetch($definition, $this);
        }
        if (($definition['format'] ?? '') === 'haus-beda-public') {
            return app(HausBedaCalendar::class)->fetch($definition, $this);
        }
        if (($definition['format'] ?? '') === 'cine-moon-public') {
            return app(CineMoonScreenings::class)->fetch($definition, $this);
        }
        if (($definition['format'] ?? '') === 'melkweg-amsterdam-public') {
            return app(MelkwegAmsterdamCalendar::class)->fetch($definition, $this);
        }
        if (($definition['format'] ?? '') === 'movistar-arena-public') {
            return app(MovistarArenaMadridCalendar::class)->fetch($definition, $this);
        }
        if (($definition['format'] ?? '') === 'arena-guadalajara-public') {
            return app(ArenaGuadalajaraCalendar::class)->fetch($definition, $this);
        }
        if (($definition['format'] ?? '') === 'etihad-arena-public') {
            return app(EtihadArenaCalendar::class)->fetch($definition, $this);
        }
        if (($definition['format'] ?? '') === 'grandwest-public') {
            return app(GrandWestCalendar::class)->fetch($definition, $this);
        }
        if (($definition['format'] ?? '') === 'verified-spektrix-venue') {
            return app(VerifiedSpektrixVenueCalendar::class)->fetch($definition, $this);
        }
        if (($definition['format'] ?? '') === 'hota-music-public') {
            return app(HotaMusicCalendar::class)->fetch($definition, $this);
        }
        if (($definition['format'] ?? '') === 'auditorio-nacional-public') {
            return app(AuditorioNacionalCalendar::class)->fetch($definition, $this);
        }
        if (($definition['format'] ?? '') === 'teatro-colon-public') {
            return app(TeatroColonCalendar::class)->fetch($definition, $this);
        }
        if (($definition['format'] ?? '') === 'georgia-theatre-axs') {
            return app(GeorgiaTheatreCalendar::class)->fetch($definition, $this);
        }
        if (($definition['format'] ?? '') === 'qncc-public') {
            return app(QnccCalendar::class)->fetch($definition, $this);
        }
        if (($definition['format'] ?? '') === 'cow-palace-public') {
            return app(CowPalaceCalendar::class)->fetch($definition, $this);
        }
        if (($definition['format'] ?? '') === 'tennessee-theatre-public') {
            return app(TennesseeTheatreCalendar::class)->fetch($definition, $this);
        }
        if (($definition['format'] ?? '') === 'alamodome-public') {
            return app(AlamodomeCalendar::class)->fetch($definition, $this);
        }
        if (($definition['format'] ?? '') === 'frida-cinema-public') {
            return app(FridaCinemaCalendar::class)->fetch($definition, $this);
        }
        if (($definition['format'] ?? '') === 'filmhaus-sb-public') {
            return app(FilmhausSaarbrueckenCalendar::class)->fetch($definition, $this);
        }
        if (($definition['format'] ?? '') === 'cinesala-programme') {
            return app(CinesalaProgramme::class)->fetch($definition, $this);
        }
        if (($definition['format'] ?? '') === 'reine-blanche-public') {
            return app(ReineBlancheCalendar::class)->fetch($definition, $this);
        }
        if (($definition['format'] ?? '') === 'tanglewood-public') {
            return app(TanglewoodCalendar::class)->fetch($definition, $this);
        }
        if (($definition['format'] ?? '') === 'sub-rooms-public') {
            return app(SubRoomsCalendar::class)->fetch($definition, $this);
        }
        if (($definition['format'] ?? '') === 'aeg-official-calendar') {
            return app(AegOfficialCalendar::class)->fetch($definition, $this);
        }
        if (in_array($definition['format'] ?? '', ['white-rock-public', 'guildhall-trust-public'], true)) {
            $definition['url'] = app(WhiteRockPublicCalendar::class)->endpoint($definition);
        }
        if (($definition['format'] ?? '') === 'heartfelt-public') {
            return app(HeartfeltPublicCalendar::class)->fetch($definition, $this);
        }
        if (($definition['format'] ?? '') === 'teapp-public') {
            return app(TeappPublicRepertoire::class)->fetch($definition, $this);
        }
        if (($definition['format'] ?? '') === 'grianan-public') {
            return app(GriananPublicCalendar::class)->fetch($definition, $this);
        }
        if (($definition['format'] ?? '') === 'vendelbohus-public') {
            return app(VendelbohusPublicCalendar::class)->fetch($definition, $this);
        }
        if (($definition['format'] ?? '') === 'ottawa-little-theatre-public') {
            return app(OttawaLittleTheatreCalendar::class)->fetch($definition, $this);
        }
        if (($definition['format'] ?? '') === 'helsinki-city-theatre-public') {
            return app(HelsinkiCityTheatreCalendar::class)->fetch($definition, $this);
        }
        if (($definition['format'] ?? '') === 'three-arena-public') {
            return app(ThreeArenaPublicCalendar::class)->fetch($definition, $this);
        }
        if (($definition['format'] ?? '') === 'national-concert-hall-public') {
            return app(NationalConcertHallCalendar::class)->fetch($definition, $this);
        }
        if (($definition['format'] ?? '') === 'music-hall-portsmouth-public') {
            return app(MusicHallPortsmouthCalendar::class)->fetch($definition, $this);
        }
        $started = microtime(true);
        $budget = min(20.0, max(0.1, (float) ($definition['_timeout'] ?? 20)));
        $gplus = ($definition['format'] ?? '') === 'gplus-public';
        if ($gplus && ! app(GplusPublicCalendar::class)->accepts($definition['url'])) {
            throw new RuntimeException('The public G+ adapter only accepts its official source origin.');
        }
        $url = $this->urls->validate($gplus ? GplusPublicCalendar::ENDPOINT : $definition['url'], $gplus ? ['firestore.googleapis.com'] : ($definition['allowed_hosts'] ?? []));
        $host = parse_url($url, PHP_URL_HOST);
        $addresses = $this->resolver->resolve($host);
        $cooldownKey = 'events:source-provider-cooldown:'.hash('sha256', strtolower($host).'|'.(parse_url($url, PHP_URL_PATH) ?: '/'));
        $retryAt = (int) Cache::get($cooldownKey, 0);
        if ($retryAt > now()->getTimestamp()) {
            throw new SourceProviderCooldown($retryAt);
        }
        if (! defined('CURLOPT_RESOLVE')) {
            throw new RuntimeException('Secure source fetching requires the PHP cURL extension.');
        }
        $address = $addresses[0];
        $address = str_contains($address, ':') ? "[{$address}]" : $address;
        $remaining = $budget - (microtime(true) - $started);
        if ($remaining <= 0) {
            throw new RuntimeException('Source fetch budget exhausted during DNS resolution.');
        }

        $request = Http::connectTimeout(min(5, $remaining))->timeout($remaining)
            ->withHeaders(['Accept' => 'application/json, application/ld+json, text/calendar;q=0.9, text/html;q=0.8', 'User-Agent' => '9ytTrybe-OfficialCalendar/1.0'])
            ->withOptions([
                'allow_redirects' => false,
                'proxy' => '',
                'verify' => true,
                'curl' => [CURLOPT_RESOLVE => ["{$host}:443:{$address}"]],
                'on_headers' => function ($response) {
                    if ((int) $response->getHeaderLine('Content-Length') > self::MAX_BYTES) {
                        throw new RuntimeException('The source response is too large.');
                    }
                },
                'progress' => function ($downloadSize, $downloaded) {
                    if ($downloaded > self::MAX_BYTES || $downloadSize > self::MAX_BYTES) {
                        throw new RuntimeException('The source response is too large.');
                    }
                },
            ]);
        $response = $gplus ? $request->post($url, app(GplusPublicCalendar::class)->query()) : $request->get($url);
        $body = $response->body();
        // Some publishers answer a calendar request with a 200 HTML bot
        // challenge. Treat that as blocked access, not an empty/invalid feed,
        // and do not keep probing a site that explicitly challenged us.
        if (strcasecmp(trim((string) $response->header('cf-mitigated')), 'challenge') === 0
            || preg_match('~<title>\s*(?:Attention Required!|Just a moment\.{0,3})\s*\|\s*Cloudflare\s*</title>~i', $body)) {
            Cache::put($cooldownKey, now()->addHours(6)->getTimestamp(), now()->addHours(6));
            throw new RuntimeException('The official source presented an access challenge; publisher access needs review.');
        }
        if (! $response->successful()) {
            if (in_array($response->status(), [429, 503], true)) {
                $delay = $response->status() === 429 ? 3600 : 300;
                $header = trim((string) $response->header('Retry-After'));
                if (ctype_digit($header)) {
                    $delay = (int) $header;
                } elseif ($header !== '') {
                    $date = \DateTimeImmutable::createFromFormat(\DateTimeInterface::RFC7231, $header, new \DateTimeZone('UTC'));
                    if ($date && $date->format(\DateTimeInterface::RFC7231) === $header) {
                        $delay = $date->getTimestamp() - now()->getTimestamp();
                    }
                }
                Cache::put($cooldownKey, now()->getTimestamp() + max(60, min(86400, $delay)), now()->addDay());
            }
            if (in_array($response->status(), [301, 302, 303, 307, 308], true) && is_string($response->header('Location'))) {
                throw new SourceRedirect($response->status(), $response->header('Location'));
            }
            throw new RuntimeException('Source returned HTTP '.$response->status().'; redirects are not followed.');
        }
        if ($body === '') {
            Cache::put($cooldownKey, now()->addMinutes(30)->getTimestamp(), now()->addMinutes(30));
            throw new RuntimeException('The official source returned an empty response; publisher access needs review.');
        }
        if (strlen($body) > self::MAX_BYTES) {
            throw new RuntimeException('The source response is too large.');
        }

        return $body;
    }
}
