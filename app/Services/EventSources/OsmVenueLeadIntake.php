<?php

namespace App\Services\EventSources;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

/** An OSM website tag is a lead, never an attested official event source. */
class OsmVenueLeadIntake
{
    private const EXTRACT_URL = 'https://download.geofabrik.de/africa/cape-verde-latest.osm.pbf';

    private const LICENSE_URL = 'https://www.openstreetmap.org/copyright';

    private const CATEGORIES = ['amenity=theatre', 'amenity=cinema', 'amenity=arts_centre',
        'amenity=nightclub', 'amenity=bar', 'amenity=pub', 'leisure=stadium',
        'tourism=hotel', 'tourism=resort'];

    public function __construct(private VenueCalendarVerifier $verifier) {}

    public function import(): array
    {
        $report = ['status' => 'disabled', 'download_requests' => 0, 'inserted' => 0, 'already_known' => 0, 'invalid' => 0];
        if (! config('osm_venue_leads.enabled', false)) {
            return $report;
        }
        $date = now()->utc()->toDateString();
        $requestKey = 'osm-venue-leads:downloads:'.$date;
        $requestLimit = min(2, max(1, (int) config('osm_venue_leads.daily_download_limit', 2)));
        if ((int) Cache::get($requestKey, 0) >= $requestLimit) {
            return [...$report, 'status' => 'download_quota_reached'];
        }
        // The command lock serializes the reservation and prevents duplicate downloads.
        Cache::add($requestKey, 0, now()->addDays(2));
        Cache::increment($requestKey);
        $report['download_requests'] = 1;
        $directory = storage_path('app/private/osm-venue-leads');
        if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException('Cannot create private lead directory.');
        }
        $output = $directory.'/cv-'.$date.'.jsonl';
        $process = new Process([(string) config('osm_venue_leads.python', 'python3'), base_path('scripts/operations/osm_venue_leads.py'),
            '--country', 'CV', '--output', $output, '--max-leads', '100', '--max-bytes', '20000000', '--max-seconds', '90']);
        $process->setTimeout(130);
        $process->run();
        if (! $process->isSuccessful()) {
            throw new RuntimeException('Bounded OSM extract failed: '.mb_substr(trim($process->getErrorOutput()), 0, 200));
        }
        $file = fopen($output, 'rb');
        if ($file === false) {
            throw new RuntimeException('Extract output was not readable.');
        }
        try {
            $manifest = json_decode((string) fgets($file), true, 32, JSON_THROW_ON_ERROR)['manifest'] ?? null;
            if (! is_array($manifest) || ($manifest['source_url'] ?? '') !== self::EXTRACT_URL
                || ($manifest['country_code'] ?? '') !== 'CV' || ($manifest['license'] ?? '') !== 'ODbL-1.0'
                || ($manifest['license_url'] ?? '') !== self::LICENSE_URL
                || ! preg_match('/^[a-f0-9]{64}$/D', (string) ($manifest['extract_sha256'] ?? ''))
                || ($manifest['status'] ?? '') !== 'unverified_leads_only'
                || (int) ($manifest['candidate_hosts'] ?? 0) > 100) {
                throw new RuntimeException('Extract provenance was not valid.');
            }
            $existingHosts = [];
            foreach (DB::table('event_sources')->pluck('url') as $url) {
                $host = $this->host((string) $url);
                if ($host !== '') {
                    $existingHosts[$host] = true;
                }
            }
            $writeLimit = min(30, max(1, (int) config('osm_venue_leads.daily_database_write_limit', 30)));
            $writtenToday = DB::table('osm_venue_leads')->whereDate('created_at', $date)->count();
            $seen = [];
            while (($line = fgets($file)) !== false) {
                $row = json_decode($line, true, 32, JSON_THROW_ON_ERROR)['lead'] ?? null;
                if (! $this->validLead($row) || isset($seen[$row['host']])) {
                    $report['invalid']++;
                    continue;
                }
                $seen[$row['host']] = true;
                if (isset($existingHosts[$row['host']]) || DB::table('venue_calendar_candidates')->where('host', $row['host'])->exists()
                    || DB::table('osm_venue_leads')->where('host', $row['host'])->exists()) {
                    $report['already_known']++;
                    continue;
                }
                if ($writtenToday >= $writeLimit) {
                    $report['status'] = 'database_quota_reached';
                    break;
                }
                DB::table('osm_venue_leads')->insert([
                    'host' => $row['host'], 'provider_item' => $row['id'], 'name' => $row['name'],
                    'category' => $row['category'], 'website' => $row['website'],
                    'country_code' => 'CV', 'latitude' => $row['latitude'], 'longitude' => $row['longitude'],
                    'osm_url' => $row['osm_url'], 'osm_timestamp' => CarbonImmutable::parse($row['osm_timestamp'])->utc(),
                    'extract_sha256' => $manifest['extract_sha256'], 'status' => 'queued',
                    'provider_evidence' => json_encode(['authority' => 'osm-venue-lead-v1', 'license' => 'ODbL-1.0',
                        'attribution' => '© OpenStreetMap contributors', 'license_url' => self::LICENSE_URL,
                        'extract_url' => self::EXTRACT_URL, 'extract_sha256' => $manifest['extract_sha256'],
                        'venue' => $row], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                $writtenToday++;
                $report['inserted']++;
            }
        } finally {
            fclose($file);
        }
        if ($report['status'] === 'disabled') {
            $report['status'] = 'completed';
        }
        $report['unverified_queue'] = DB::table('osm_venue_leads')->where('status', 'queued')->count();

        return $report;
    }

    public function probe(int $maximum = 2): array
    {
        $report = ['status' => 'disabled', 'attempted' => 0, 'calendar_review' => 0, 'held' => 0];
        if (! config('osm_venue_leads.enabled', false)) {
            return $report;
        }
        $maximum = max(1, min(2, $maximum));
        $date = now()->utc()->toDateString();
        $today = DB::table('osm_venue_leads')->whereDate('attempted_at', $date)->count();
        $limit = min(20, max(1, (int) config('osm_venue_leads.daily_probe_limit', 20)));
        $shared = DB::table('venue_calendar_candidates')->whereDate('attempted_at', $date)->count();
        if ($today >= $limit || $today + $shared >= 500) {
            return [...$report, 'status' => 'probe_quota_reached'];
        }
        $rows = DB::table('osm_venue_leads')->where('status', 'queued')
            ->where(function ($query) { $query->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()); })
            ->orderByRaw("CASE WHEN category LIKE 'amenity=%' THEN 0 WHEN category = 'leisure=stadium' THEN 1 ELSE 2 END")
            ->orderBy('id')->limit(min($maximum, $limit - $today, 500 - $today - $shared))->get();
        foreach ($rows as $row) {
            DB::table('osm_venue_leads')->where('id', $row->id)->update(['status' => 'probing', 'attempted_at' => now(), 'updated_at' => now()]);
            $report['attempted']++;
            $claim = json_decode((string) $row->provider_evidence, true);
            $venue = $claim['venue'] ?? null;
            if (! $this->validLead($venue) || $venue['host'] !== $row->host) {
                DB::table('osm_venue_leads')->where('id', $row->id)->update(['status' => 'needs_review',
                    'review_reason' => 'Stored OSM claim failed provenance validation.', 'updated_at' => now()]);
                $report['held']++;
                continue;
            }
            try {
                // Existing strict verifier checks site identity and complete future announcements.
                // Its Wikidata-specific signature must never be persisted for an OSM claim.
                $result = $this->verifier->verify($venue, microtime(true) + 16, true);
                DB::table('osm_venue_leads')->where('id', $row->id)->update([
                    'status' => 'calendar_review',
                    'verifier_evidence' => json_encode(['authority' => 'osm-venue-lead-v1',
                        'calendar_url' => $result['definition']['url'], 'calendar_format' => $result['definition']['format'],
                        'future_rows' => count($result['rows']), 'checked_at' => now()->toIso8601String()], JSON_THROW_ON_ERROR),
                    'review_reason' => 'Repeatable official calendar candidate; independent source authority review required before promotion.',
                    'updated_at' => now(),
                ]);
                $report['calendar_review']++;
            } catch (Throwable $exception) {
                $transient = (bool) preg_match('/(?:HTTP (?:429|503)|timed out|timeout|budget exhausted|cURL error 28)/i', $exception->getMessage());
                DB::table('osm_venue_leads')->where('id', $row->id)->update([
                    'status' => $transient ? 'queued' : 'needs_review',
                    'next_attempt_at' => $transient ? now()->addDay() : null,
                    'review_reason' => mb_substr($exception->getMessage(), 0, 400), 'updated_at' => now(),
                ]);
                $report['held']++;
            }
        }
        $report['status'] = 'completed';

        return $report;
    }

    private function host(string $url): string
    {
        return preg_replace('/^www\./', '', strtolower((string) parse_url($url, PHP_URL_HOST)));
    }

    private function validLead(mixed $row): bool
    {
        if (! is_array($row) || ! preg_match('/^osm-(?:node|way)-\d+$/D', (string) ($row['id'] ?? ''))
            || ($row['country_code'] ?? '') !== 'CV' || ! in_array($row['category'] ?? null, self::CATEGORIES, true)
            || ! is_string($row['name'] ?? null) || trim($row['name']) === '' || mb_strlen($row['name']) > 190
            || ! is_string($row['website'] ?? null) || ! filter_var($row['website'], FILTER_VALIDATE_URL)
            || ! in_array(parse_url($row['website'], PHP_URL_SCHEME), ['http', 'https'], true)
            || ! is_string($row['host'] ?? null) || $this->host($row['website']) !== $row['host']
            || ! is_numeric($row['latitude'] ?? null) || ! is_numeric($row['longitude'] ?? null)
            || abs((float) $row['latitude']) > 90 || abs((float) $row['longitude']) > 180
            || ($row['osm_url'] ?? '') !== 'https://www.openstreetmap.org/'.str_replace('-', '/', substr($row['id'], 4))
            || ! is_string($row['osm_timestamp'] ?? null)) {
            return false;
        }
        try {
            return CarbonImmutable::parse($row['osm_timestamp'])->lte(now()->addDay());
        } catch (Throwable) {
            return false;
        }
    }
}
