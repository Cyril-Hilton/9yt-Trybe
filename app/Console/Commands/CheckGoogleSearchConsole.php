<?php

namespace App\Console\Commands;

use App\Services\Operations\OperationsAgent;
use App\Services\SEO\SearchConsoleClient;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

/** Daily, small read-only sample. It cannot reproduce the aggregate Page Indexing UI report. */
final class CheckGoogleSearchConsole extends Command
{
    protected $signature = 'seo:check-google';

    protected $description = 'Read finalized Google search performance, sitemap health and two URL index-status samples.';

    public function handle(SearchConsoleClient $client, OperationsAgent $agent): int
    {
        if (! config('search_console.enabled', false)) {
            $this->info('Google Search Console connection is not enabled.');
            return self::SUCCESS;
        }
        $lock = Cache::lock('seo:check-google', 120);
        if (! $lock->get()) return self::SUCCESS;

        try {
            $site = $client->site();
            if (! in_array($site['permissionLevel'] ?? null,
                ['siteOwner', 'siteFullUser', 'siteRestrictedUser'], true)) {
                throw new RuntimeException('The Search Console property has not granted read access.');
            }

            $today = CarbonImmutable::now('America/Los_Angeles');
            // Google may not have finalized the most recent days. Report a
            // clearly dated seven-day window rather than labeling it "today".
            $end = $today->subDays(3);
            $start = $end->subDays(6);
            $base = ['startDate' => $start->toDateString(), 'endDate' => $end->toDateString(), 'type' => 'web'];
            $daily = $client->analytics([...$base, 'dimensions' => ['date'], 'rowLimit' => 14]);
            $brand = $client->analytics([...$base,
                'dimensionFilterGroups' => [['filters' => [[
                    'dimension' => 'query', 'operator' => 'contains', 'expression' => '9yttrybe',
                ]]]], 'rowLimit' => 1]);
            $sitemaps = $client->sitemaps();
            $sitemap = collect($sitemaps['sitemap'] ?? [])->first(fn ($row) =>
                is_array($row) && ($row['path'] ?? null) === 'https://9yttrybe.com/sitemap.xml');

            $paths = array_values((array) config('search_console.sample_paths', ['/']));
            $paths = array_values(array_filter($paths, fn ($path) => is_string($path)
                && preg_match('~^/(?:[a-z/-]*)$~D', $path)));
            $rotating = $paths === [] ? '/events' : $paths[$today->dayOfYear % count($paths)];
            if ($rotating === '/') $rotating = '/events';
            $inspections = [];
            foreach (['/', $rotating] as $path) {
                $url = 'https://9yttrybe.com'.($path === '/' ? '/' : $path);
                $indexed = $client->inspect($url)['inspectionResult']['indexStatusResult'] ?? [];
                $inspections[$path] = [
                    'verdict' => $indexed['verdict'] ?? 'UNKNOWN',
                    'coverage_state' => $indexed['coverageState'] ?? null,
                    'indexing_state' => $indexed['indexingState'] ?? null,
                    'last_crawl_time' => $indexed['lastCrawlTime'] ?? null,
                    'google_canonical' => $indexed['googleCanonical'] ?? null,
                    'user_canonical' => $indexed['userCanonical'] ?? null,
                ];
            }

            $rows = array_values(array_filter((array) ($daily['rows'] ?? []), fn ($row) =>
                is_array($row) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', (string) ($row['keys'][0] ?? ''))));
            $clicks = array_sum(array_map(fn ($row) => (int) ($row['clicks'] ?? 0), $rows));
            $impressions = array_sum(array_map(fn ($row) => (int) ($row['impressions'] ?? 0), $rows));
            $brandRow = $brand['rows'][0] ?? null;
            $failures = [];
            if ($sitemap === null) $failures[] = 'sitemap_missing';
            elseif ((int) ($sitemap['errors'] ?? 0) > 0) $failures[] = 'sitemap_errors';
            if (($inspections['/']['verdict'] ?? null) !== 'PASS') $failures[] = 'homepage_not_indexed';
            $report = [
                'status' => $failures === [] ? 'healthy' : 'needs_attention',
                'checked_at' => now()->toIso8601String(),
                'performance_window' => [$start->toDateString(), $end->toDateString()],
                'latest_returned_date' => $rows === [] ? null : max(array_map(fn ($row) => $row['keys'][0], $rows)),
                // A successful empty response means zero Google results in
                // this finalized window, rather than an unavailable measure.
                'web_clicks' => $clicks,
                'web_impressions' => $impressions,
                'branded_clicks' => is_array($brandRow) ? (int) ($brandRow['clicks'] ?? 0) : 0,
                'branded_impressions' => is_array($brandRow) ? (int) ($brandRow['impressions'] ?? 0) : 0,
                'branded_query_scope' => 'reported queries containing 9yttrybe; other spellings and anonymized queries are excluded',
                'sitemap' => $sitemap === null ? null : [
                    'last_downloaded' => $sitemap['lastDownloaded'] ?? null,
                    'errors' => (int) ($sitemap['errors'] ?? 0),
                    'warnings' => (int) ($sitemap['warnings'] ?? 0),
                    'pending' => (bool) ($sitemap['isPending'] ?? false),
                ],
                'inspected_urls' => $inspections,
                'failed_checks' => $failures,
                'scope' => 'Google Search Console read-only data; sampled URL index status, not total indexed/excluded counts',
            ];
            Cache::put('seo:gsc:last-audit', $report, now()->addDays(2));
            if ($failures) {
                $agent->incident('seo-search-console', 'Google Search Console needs review.', ['path' => '/admin/operations']);
                $this->error('Google Search Console needs review: '.implode(', ', $failures));
                return self::FAILURE;
            }
            $agent->resolve('seo-search-console');
            $this->info('Google Search Console read-only check completed for '.$start->toDateString().' to '.$end->toDateString().'.');
            return self::SUCCESS;
        } catch (Throwable $error) {
            Cache::put('seo:gsc:last-audit', [
                'status' => 'unavailable', 'checked_at' => now()->toIso8601String(),
                'error_type' => class_basename($error),
                'scope' => 'No Google performance or index status was measured on this run.',
            ], now()->addDays(2));
            $agent->incident('seo-search-console', 'Google Search Console read-only check failed.', ['path' => '/admin/operations', 'error_type' => class_basename($error)]);
            $this->error('Google Search Console check failed: '.class_basename($error));
            return self::FAILURE;
        } finally {
            $lock->release();
        }
    }
}
