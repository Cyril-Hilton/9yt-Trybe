<?php

namespace App\Services\EventSources;

use JsonException;
use RuntimeException;

class EventFeedParser
{
    private array $reviewIssues = [];

    private array $nextPageUrls = [];

    private int $reviewedExclusions = 0;

    public function reviewedExclusions(): int
    {
        return $this->reviewedExclusions;
    }

    public function nextPageUrls(): array
    {
        return $this->nextPageUrls;
    }

    /** Excluded announcements remain visible to the refresh command for review. */
    public function reviewIssues(): array
    {
        return $this->reviewIssues;
    }

    /** Parse only documented data feeds and Event JSON-LD, never inferred page text. */
    public function parse(string $body, string $format, string $sourceUrl, array $sourceDefaults = []): array
    {
        $this->reviewIssues = [];
        $this->nextPageUrls = [];
        $this->reviewedExclusions = 0;
        if (strlen($body) > EventSourceFetcher::MAX_BYTES) {
            throw new RuntimeException('The import is too large.');
        }
        try {
            if ($format === 'egotickets-public') {
                $adapter = app(EgoticketsPublicCalendar::class);
                $events = $adapter->parse($body, $sourceDefaults);
                $this->reviewIssues = $adapter->reviewIssues();
                $this->nextPageUrls = $adapter->nextPageUrls();
                $this->reviewedExclusions = $adapter->reviewedExclusions();
            } elseif (in_array($format, ['white-rock-public', 'guildhall-trust-public'], true)) {
                $adapter = app(WhiteRockPublicCalendar::class);
                $events = $adapter->parse($body, $sourceUrl, $sourceDefaults);
                $this->reviewIssues = $adapter->reviewIssues();
                $this->reviewedExclusions = count($this->reviewIssues);
            } elseif ($format === 'zalgirio-webflow') {
                $adapter = app(ZalgirioArenaCalendar::class);
                $events = $adapter->parse($body, $sourceUrl, $sourceDefaults);
                $this->reviewIssues = $adapter->reviewIssues();
                $this->nextPageUrls = $adapter->nextPageUrls();
                $this->reviewedExclusions = count($this->reviewIssues);
            } elseif ($format === 'riviera-webflow') {
                $adapter = app(RivieraTheatreCalendar::class);
                $events = $adapter->parse($body, $sourceUrl, $sourceDefaults);
                $this->reviewIssues = $adapter->reviewIssues();
                $this->reviewedExclusions = count($this->reviewIssues);
            } elseif ($format === 'anklam-rsc') {
                $adapter = app(AnklamTheatreCalendar::class);
                $events = $adapter->parse($body, $sourceUrl, $sourceDefaults);
                $this->reviewIssues = $adapter->reviewIssues();
                $this->reviewedExclusions = count($this->reviewIssues);
            } elseif ($format === 'pumpwerk-public') {
                $adapter = app(PumpwerkCalendar::class);
                $events = $adapter->parse($body, $sourceUrl, $sourceDefaults);
                $this->reviewIssues = $adapter->reviewIssues();
                $this->reviewedExclusions = count($this->reviewIssues);
            } elseif ($format === 'silverbird-weekly') {
                $adapter = app(SilverbirdWeeklyCinema::class);
                $events = $adapter->parse($body, $sourceUrl, $sourceDefaults);
                $this->reviewIssues = $adapter->reviewIssues();
                $this->reviewedExclusions = count($this->reviewIssues);
            } elseif ($format === 'cine-glauber-public') {
                $adapter = app(CineGlauberRochaCalendar::class);
                $events = $adapter->parse($body, $sourceUrl, $sourceDefaults);
                $this->reviewIssues = $adapter->reviewIssues();
                $this->reviewedExclusions = count($this->reviewIssues);
            } elseif ($format === 'cine-moon-public') {
                $adapter = app(CineMoonScreenings::class);
                $events = $adapter->parse($body, $sourceUrl, $sourceDefaults);
                $this->reviewIssues = $adapter->reviewIssues();
                $this->reviewedExclusions = count($this->reviewIssues);
            } elseif ($format === 'shanklin-public') {
                $adapter = app(ShanklinTheatreCalendar::class);
                $events = $adapter->parse($body, $sourceUrl, $sourceDefaults);
                $this->reviewIssues = $adapter->reviewIssues();
                $this->reviewedExclusions = count($this->reviewIssues);
            } elseif ($format === 'zenith-caen-public') {
                $adapter = app(ZenithCaenCalendar::class);
                $events = $adapter->parse($body, $sourceUrl, $sourceDefaults);
                $this->reviewIssues = $adapter->reviewIssues();
                $this->reviewedExclusions = count($this->reviewIssues);
            } elseif ($format === 'casa-da-musica-public') {
                $adapter = app(CasaDaMusicaCalendar::class);
                $events = $adapter->parse($body, $sourceUrl, $sourceDefaults);
                $this->reviewIssues = $adapter->reviewIssues();
                $this->nextPageUrls = $adapter->nextPageUrls();
                $this->reviewedExclusions = count($this->reviewIssues);
            } elseif ($format === 'hubber-venue-public') {
                $adapter = app(HubberVenueCalendar::class);
                $events = $adapter->parse($body, $sourceUrl, $sourceDefaults);
                $this->reviewIssues = $adapter->reviewIssues();
                $this->nextPageUrls = $adapter->nextPageUrls();
                $this->reviewedExclusions = count($this->reviewIssues);
            } elseif ($format === 'mc93-public') {
                $adapter = app(Mc93Calendar::class);
                $events = $adapter->parse($body, $sourceUrl, $sourceDefaults);
                $this->reviewIssues = $adapter->reviewIssues();
                $this->reviewedExclusions = count($this->reviewIssues);
            } elseif ($format === 'tnp-villeurbanne-public') {
                $adapter = app(TnpVilleurbanneCalendar::class);
                $events = $adapter->parse($body, $sourceUrl, $sourceDefaults);
                $this->reviewIssues = $adapter->reviewIssues();
                $this->reviewedExclusions = count($this->reviewIssues);
            } elseif ($format === 'afas-live-public') {
                $adapter = app(AfasLiveCalendar::class);
                $events = $adapter->parse($body, $sourceUrl, $sourceDefaults);
                $this->reviewIssues = $adapter->reviewIssues();
                $this->reviewedExclusions = count($this->reviewIssues);
            } elseif ($format === 'esplanade-huayi-public') {
                $adapter = app(EsplanadeHuayiCalendar::class);
                $events = $adapter->parse($body, $sourceUrl, $sourceDefaults);
                $this->reviewIssues = $adapter->reviewIssues();
                $this->reviewedExclusions = count($this->reviewIssues);
            } elseif ($format === 'rockhal-luxembourg-public') {
                $adapter = app(RockhalLuxembourgCalendar::class);
                $events = $adapter->parse($body, $sourceUrl, $sourceDefaults);
                $this->reviewIssues = $adapter->reviewIssues();
                $this->reviewedExclusions = count($this->reviewIssues);
            } elseif ($format === 'gam-santiago-public') {
                $adapter = app(GamSantiagoCalendar::class);
                $events = $adapter->parse($body, $sourceUrl, $sourceDefaults);
                $this->reviewIssues = $adapter->reviewIssues();
                $this->reviewedExclusions = count($this->reviewIssues);
            } elseif ($format === 'haus-beda-public') {
                $adapter = app(HausBedaCalendar::class);
                $events = $adapter->parse($body, $sourceUrl, $sourceDefaults);
                $this->reviewIssues = $adapter->reviewIssues();
                $this->reviewedExclusions = count($this->reviewIssues);
            } elseif ($format === 'melkweg-amsterdam-public') {
                $adapter = app(MelkwegAmsterdamCalendar::class);
                $events = $adapter->parse($body, $sourceUrl, $sourceDefaults);
                $this->reviewIssues = $adapter->reviewIssues();
                $this->reviewedExclusions = count($this->reviewIssues);
            } elseif ($format === 'movistar-arena-public') {
                $adapter = app(MovistarArenaMadridCalendar::class);
                $events = $adapter->parse($body, $sourceUrl, $sourceDefaults);
                $this->reviewIssues = $adapter->reviewIssues();
                $this->reviewedExclusions = $adapter->reviewedExclusions();
            } elseif ($format === 'arena-guadalajara-public') {
                $adapter = app(ArenaGuadalajaraCalendar::class);
                $events = $adapter->parse($body, $sourceUrl, $sourceDefaults);
                $this->reviewIssues = $adapter->reviewIssues();
                $this->reviewedExclusions = count($this->reviewIssues);
            } elseif ($format === 'etihad-arena-public') {
                $adapter = app(EtihadArenaCalendar::class);
                $events = $adapter->parse($body, $sourceUrl, $sourceDefaults);
                $this->reviewIssues = $adapter->reviewIssues();
                $this->reviewedExclusions = $adapter->reviewedExclusions();
            } elseif ($format === 'grandwest-public') {
                $adapter = app(GrandWestCalendar::class);
                $events = $adapter->parse($body, $sourceUrl, $sourceDefaults);
                $this->reviewIssues = $adapter->reviewIssues();
                $this->reviewedExclusions = count($this->reviewIssues);
            } elseif ($format === 'verified-spektrix-venue') {
                $adapter = app(VerifiedSpektrixVenueCalendar::class);
                $events = $adapter->parse($body, $sourceUrl, $sourceDefaults);
                $this->reviewIssues = $adapter->reviewIssues();
                $this->nextPageUrls = $adapter->nextPageUrls();
                $this->reviewedExclusions = $adapter->reviewedExclusions();
            } elseif ($format === 'georgia-theatre-axs') {
                $adapter = app(GeorgiaTheatreCalendar::class);
                $events = $adapter->parse($body, $sourceUrl, $sourceDefaults);
                $this->reviewIssues = $adapter->reviewIssues();
                $this->reviewedExclusions = count($this->reviewIssues);
            } elseif ($format === 'qncc-public') {
                $adapter = app(QnccCalendar::class);
                $events = $adapter->parse($body, $sourceUrl, $sourceDefaults);
                $this->reviewIssues = $adapter->reviewIssues();
                $this->reviewedExclusions = count($this->reviewIssues);
            } elseif ($format === 'cow-palace-public') {
                $adapter = app(CowPalaceCalendar::class);
                $events = $adapter->parse($body, $sourceUrl, $sourceDefaults);
                $this->reviewIssues = $adapter->reviewIssues();
                $this->reviewedExclusions = count($this->reviewIssues);
            } elseif ($format === 'tennessee-theatre-public') {
                $adapter = app(TennesseeTheatreCalendar::class);
                $events = $adapter->parse($body, $sourceUrl, $sourceDefaults);
                $this->reviewIssues = $adapter->reviewIssues();
                $this->reviewedExclusions = count($this->reviewIssues);
            } elseif ($format === 'alamodome-public') {
                $adapter = app(AlamodomeCalendar::class);
                $events = $adapter->parse($body, $sourceUrl, $sourceDefaults);
                $this->reviewIssues = $adapter->reviewIssues();
                $this->reviewedExclusions = count($this->reviewIssues);
            } elseif ($format === 'cineamo-programme') {
                $adapter = app(CineamoCalendar::class);
                $events = $adapter->parse($body, $sourceUrl, $sourceDefaults);
                $this->reviewIssues = $adapter->reviewIssues();
                $this->reviewedExclusions = count($this->reviewIssues);
            } elseif ($format === 'frida-cinema-public') {
                $adapter = app(FridaCinemaCalendar::class);
                $events = $adapter->parse($body, $sourceUrl, $sourceDefaults);
                $this->reviewIssues = $adapter->reviewIssues();
                $this->reviewedExclusions = count($this->reviewIssues);
            } elseif ($format === 'filmhaus-sb-public') {
                $adapter = app(FilmhausSaarbrueckenCalendar::class);
                $events = $adapter->parse($body, $sourceUrl, $sourceDefaults);
                $this->reviewIssues = $adapter->reviewIssues();
                $this->reviewedExclusions = count($this->reviewIssues);
            } elseif ($format === 'cinesala-programme') {
                $adapter = app(CinesalaProgramme::class);
                $events = $adapter->parse($body, $sourceUrl, $sourceDefaults);
                $this->reviewIssues = $adapter->reviewIssues();
                $this->reviewedExclusions = count($this->reviewIssues);
            } elseif ($format === 'reine-blanche-public') {
                $adapter = app(ReineBlancheCalendar::class);
                $events = $adapter->parse($body, $sourceUrl, $sourceDefaults);
                $this->reviewIssues = $adapter->reviewIssues();
                $this->reviewedExclusions = count($this->reviewIssues);
            } elseif ($format === 'tanglewood-public') {
                $events = app(TanglewoodCalendar::class)->parse($body, $sourceUrl, $sourceDefaults);
            } elseif ($format === 'sub-rooms-public') {
                $events = app(SubRoomsCalendar::class)->parse($body, $sourceUrl, $sourceDefaults);
            } elseif ($format === 'aeg-official-calendar') {
                $adapter = app(AegOfficialCalendar::class);
                $events = $adapter->parse($body, $sourceUrl, $sourceDefaults);
                $this->reviewIssues = $adapter->reviewIssues();
                $this->reviewedExclusions = count($this->reviewIssues);
            } elseif ($format === 'horseshoe-public') {
                $adapter = app(HorseshoePublicCalendar::class);
                $events = $adapter->parse($body, $sourceUrl, $sourceDefaults);
                $this->reviewIssues = $adapter->reviewIssues();
                $this->reviewedExclusions = $adapter->reviewedExclusions();
            } elseif ($format === 'heartfelt-public') {
                $adapter = app(HeartfeltPublicCalendar::class);
                $events = $adapter->parse($body, $sourceDefaults);
                $this->reviewIssues = $adapter->reviewIssues();
                $this->reviewedExclusions = $adapter->reviewedExclusions();
            } elseif ($format === 'teapp-public') {
                $adapter = app(TeappPublicRepertoire::class);
                $events = $adapter->parse($body, $sourceUrl, $sourceDefaults);
                $this->reviewIssues = $adapter->reviewIssues();
                $this->reviewedExclusions = count($this->reviewIssues);
            } elseif ($format === 'act-calendar') {
                $adapter = app(ArtsCultureTrustCalendar::class);
                $events = $adapter->parse($body, $sourceUrl, $sourceDefaults);
                $this->reviewIssues = $adapter->reviewIssues();
                $this->reviewedExclusions = count($this->reviewIssues);
            } elseif ($format === 'grianan-public') {
                $adapter = app(GriananPublicCalendar::class);
                $events = $adapter->parse($body, $sourceUrl, $sourceDefaults);
                $this->reviewIssues = $adapter->reviewIssues();
                $this->reviewedExclusions = count($this->reviewIssues);
            } elseif ($format === 'vendelbohus-public') {
                $adapter = app(VendelbohusPublicCalendar::class);
                $events = $adapter->parse($body, $sourceUrl, $sourceDefaults);
                $this->reviewIssues = $adapter->reviewIssues();
                $this->reviewedExclusions = count($this->reviewIssues);
            } elseif ($format === 'ottawa-little-theatre-public') {
                $adapter = app(OttawaLittleTheatreCalendar::class);
                $events = $adapter->parse($body, $sourceUrl, $sourceDefaults);
                $this->reviewIssues = $adapter->reviewIssues();
                $this->reviewedExclusions = count($this->reviewIssues);
            } elseif ($format === 'three-arena-public') {
                $adapter = app(ThreeArenaPublicCalendar::class);
                $events = $adapter->parse($body, $sourceUrl, $sourceDefaults);
                $this->reviewIssues = $adapter->reviewIssues();
                $this->reviewedExclusions = count($this->reviewIssues);
            } elseif ($format === 'national-concert-hall-public') {
                $adapter = app(NationalConcertHallCalendar::class);
                $events = $adapter->parse($body, $sourceUrl, $sourceDefaults);
                $this->reviewIssues = $adapter->reviewIssues();
                $this->reviewedExclusions = count($this->reviewIssues);
            } elseif ($format === 'music-hall-portsmouth-public') {
                $adapter = app(MusicHallPortsmouthCalendar::class);
                $events = $adapter->parse($body, $sourceUrl, $sourceDefaults);
                $this->reviewIssues = $adapter->reviewIssues();
                $this->reviewedExclusions = count($this->reviewIssues);
            } elseif ($format === 'somerville-theatre-public') {
                $adapter = app(SomervilleTheatreCalendar::class);
                $events = $adapter->parse($body, $sourceUrl, $sourceDefaults);
                $this->reviewIssues = $adapter->reviewIssues();
                $this->reviewedExclusions = count($this->reviewIssues);
            } elseif ($format === 'mayo-arts-public') {
                $adapter = app(MayoArtsCalendar::class);
                $events = $adapter->parse($body, $sourceUrl, $sourceDefaults);
                $this->reviewIssues = $adapter->reviewIssues();
                $this->reviewedExclusions = count($this->reviewIssues);
            } elseif ($format === 'bamberg-marionette-public') {
                $adapter = app(BambergMarionetteCalendar::class);
                $events = $adapter->parse($body, $sourceUrl, $sourceDefaults);
                $this->reviewIssues = $adapter->reviewIssues();
                $this->reviewedExclusions = count($this->reviewIssues);
            } elseif ($format === 'finlandia-hall-public') {
                $adapter = app(FinlandiaHallCalendar::class);
                $events = $adapter->parse($body, $sourceUrl, $sourceDefaults);
                $this->reviewIssues = $adapter->reviewIssues();
                $this->reviewedExclusions = count($this->reviewIssues);
            } elseif ($format === 'city-recital-hall-public') {
                $adapter = app(CityRecitalHallCalendar::class);
                $events = $adapter->parse($body, $sourceUrl, $sourceDefaults);
                $this->reviewIssues = $adapter->reviewIssues();
                $this->reviewedExclusions = count($this->reviewIssues);
            } elseif ($format === 'hota-music-public') {
                $adapter = app(HotaMusicCalendar::class);
                $events = $adapter->parse($body, $sourceUrl, $sourceDefaults);
                $this->reviewIssues = $adapter->reviewIssues();
                $this->nextPageUrls = $adapter->nextPageUrls();
                $this->reviewedExclusions = count($this->reviewIssues);
            } elseif ($format === 'auditorio-nacional-public') {
                $adapter = app(AuditorioNacionalCalendar::class);
                $events = $adapter->parse($body, $sourceUrl, $sourceDefaults);
                $this->reviewIssues = $adapter->reviewIssues();
                $this->nextPageUrls = $adapter->nextPageUrls();
                $this->reviewedExclusions = count($this->reviewIssues);
            } elseif ($format === 'teatro-colon-public') {
                $adapter = app(TeatroColonCalendar::class);
                $events = $adapter->parse($body, $sourceUrl, $sourceDefaults);
                $this->reviewIssues = $adapter->reviewIssues();
                $this->nextPageUrls = $adapter->nextPageUrls();
                $this->reviewedExclusions = count($this->reviewIssues);
            } elseif ($format === 'bridgeworks-public') {
                $adapter = app(BridgeworksCalendar::class);
                $events = $adapter->parse($body, $sourceUrl, $sourceDefaults);
                $this->reviewIssues = $adapter->reviewIssues();
                $this->reviewedExclusions = count($this->reviewIssues);
            } elseif ($format === 'helsinki-city-theatre-public') {
                $adapter = app(HelsinkiCityTheatreCalendar::class);
                $events = $adapter->parse($body, $sourceUrl, $sourceDefaults);
                $this->reviewIssues = $adapter->reviewIssues();
                $this->reviewedExclusions = count($this->reviewIssues);
            } elseif ($format === 'oslo-concert-hall-public') {
                $adapter = app(OsloConcertHallCalendar::class);
                $events = $adapter->parse($body, $sourceUrl, $sourceDefaults);
                $this->reviewIssues = $adapter->reviewIssues();
                $this->reviewedExclusions = count($this->reviewIssues);
            } elseif ($format === 'grieghallen-public') {
                $adapter = app(GrieghallenCalendar::class);
                $events = $adapter->parse($body, $sourceUrl, $sourceDefaults);
                $this->reviewIssues = $adapter->reviewIssues();
                $this->reviewedExclusions = count($this->reviewIssues);
            } elseif ($format === 'st-giles-public') {
                $adapter = app(StGilesCalendar::class);
                $events = $adapter->parse($body, $sourceUrl, $sourceDefaults);
                $this->reviewIssues = $adapter->reviewIssues();
                $this->reviewedExclusions = count($this->reviewIssues);
            } elseif ($format === 'squarespace-venue-json') {
                $adapter = app(SquarespaceVenueJsonCalendar::class);
                $events = $adapter->parse($body, $sourceUrl, $sourceDefaults);
                $this->reviewIssues = $adapter->reviewIssues();
                $this->reviewedExclusions = count($this->reviewIssues);
            } elseif ($format === 'universal-sydney-public') {
                $adapter = app(UniversalSydneyCalendar::class);
                $events = $adapter->parse($body, $sourceUrl, $sourceDefaults);
                $this->reviewIssues = $adapter->reviewIssues();
                $this->reviewedExclusions = count($this->reviewIssues);
            } elseif ($format === 'veetickets-public') {
                $adapter = app(VeeticketsPublicCalendar::class);
                $events = $adapter->parse($body, $sourceDefaults);
                $this->reviewIssues = $adapter->reviewIssues();
            } elseif ($format === 'gplus-public') {
                $events = app(GplusPublicCalendar::class)->parse($body, $sourceDefaults);
            } elseif ($format === 'tribe-rest') {
                $adapter = app(TribeRestCalendar::class);
                $events = $adapter->parse($body, $sourceUrl, $sourceDefaults);
                $this->reviewIssues = $adapter->reviewIssues();
                $this->nextPageUrls = $adapter->nextPageUrls();
                $this->reviewedExclusions = count($this->reviewIssues);
            } elseif ($format === 'porgy-public') {
                $adapter = app(PorgyPublicCalendar::class);
                $events = $adapter->parse($body, $sourceUrl, $sourceDefaults);
                $this->reviewIssues = $adapter->reviewIssues();
                $this->reviewedExclusions = count($this->reviewIssues);
            } elseif ($format === 'phoenix-public') {
                $adapter = app(TheaterPhoenixCalendar::class);
                $events = $adapter->parse($body, $sourceUrl, $sourceDefaults);
                $this->reviewIssues = $adapter->reviewIssues();
                $this->reviewedExclusions = count($this->reviewIssues);
            } elseif ($format === 'ics') {
                $events = $this->icalendar($body, $sourceDefaults);
            } elseif ($format === 'moshtix') {
                $events = $this->moshtix(json_decode($body, true, 32, JSON_THROW_ON_ERROR), $sourceDefaults);
            } elseif ($format === 'json') {
                $decoded = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
                $events = is_array($decoded) ? ($decoded['events'] ?? $decoded) : null;
                if (! is_array($events) || ! array_is_list($events)) {
                    throw new RuntimeException('A JSON feed must contain an events array.');
                }
            } else {
                if (! in_array($format, ['jsonld', 'eventon'], true)) {
                    throw new RuntimeException('Unsupported event feed format.');
                }
                $sourceDefaults['match_wall_timezone'] = $format === 'eventon' || ($sourceDefaults['match_wall_timezone'] ?? false) === true;
                $documents = [];
                if (str_starts_with(ltrim($body), '<')) {
                    preg_match_all('~<script\b[^>]*\btype\s*=\s*[\'"]application/ld\+json[\'"][^>]*>(.*?)</script\s*>~is', $body, $matches);
                    foreach ($matches[1] as $json) {
                        // Empty CMS placeholders carry no event claims. Keep
                        // rejecting malformed blocks that contain data.
                        if (trim($json) === '') {
                            continue;
                        }
                        try {
                            $documents[] = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
                        } catch (JsonException $exception) {
                            // A few official sites entity-escape quotation marks
                            // inside JSON strings (for example \&quot;). Decode
                            // that one representation, then require valid JSON.
                            if (! str_contains($json, '&quot;') && ! str_contains($json, '&#34;')) {
                                throw $exception;
                            }
                            $documents[] = json_decode(html_entity_decode($json, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                                true, 32, JSON_THROW_ON_ERROR);
                        }
                    }
                } else {
                    $documents[] = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
                }
                $events = [];
                foreach ($documents as $document) {
                    $references = [];
                    $this->jsonLdReferences($document, $references);
                    $this->collectJsonLdEvents($document, $events, $sourceUrl, $sourceDefaults, $references);
                }
                // Sites sometimes publish the same announcement in both
                // formats. Prefer JSON-LD and use microdata only when it has
                // no usable Event, avoiding duplicate imported identities.
                if ($events === [] && str_starts_with(ltrim($body), '<')) {
                    foreach (app(StructuredMicrodata::class)->documents($body) as $document) {
                        $this->collectJsonLdEvents($document, $events, $sourceUrl, $sourceDefaults);
                    }
                }
                if ($events === [] && $this->reviewIssues === []) {
                    throw new RuntimeException('No structured Event announcements were found.');
                }
                // Squarespace can announce an HTTP static1 image in JSON-LD
                // while publishing the same file over HTTPS in the page. Only
                // substitute an exact site-ID and filename match found in this
                // official document. The source verifier still has to prove
                // the HTTPS raster and sign its host/path before import.
                if (str_contains($body, 'images.squarespace-cdn.com/content/v1/')) {
                    foreach ($events as &$event) {
                        $replacement = $this->squarespaceArtworkFromPage($body, $event['artwork_url'] ?? null);
                        if ($replacement !== null) {
                            $event['artwork_url'] = $replacement;
                        }
                    }
                    unset($event);
                }
            }
        } catch (JsonException $exception) {
            throw new RuntimeException('The source contains invalid JSON.', 0, $exception);
        }

        // Some official venue pages use one page @id for several explicitly
        // dated occurrences. Keep every date stable across refreshes; never
        // let the first occurrence's ID be reused for a later date. This is
        // limited to verified local-time calendars or a detail URL attested
        // by an official index. Identical dates with conflicting facts remain
        // duplicate IDs for importer review.
        if ($format === 'jsonld' && (($sourceDefaults['allow_local_datetime'] ?? false) === true
            || is_string($sourceDefaults['only_source_url'] ?? null))) {
            $groups = [];
            foreach ($events as $index => $event) {
                if (is_string($event['id'] ?? null) && is_string($event['start_date'] ?? null)) {
                    $groups[$event['id']][] = $index;
                }
            }
            foreach ($groups as $id => $indexes) {
                if (count($indexes) < 2) {
                    continue;
                }
                $dates = array_map(fn ($index) => substr($events[$index]['start_date'], 0, 19), $indexes);
                if (count(array_unique($dates)) !== count($dates)) {
                    continue;
                }
                foreach ($indexes as $index) {
                    $events[$index]['id'] = 'occurrence-'.hash('sha256', $id."\n".substr($events[$index]['start_date'], 0, 19));
                }
            }
        }

        if ($format === 'jsonld' && is_string($sourceDefaults['only_source_url'] ?? null)) {
            // Some official detail pages embed a sitewide Event list beside
            // their own announcement. A verified index supplies the exact
            // detail URL; retain only Events claiming that page before the
            // per-page limit. Other shows belong to their own linked pages.
            $detailUrl = $this->canonicalDetailUrl($sourceDefaults['only_source_url']);
            $events = array_values(array_filter($events, fn ($event) =>
                is_string($event['source_url'] ?? null)
                && $this->canonicalDetailUrl($event['source_url']) === $detailUrl));
        }

        $limit = min(1000, max(1, (int) config('event_sources.max_events_per_source', 200)));
        if (count($events) > $limit) {
            throw new RuntimeException("The source exceeds its {$limit} event limit.");
        }

        $this->reviewedExclusions = max($this->reviewedExclusions, count($this->reviewIssues));

        return array_values(array_filter($events, function ($event) use ($sourceDefaults) {
            if (in_array((string) ($event['id'] ?? ''), $sourceDefaults['excluded_event_ids'] ?? [], true)) {
                $this->reviewIssues[] = 'Announcement excluded by the configured source identity review rule.';
                $this->reviewedExclusions++;

                return false;
            }
            foreach (['id' => 191, 'title' => 191, 'source_url' => 2048, 'artwork_url' => 2048, 'external_ticket_url' => 500] as $field => $limit) {
                if (isset($event[$field]) && mb_strlen((string) $event[$field]) > $limit) {
                    $this->reviewIssues[] = 'Announcement excluded: '.$field.' exceeds the '.$limit.' character limit; original value was not truncated.';
                    $this->reviewedExclusions++;

                    return false;
                }
            }
            foreach ($sourceDefaults['exclude_patterns'] ?? [] as $pattern) {
                if (preg_match($pattern, (string) ($event['title'] ?? '')) === 1) {
                    $this->reviewIssues[] = 'Announcement excluded by the configured non-event/closure review rule.';
                    $this->reviewedExclusions++;

                    return false;
                }
            }

            return true;
        }));
    }

    private function collectJsonLdEvents(mixed $node, array &$events, string $sourceUrl, array $sourceDefaults,
        array $references = [], ?array $presentedMovie = null): void
    {
        if (! is_array($node)) {
            return;
        }
        $types = (array) ($node['@type'] ?? []);
        if (in_array('Movie', $types, true) && is_string($node['@id'] ?? null)
            && is_string($node['name'] ?? null) && trim($node['name']) !== '') {
            $presentedMovie = $node;
        }
        // An official Movie document can put each dated showing in subjectOf.
        // Inherit its named work only when the ScreeningEvent explicitly points
        // back to that same @id; do not invent titles for unrelated events.
        if (in_array('ScreeningEvent', $types, true) && empty($node['name'])
            && is_array($presentedMovie) && ($node['workPresented']['@id'] ?? null) === ($presentedMovie['@id'] ?? null)) {
            $node['name'] = $presentedMovie['name'];
            $node['image'] ??= $presentedMovie['image'] ?? null;
            $node['description'] ??= $presentedMovie['description'] ?? null;
        }
        $isEvent = collect($types)->contains(function ($type) {
            if (! is_string($type)) {
                return false;
            }
            $type = preg_replace('~^https?://schema\.org/~', '', $type);

            return in_array($type, ['Event', 'MusicEvent', 'DanceEvent', 'SocialEvent', 'SportsEvent', 'Festival', 'ComedyEvent', 'TheaterEvent', 'ScreeningEvent', 'EducationEvent', 'BusinessEvent', 'ExhibitionEvent', 'FoodEvent', 'LiteraryEvent', 'VisualArtsEvent'], true);
        });
        if ($isEvent) {
            try {
                $timezone = $node['eventSchedule']['scheduleTimezone'] ?? $sourceDefaults['timezone'] ?? 'UTC';
                $start = $this->announcedDate($node['startDate'] ?? '', $timezone, $sourceDefaults['match_wall_timezone'] ?? false, $sourceDefaults['allow_local_datetime'] ?? false);
                $end = isset($node['endDate']) && $node['endDate'] !== '' ? $this->announcedDate($node['endDate'], $timezone, $sourceDefaults['match_wall_timezone'] ?? false, $sourceDefaults['allow_local_datetime'] ?? false) : substr($start, 0, 10);
                // A timestamp repeated verbatim as endDate announces no
                // duration. Keep the start time and mark the end as unknown;
                // do not invent an event length or reject an otherwise dated
                // official announcement.
                if (strlen($start) > 10 && $end === $start) {
                    $end = substr($start, 0, 10);
                }
            } catch (\InvalidArgumentException $exception) {
                $this->reviewIssues[] = 'Announcement excluded: '.$exception->getMessage();

                return;
            }
            $location = $node['location'] ?? [];
            $location = is_array($location) && array_is_list($location) ? ($location[0] ?? []) : $location;
            $location = is_array($location) ? $location : [];
            $locationId = $location['@id'] ?? null;
            if (is_string($locationId) && ! isset($location['name']) && isset($references[$locationId])) {
                // Only dereference a named Place from this very JSON-LD
                // document. Never fetch an external @id as event evidence.
                $location = $references[$locationId];
            }
            $address = $location['address'] ?? [];
            $offer = $node['offers'] ?? [];
            $offer = is_array($offer) && array_is_list($offer) ? ($offer[0] ?? []) : $offer;
            $image = $node['image'] ?? null;
            $image = is_array($image) ? ($image['url'] ?? $image[0] ?? null) : $image;
            $country = is_array($address) ? ($address['addressCountry'] ?? null) : null;
            $country = is_array($country) ? ($country['identifier'] ?? $country['name'] ?? null) : $country;
            $url = $node['url'] ?? $sourceUrl;
            $events[] = [
                'id' => $this->boundedEventId($node['@id'] ?? $node['identifier'] ?? $node['url']
                    ?? 'page-'.hash('sha256', $sourceUrl."\n".$this->plainText($node['name'] ?? '')."\n".$start)),
                'source_url' => $this->encodedUrl($url),
                'title' => $this->plainText($node['name'] ?? ''),
                'summary' => is_string($node['description'] ?? null) ? mb_substr(trim(strip_tags($node['description'])), 0, 500) : null,
                'start_date' => $start,
                'end_date' => $end,
                'end_time_to_be_confirmed' => strlen($end) === 10,
                'timezone' => $timezone,
                'location_type' => in_array('VirtualLocation', (array) ($location['@type'] ?? []), true) ? 'online' : 'venue',
                'venue_name' => $location['name'] ?? null,
                'venue_address' => is_array($address) ? implode(', ', array_filter(array_intersect_key($address, array_flip(['streetAddress', 'addressLocality', 'addressRegion', 'postalCode'])))) : $address,
                'venue_latitude' => $location['geo']['latitude'] ?? null,
                'venue_longitude' => $location['geo']['longitude'] ?? null,
                'country_code' => is_string($country) && strlen($country) === 2 ? $country : ($sourceDefaults['country_code'] ?? null),
                'announced_country' => is_scalar($country) ? (string) $country : null,
                'city' => (is_array($address) ? ($address['addressLocality'] ?? null) : null) ?? $sourceDefaults['city'] ?? null,
                'region' => is_array($address) ? ($address['addressRegion'] ?? null) : null,
                'online_link' => $location['url'] ?? null,
                'external_ticket_url' => is_array($offer) && isset($offer['url']) ? $this->encodedUrl($offer['url']) : null,
                // Official pages sometimes publish an HTTP image URL even though
                // their CDN serves HTTPS. The source host policy still decides
                // whether the upgraded URL is trusted for import.
                'artwork_url' => is_string($image) ? $this->httpsArtworkUrl($this->absolutePublisherArtwork($this->encodedUrl($image), $sourceUrl)) : null,
                'event_status' => $node['eventStatus'] ?? null,
            ];

            return;
        }
        foreach ($node as $child) {
            if (is_array($child)) {
                    $this->collectJsonLdEvents($child, $events, $sourceUrl, $sourceDefaults, $references, $presentedMovie);
            }
        }
    }

    /** Preserve exact identity without truncating a publisher's long URL or ID. */
    private function boundedEventId(mixed $id): mixed
    {
        return is_string($id) && mb_strlen($id) > 191
            ? 'sha256-'.hash('sha256', $id)
            : $id;
    }

    private function jsonLdReferences(mixed $node, array &$references): void
    {
        if (! is_array($node)) {
            return;
        }
        $id = $node['@id'] ?? null;
        if (is_string($id) && strlen($id) <= 2048 && is_string($node['name'] ?? null)
            && isset($node['address']) && is_array($node['address'])
            && collect((array) ($node['@type'] ?? []))->contains(fn ($type) => is_string($type)
                && in_array(preg_replace('~^https?://schema\.org/~', '', $type),
                    ['Place', 'LocalBusiness', 'MovieTheater', 'PerformingArtsTheater', 'MusicVenue', 'EventVenue', 'StadiumOrArena'], true))) {
            $references[$id] = $node;
        }
        foreach ($node as $child) {
            if (is_array($child)) {
                $this->jsonLdReferences($child, $references);
            }
        }
    }

    private function plainText(mixed $value): string
    {
        $text = html_entity_decode(is_string($value) ? $value : '', ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(preg_replace('/\s+/u', ' ', strip_tags(preg_replace('~<(?:br\b[^>]*|/p)>~i', ' ', $text))));
    }

    /** Encode literal Unicode/space path characters once; preserve existing % escapes. */
    private function encodedUrl(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        return preg_replace_callback('/[^\x21-\x7E]/u', fn ($match) => rawurlencode($match[0]), $value);
    }

    private function httpsArtworkUrl(?string $url): ?string
    {
        return $url !== null && str_starts_with($url, 'http://')
            ? 'https://'.substr($url, 7)
            : $url;
    }

    /** An official Event image may use a root-relative URL on the same publisher. */
    private function absolutePublisherArtwork(?string $image, string $sourceUrl): ?string
    {
        if ($image === null || ! str_starts_with($image, '/') || str_starts_with($image, '//')) {
            return $image;
        }
        $host = parse_url($sourceUrl, PHP_URL_HOST);

        return is_string($host) && $host !== '' ? 'https://'.$host.$image : $image;
    }

    /** Exact detail path and query, with only the publisher's www alias folded. */
    private function canonicalDetailUrl(string $url): string
    {
        $url = rtrim(explode('#', $url, 2)[0], '/');

        return preg_replace('~^https://www\.~i', 'https://', $url);
    }

    private function squarespaceArtworkFromPage(string $body, mixed $artworkUrl): ?string
    {
        if (! is_string($artworkUrl)
            || ! preg_match('~^https://static1\.squarespace\.com/static/([a-f0-9]{24})/(?:[^/?]+/)+([^/?]+)(?:\?.*)?$~iD', $artworkUrl, $old)) {
            return null;
        }
        $site = preg_quote($old[1], '~');
        $file = preg_quote($old[2], '~');
        if (! preg_match('~https://images\.squarespace-cdn\.com/content/v1/'.$site.'/[a-f0-9-]{36}/'.$file.'(?=[?"\'<>\s])~i', $body, $match)) {
            return null;
        }

        return $match[0];
    }

    private function announcedDate(mixed $value, string $timezone, bool $matchWallTimezone = false, bool $allowLocalDateTime = false): string
    {
        if (! is_string($value)) {
            throw new \InvalidArgumentException('An explicit announcement date is required.');
        }
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $date)) {
            if (! checkdate((int) $date[2], (int) $date[3], (int) $date[1])) {
                throw new \InvalidArgumentException('Invalid announced calendar date.');
            }

            return $value;
        }
        if ($allowLocalDateTime && preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(?::\d{2})?$/D', $value)) {
            $local = str_replace('T', ' ', strlen($value) === 16 ? $value.':00' : $value);

            return $this->localDate($local, $timezone);
        }
        // Official JSON-LD commonly emits UTC milliseconds (for example
        // 18:30:00.000Z). They carry the same event second and offset.
        if (! preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})T(\d{1,2}):(\d{2})(?::(\d{2}))?(?:\.\d{1,9})?(Z|[+-](?:\d{1,2}:\d{2}|\d{4}))$/D', $value, $m)) {
            throw new \InvalidArgumentException('An explicit timestamp with an offset is required.');
        }
        if (! checkdate((int) $m[2], (int) $m[3], (int) $m[1]) || (int) $m[4] > 23 || (int) $m[5] > 59 || (int) ($m[6] ?: 0) > 59) {
            throw new \InvalidArgumentException('Invalid announced timestamp.');
        }
        $offset = $m[7];
        if ($offset !== 'Z') {
            if (! str_contains($offset, ':')) {
                $offset = substr($offset, 0, 3).':'.substr($offset, 3);
            }
            [$hours, $minutes] = explode(':', substr($offset, 1));
            if ((int) $hours > 14 || (int) $minutes > 59 || ((int) $hours === 14 && (int) $minutes !== 0)) {
                throw new \InvalidArgumentException('Invalid announced UTC offset.');
            }
            $offset = $offset[0].sprintf('%02d:%02d', $hours, $minutes);
        }
        $canonical = sprintf('%04d-%02d-%02dT%02d:%02d:%02d', $m[1], $m[2], $m[3], $m[4], $m[5], $m[6] ?: 0).$offset;
        $date = new \DateTimeImmutable($canonical);
        if ($matchWallTimezone) {
            $zone = $this->timezone($timezone);
            if ($date->setTimezone($zone)->format('Y-m-d H:i:s P') !== $date->format('Y-m-d H:i:s P')) {
                throw new \InvalidArgumentException('Published offset conflicts with the configured local timezone; needs date review.');
            }
        }

        return $canonical;
    }

    private function timezone(string $timezone): \DateTimeZone
    {
        if (! in_array($timezone, \DateTimeZone::listIdentifiers(), true)) {
            throw new \InvalidArgumentException('A vetted IANA timezone is required.');
        }

        return new \DateTimeZone($timezone);
    }

    /** Resolve a stated local wall time only when it has exactly one real UTC instant. */
    private function localDate(string $value, string $timezone): string
    {
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})$/D', $value, $m)
            || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1]) || (int) $m[4] > 23 || (int) $m[5] > 59 || (int) $m[6] > 59) {
            throw new \InvalidArgumentException('Invalid explicitly announced local date/time.');
        }
        $zone = $this->timezone($timezone);
        $nominal = (new \DateTimeImmutable($value, new \DateTimeZone('UTC')))->getTimestamp();
        $offsets = array_unique(array_column($zone->getTransitions($nominal - 172800, $nominal + 172800), 'offset'));
        $possible = [];
        foreach ($offsets as $offset) {
            $candidate = (new \DateTimeImmutable('@'.($nominal - $offset)))->setTimezone($zone);
            if ($candidate->format('Y-m-d H:i:s') === $value) {
                $possible[$candidate->getTimestamp()] = $candidate;
            }
        }
        if (count($possible) !== 1) {
            throw new \InvalidArgumentException('Ambiguous or nonexistent DST wall time requires an explicitly announced offset.');
        }

        return reset($possible)->format('Y-m-d\TH:i:sP');
    }

    private function moshtix(mixed $document, array $defaults): array
    {
        $items = is_array($document) ? ($document['rss']['channel']['item'] ?? null) : null;
        if (! is_array($items) || ! array_is_list($items)) {
            throw new RuntimeException('Moshtix feed requires an rss.channel.item array.');
        }
        if (count($items) > min(1000, max(1, (int) config('event_sources.max_events_per_source', 200)))) {
            throw new RuntimeException('Moshtix feed exceeds the event limit.');
        }
        $events = [];
        foreach ($items as $item) {
            try {
                if (! is_array($item)) {
                    throw new \InvalidArgumentException('Each Moshtix announcement must be an object.');
                }
                $timezone = $defaults['timezone'] ?? '';
                $dates = [];
                foreach (['start' => 'moshtix:eventstartdatetime', 'end' => 'moshtix:eventfinishdatetime'] as $key => $field) {
                    if (empty($item[$field]) && $key === 'end') {
                        continue;
                    }
                    $text = $item[$field] ?? '';
                    $date = \DateTimeImmutable::createFromFormat('!D, d M Y H:i', $text, new \DateTimeZone('UTC'));
                    $errors = \DateTimeImmutable::getLastErrors();
                    if (! $date || ($errors !== false && ($errors['warning_count'] || $errors['error_count'])) || $date->format('D, d M Y H:i') !== $text) {
                        throw new \InvalidArgumentException('Invalid Moshtix announcement date.');
                    }
                    $dates[$key] = $this->localDate($date->format('Y-m-d H:i:s'), $timezone);
                }
                $events[] = [
                    'id' => $item['moshtix:eventid'] ?? null, 'source_url' => $this->encodedUrl($item['link'] ?? null),
                    'title' => $this->plainText($item['title'] ?? ''), 'summary' => $this->plainText($item['description'] ?? '') ?: null,
                    'start_date' => $dates['start'], 'end_date' => $dates['end'] ?? substr($dates['start'], 0, 10),
                    'end_time_to_be_confirmed' => ! isset($dates['end']), 'timezone' => $timezone,
                    'location_type' => 'venue', 'venue_name' => $item['moshtix:venuetitle'] ?? null,
                    'venue_address' => implode(', ', array_filter(array_map(fn ($key) => $item[$key] ?? null, ['moshtix:venueaddress', 'moshtix:venueaddress2', 'moshtix:venuesuburb', 'moshtix:venuestate', 'moshtix:venuePostcode']))),
                    'country_code' => $defaults['country_code'] ?? null, 'city' => $item['moshtix:venuecity'] ?? $defaults['city'] ?? $item['moshtix:venuesuburb'] ?? null,
                    'region' => $item['moshtix:venuestate'] ?? null, 'artwork_url' => $this->encodedUrl($item['enclosure']['@url'] ?? null),
                    'external_ticket_url' => $this->encodedUrl($item['moshtix:webbookingurl'] ?? $item['link'] ?? null),
                    'event_status' => match ($item['moshtix:eventstatus'] ?? '') {
                        'live', 'scheduled' => 'scheduled',
                        'cancelled' => 'cancelled',
                        default => throw new \InvalidArgumentException('Unconfirmed Moshtix event status requires review.'),
                    },
                ];
            } catch (\InvalidArgumentException $exception) {
                $this->reviewIssues[] = 'Moshtix announcement excluded: '.$exception->getMessage();
            }
        }

        return $events;
    }

    private function icalendar(string $body, array $defaults): array
    {
        if (! str_contains($body, 'BEGIN:VCALENDAR') || ! preg_match('/END:VCALENDAR\s*$/D', $body) || str_contains($body, "\0")) {
            throw new RuntimeException('Invalid public iCalendar feed.');
        }
        $body = preg_replace('/\r?\n[ \t]/', '', $body);
        preg_match_all('/BEGIN:VEVENT\r?\n(.*?)\r?\nEND:VEVENT/s', $body, $matches);
        // Official organizer calendars can retain years of expired entries.
        // Bound the raw scan separately, then apply the normal event limit to
        // the future, complete entries returned below.
        $rawLimit = ($defaults['organizer_calendar'] ?? false) === true
            ? 1500 : min(1000, max(1, (int) config('event_sources.max_events_per_source', 200)));
        if (count($matches[1]) > $rawLimit) {
            throw new RuntimeException('iCalendar exceeds the event limit.');
        }
        preg_match('/^X-WR-CALNAME:(.*)$/m', $body, $calendarName);
        $events = [];
        foreach ($matches[1] as $block) {
            try {
                $properties = [];
                foreach (preg_split('/\r?\n/', $block) as $line) {
                    $quoted = false;
                    for ($i = 0; $i < strlen($line); $i++) {
                        if ($line[$i] === '"') {
                            $quoted = ! $quoted;
                        }
                        if ($line[$i] === ':' && ! $quoted) {
                            break;
                        }
                    }
                    if ($i >= strlen($line)) {
                        continue;
                    }
                    $parts = explode(';', substr($line, 0, $i));
                    $name = strtoupper(array_shift($parts));
                    $parameters = [];
                    foreach ($parts as $part) {
                        [$key, $value] = array_pad(explode('=', $part, 2), 2, '');
                        $parameters[strtoupper($key)] = trim($value, '"');
                    }
                    $properties[$name][] = ['value' => substr($line, $i + 1), 'parameters' => $parameters];
                }
                if (isset($properties['RRULE']) || isset($properties['RDATE'])) {
                    throw new \InvalidArgumentException('Unexpanded recurrence rules require review; no extra dates were invented.');
                }
                foreach (['UID', 'DTSTART', 'DTEND'] as $key) {
                    if (count($properties[$key] ?? []) > 1) {
                        throw new \InvalidArgumentException('Conflicting repeated iCalendar date or ID fields.');
                    }
                }
                if (($defaults['organizer_calendar'] ?? false) === true) {
                    $hasZone = static fn (array $item): bool => isset($item['parameters']['TZID'])
                        || str_ends_with((string) ($item['value'] ?? ''), 'Z');
                    if (! isset($properties['DTSTART'][0], $properties['DTEND'][0])
                        || ! $hasZone($properties['DTSTART'][0]) || ! $hasZone($properties['DTEND'][0])) {
                        $this->reviewIssues[] = 'Organizer announcement lacks an explicit timezone or end time.';
                        continue;
                    }
                }
                $timezone = $defaults['timezone'] ?? '';
                $start = $this->icalendarDate($properties['DTSTART'][0] ?? [], $timezone);
                $end = isset($properties['DTEND']) ? $this->icalendarDate($properties['DTEND'][0], $timezone) : substr($start, 0, 10);
                if (strlen($start) === 10 && isset($properties['DTEND']) && strlen($end) === 10) {
                    // RFC 5545 all-day DTEND is exclusive; the app stores an inclusive date bound.
                    $end = (new \DateTimeImmutable($end))->modify('-1 day')->format('Y-m-d');
                }
                if (($defaults['organizer_calendar'] ?? false) === true
                    && (strlen($start) === 10 || strlen($end) === 10 || strtotime($end) <= time())) {
                    continue; // No invented clock time or expired organizer listings.
                }
                $value = fn ($key) => $this->icalendarText($properties[$key][0]['value'] ?? '');
                $includedCategories = $defaults['include_categories'] ?? [];
                if (($defaults['organizer_calendar'] ?? false) === true && $includedCategories !== []) {
                    $category = mb_strtolower(trim($value('CATEGORIES')));
                    $allowed = array_map(static fn ($item) => mb_strtolower(trim((string) $item)), $includedCategories);
                    if (! in_array($category, $allowed, true)) {
                        $this->reviewedExclusions++;
                        if (! in_array('Announcement category is outside this source\'s reviewed event scope.', $this->reviewIssues, true)) {
                            $this->reviewIssues[] = 'Announcement category is outside this source\'s reviewed event scope.';
                        }
                        continue;
                    }
                }
                $geo = explode(';', $value('GEO'));
                $attachment = $properties['ATTACH'][0]['value'] ?? null;
                $organizer = ($defaults['organizer_calendar'] ?? false) === true;
                $anchor = $defaults['organizer_geo_anchor'] ?? null;
                if ($organizer && is_array($anchor) && (! is_numeric($geo[0] ?? null) || ! is_numeric($geo[1] ?? null)
                    || VerifiedVenueIdentity::distance((float) $anchor['latitude'], (float) $anchor['longitude'],
                        (float) $geo[0], (float) $geo[1]) > 100)) {
                    $this->reviewIssues[] = 'Organizer announcement is outside the verified local area or lacks coordinates.';
                    continue;
                }
                $location = trim($value('LOCATION'));
                if ($organizer && ($location === '' || preg_match('~^(?:https?://|tbd$|online$|virtual$|zoom$)~i', $location))) {
                    $this->reviewIssues[] = 'Organizer calendar announcement needs a physical venue review.';
                    continue;
                }
                $requiredLocation = $defaults['organizer_required_location_prefix'] ?? null;
                if ($organizer && is_string($requiredLocation) && $requiredLocation !== ''
                    && ! str_starts_with(mb_strtolower($location), mb_strtolower($requiredLocation))) {
                    $this->reviewedExclusions++;
                    $this->reviewIssues[] = 'Announcement location does not match the reviewed organizer venue.';
                    continue;
                }
                $sourceUrl = $this->encodedUrl($value('URL'));
                if ($organizer && is_string($sourceUrl) && str_starts_with($sourceUrl, 'http://')) {
                    $sourceUrl = 'https://'.substr($sourceUrl, 7);
                }
                if ($organizer && (! is_string($sourceUrl) || ! in_array(strtolower((string) parse_url($sourceUrl, PHP_URL_HOST)), $defaults['allowed_hosts'] ?? [], true))) {
                    $this->reviewIssues[] = 'Organizer calendar announcement needs a same-origin official URL.';
                    continue;
                }
                $events[] = [
                    'id' => $value('UID'), 'source_url' => $organizer ? $sourceUrl : $this->encodedUrl($value('URL')), 'title' => $this->plainText($value('SUMMARY')),
                    'summary' => mb_substr($this->plainText($value('DESCRIPTION')), 0, 500) ?: null,
                    'start_date' => $start, 'end_date' => $end, 'end_time_to_be_confirmed' => strlen($end) === 10,
                    'timezone' => $timezone, 'location_type' => 'venue', 'venue_name' => $organizer ? ($defaults['venue_name'] ?? trim(explode(',', $location, 2)[0])) : ($defaults['venue_name'] ?? trim($calendarName[1] ?? '') ?: null),
                    'venue_address' => $location ?: null, 'venue_latitude' => $geo[0] !== '' ? $geo[0] : null, 'venue_longitude' => $geo[1] ?? null,
                    'country_code' => $defaults['country_code'] ?? null, 'city' => $defaults['city'] ?? null,
                    'artwork_url' => is_string($attachment) ? $this->encodedUrl($attachment) : null,
                    'external_ticket_url' => $organizer ? $sourceUrl : $this->encodedUrl($value('URL')),
                    'event_status' => $value('STATUS') === 'CANCELLED' ? 'cancelled' : 'scheduled',
                ];
            } catch (\InvalidArgumentException $exception) {
                $this->reviewIssues[] = 'iCalendar announcement excluded: '.$exception->getMessage();
            }
        }

        return $events;
    }

    private function icalendarText(string $value): string
    {
        return preg_replace_callback('/\\\\([nN,;\\\\])/', fn ($m) => in_array($m[1], ['n', 'N'], true) ? "\n" : $m[1], trim($value));
    }

    private function icalendarDate(array $property, string $timezone): string
    {
        $value = $property['value'] ?? '';
        $parameters = $property['parameters'] ?? [];
        if (($parameters['VALUE'] ?? '') === 'DATE') {
            if (! preg_match('/^(\d{4})(\d{2})(\d{2})$/D', $value, $m)) {
                throw new \InvalidArgumentException('Invalid iCalendar date.');
            }

            return $this->announcedDate($m[1].'-'.$m[2].'-'.$m[3], $timezone);
        }
        if (! preg_match('/^(\d{4})(\d{2})(\d{2})T(\d{2})(\d{2})(\d{2})(Z?)$/D', $value, $m)) {
            throw new \InvalidArgumentException('Invalid iCalendar timestamp.');
        }
        $local = $m[1].'-'.$m[2].'-'.$m[3].' '.$m[4].':'.$m[5].':'.$m[6];
        if ($m[7] === 'Z') {
            return $this->announcedDate(str_replace(' ', 'T', $local).'Z', $timezone);
        }
        $zone = $parameters['TZID'] ?? $timezone;
        if (preg_match('/^UTC([+-])(\d{1,2})(?::(\d{2}))?$/D', $zone, $offset)) {
            return $this->announcedDate(str_replace(' ', 'T', $local).$offset[1].sprintf('%02d:%02d', $offset[2], $offset[3] ?? 0), $timezone, true);
        }
        if ($zone !== $timezone) {
            throw new \InvalidArgumentException('iCalendar timezone differs from the vetted source timezone.');
        }

        return $this->localDate($local, $timezone);
    }
}
