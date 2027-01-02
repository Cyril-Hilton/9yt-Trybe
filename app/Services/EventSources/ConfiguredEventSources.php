<?php

namespace App\Services\EventSources;

use App\Models\EventSource;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

class ConfiguredEventSources
{
    public function definition(string $key): array
    {
        $definition = config("event_sources.sources.{$key}");
        if (! is_array($definition)) {
            $definition = app(DiscoveredSourceTrust::class)->definitions()[$key] ?? null;
        }
        if (! preg_match('/^[a-z0-9][a-z0-9_-]{0,99}$/D', $key) || ! is_array($definition)) {
            throw new InvalidArgumentException('Unknown source key. Configure this source before importing it.');
        }
        if (! in_array($definition['format'] ?? 'json', ['json', 'jsonld', 'venue-index-jsonld', 'venue-index-rows-jsonld', 'venue-jsonld-calendar', 'eventon', 'ics', 'moshtix', 'gplus-public', 'veetickets-public', 'egotickets-public', 'white-rock-public', 'guildhall-trust-public', 'zalgirio-webflow', 'riviera-webflow', 'anklam-rsc', 'pumpwerk-public', 'silverbird-weekly', 'shanklin-public', 'zenith-caen-public', 'casa-da-musica-public', 'hubber-venue-public', 'mc93-public', 'tnp-villeurbanne-public', 'movistar-arena-public', 'arena-guadalajara-public', 'etihad-arena-public', 'grandwest-public', 'verified-spektrix-venue', 'georgia-theatre-axs', 'qncc-public', 'hota-music-public', 'auditorio-nacional-public', 'teatro-colon-public', 'afas-live-public', 'esplanade-huayi-public', 'rockhal-luxembourg-public', 'gam-santiago-public', 'haus-beda-public', 'melkweg-amsterdam-public', 'cine-glauber-public', 'cine-moon-public', 'cow-palace-public', 'tennessee-theatre-public', 'alamodome-public', 'cineamo-programme', 'frida-cinema-public', 'filmhaus-sb-public', 'cinesala-programme', 'reine-blanche-public', 'tanglewood-public', 'sub-rooms-public', 'city-recital-hall-public', 'aeg-official-calendar', 'heartfelt-public', 'horseshoe-public', 'tribe-rest', 'porgy-public', 'phoenix-public', 'teapp-public', 'act-calendar', 'grianan-public', 'vendelbohus-public', 'ottawa-little-theatre-public', 'three-arena-public', 'national-concert-hall-public', 'music-hall-portsmouth-public', 'somerville-theatre-public', 'mayo-arts-public', 'bamberg-marionette-public', 'finlandia-hall-public', 'bridgeworks-public', 'helsinki-city-theatre-public', 'oslo-concert-hall-public', 'grieghallen-public', 'st-giles-public', 'squarespace-venue-json', 'universal-sydney-public'], true)) {
            throw new InvalidArgumentException('Unsupported event source format.');
        }
        if (in_array($definition['format'] ?? 'json', ['eventon', 'ics', 'moshtix', 'gplus-public', 'veetickets-public', 'egotickets-public', 'white-rock-public', 'guildhall-trust-public', 'zalgirio-webflow', 'riviera-webflow', 'anklam-rsc', 'pumpwerk-public', 'silverbird-weekly', 'shanklin-public', 'zenith-caen-public', 'casa-da-musica-public', 'hubber-venue-public', 'mc93-public', 'tnp-villeurbanne-public', 'movistar-arena-public', 'arena-guadalajara-public', 'etihad-arena-public', 'grandwest-public', 'verified-spektrix-venue', 'georgia-theatre-axs', 'qncc-public', 'hota-music-public', 'auditorio-nacional-public', 'teatro-colon-public', 'afas-live-public', 'esplanade-huayi-public', 'rockhal-luxembourg-public', 'gam-santiago-public', 'haus-beda-public', 'melkweg-amsterdam-public', 'cine-glauber-public', 'cine-moon-public', 'cow-palace-public', 'tennessee-theatre-public', 'alamodome-public', 'cineamo-programme', 'frida-cinema-public', 'filmhaus-sb-public', 'cinesala-programme', 'reine-blanche-public', 'tanglewood-public', 'sub-rooms-public', 'city-recital-hall-public', 'aeg-official-calendar', 'heartfelt-public', 'horseshoe-public', 'tribe-rest', 'porgy-public', 'phoenix-public', 'teapp-public', 'act-calendar', 'grianan-public', 'vendelbohus-public', 'ottawa-little-theatre-public', 'three-arena-public', 'national-concert-hall-public', 'music-hall-portsmouth-public', 'somerville-theatre-public', 'mayo-arts-public', 'bamberg-marionette-public', 'finlandia-hall-public', 'bridgeworks-public', 'helsinki-city-theatre-public', 'oslo-concert-hall-public', 'grieghallen-public', 'st-giles-public', 'squarespace-venue-json', 'universal-sydney-public'], true)
            && (! in_array($definition['default_timezone'] ?? '', \DateTimeZone::listIdentifiers(), true)
                || ! preg_match('/^[A-Z]{2}$/D', $definition['default_country_code'] ?? ''))) {
            throw new InvalidArgumentException('This adapter requires a vetted IANA timezone and two-letter country default.');
        }
        if (($definition['allow_local_datetime'] ?? false) === true
            && (! in_array($definition['default_timezone'] ?? '', \DateTimeZone::listIdentifiers(), true)
                || ! in_array($definition['format'] ?? '', ['venue-index-jsonld', 'venue-index-rows-jsonld', 'venue-jsonld-calendar'], true))) {
            throw new InvalidArgumentException('Local JSON-LD timestamps require a vetted venue timezone and calendar index.');
        }
        $patterns = $definition['exclude_patterns'] ?? [];
        $categories = $definition['include_categories'] ?? [];
        if (! is_array($categories) || ! array_is_list($categories) || count($categories) > 20) {
            throw new InvalidArgumentException('A source may configure at most twenty included categories.');
        }
        foreach ($categories as $category) {
            if (! is_string($category) || $category === '' || mb_strlen($category) > 80 || preg_match('/[\x00-\x1F]/', $category)) {
                throw new InvalidArgumentException('Included source categories must be bounded text.');
            }
        }
        if (array_key_exists('organizer_required_location_prefix', $definition)) {
            $prefix = $definition['organizer_required_location_prefix'];
            if (($definition['format'] ?? null) !== 'ics' || ($definition['organizer_calendar'] ?? false) !== true
                || ! is_string($prefix) || trim($prefix) === '' || mb_strlen($prefix) > 200
                || preg_match('/[\x00-\x1F]/', $prefix)) {
                throw new InvalidArgumentException('A required organizer venue address must be bounded and used only with a reviewed iCalendar.');
            }
        }
        $excludedIds = $definition['excluded_event_ids'] ?? [];
        if (! is_array($excludedIds) || ! array_is_list($excludedIds) || count($excludedIds) > 200) {
            throw new InvalidArgumentException('A source may configure at most two hundred reviewed identity exclusions.');
        }
        foreach ($excludedIds as $id) {
            if (! is_string($id) || $id === '' || mb_strlen($id) > 191 || preg_match('/[\x00-\x1F]/', $id)) {
                throw new InvalidArgumentException('Reviewed source identity exclusions must be bounded strings.');
            }
        }
        if (! is_array($patterns) || count($patterns) > 10) {
            throw new InvalidArgumentException('A source may configure at most ten exclusion rules.');
        }
        foreach ($patterns as $pattern) {
            if (! is_string($pattern) || strlen($pattern) > 200 || @preg_match($pattern, '') === false) {
                throw new InvalidArgumentException('Source exclusion patterns must be valid bounded regular expressions.');
            }
        }
        app(SourceUrlPolicy::class)->validate((string) ($definition['url'] ?? ''), $definition['allowed_hosts'] ?? []);

        return $definition;
    }

    public function model(string $key, bool $persist = true): EventSource
    {
        $definition = $this->definition($key);
        $verifiedAt = isset($definition['verified_at']) ? CarbonImmutable::parse($definition['verified_at']) : null;
        $attributes = [
            'name' => $definition['name'] ?? $key,
            'url' => $definition['url'],
            'format' => $definition['format'] ?? 'json',
            'enabled' => (bool) ($definition['enabled'] ?? false),
            'is_official' => (bool) ($definition['official'] ?? false),
            'auto_publish' => (bool) ($definition['auto_publish'] ?? false),
            'verified_at' => $verifiedAt,
        ];

        if (! $persist) {
            return new EventSource(['key' => $key, ...$attributes]);
        }

        return EventSource::updateOrCreate(['key' => $key], $attributes);
    }

    public function enabledKeys(): array
    {
        $definitions = array_replace(app(DiscoveredSourceTrust::class)->definitions(), config('event_sources.sources', []));

        return array_keys(array_filter($definitions, fn ($source) => ! empty($source['enabled']) && ($source['fetch_enabled'] ?? true)));
    }
}
