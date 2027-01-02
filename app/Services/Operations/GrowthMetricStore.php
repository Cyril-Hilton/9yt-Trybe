<?php

namespace App\Services\Operations;

use Illuminate\Support\Facades\DB;

/** Aggregate page counts with short-lived, keyed visit markers; never store an IP or raw session ID. */
final class GrowthMetricStore
{
    public const INTERESTS = ['events', 'tickets', 'news', 'places', 'guides', 'search', 'host_event', 'signup', 'external_booking_intent', 'external_booking_outbound'];

    // A bounded heavy-hitter table keeps the daily aggregate small even if
    // thousands of different public events are opened. Counts can overstate a
    // newly admitted page by at most its stored error; no visitor data is kept.
    private const MAX_CONTENT_PAGES = 128;

    /** Aggregate a section or action opened, once per browser session per day. */
    public function recordInterest(string $day, string $interest, string $visitDigest): bool
    {
        if (! in_array($interest, self::INTERESTS, true) || $visitDigest === '') return false;

        return DB::transaction(function () use ($day, $interest, $visitDigest): bool {
            $now = now();
            $marker = hash_hmac('sha256', 'interest:'.$interest.':'.$visitDigest, (string) config('app.key'));
            if (! DB::table('growth_visit_markers')->insertOrIgnore([
                'day' => $day, 'digest' => $marker, 'created_at' => $now,
            ])) return false;
            DB::table('growth_daily_metrics')->insertOrIgnore([
                'day' => $day,
                'metrics' => json_encode(['views' => 0, 'visits' => 0], JSON_THROW_ON_ERROR),
                'created_at' => $now, 'updated_at' => $now,
            ]);
            $row = DB::table('growth_daily_metrics')->where('day', $day)->lockForUpdate()->first(['metrics']);
            $metrics = json_decode((string) ($row->metrics ?? '{}'), true);
            if (! is_array($metrics)) $metrics = [];
            $metrics['interest_clicks'][$interest] = ($metrics['interest_clicks'][$interest] ?? 0) + 1;
            DB::table('growth_daily_metrics')->where('day', $day)->update([
                'metrics' => json_encode($metrics, JSON_THROW_ON_ERROR), 'updated_at' => $now,
            ]);

            return true;
        }, 3);
    }

    public function record(string $day, string $group, string $source, int $responseMs, ?string $visitDigest, ?array $searchOutcome = null, ?string $socialPlatform = null, ?string $firstVisitSource = null, ?string $firstVisitPlatform = null, ?string $publicContentKey = null): void
    {
        if (! in_array($socialPlatform, ['instagram', 'tiktok', 'facebook', 'x'], true)) $socialPlatform = null;
        if (! in_array($firstVisitSource, ['internal', 'direct_or_unknown', 'search', 'social', 'messaging', 'tagged_email', 'tagged_social', 'tagged_messaging', 'tagged_paid', 'other_referral'], true)) $firstVisitSource = $source;
        if (! in_array($firstVisitPlatform, ['instagram', 'tiktok', 'facebook', 'x'], true)) $firstVisitPlatform = null;
        $publicContentKey = self::validContentKey($publicContentKey, $group) ? $publicContentKey : null;
        DB::transaction(function () use ($day, $group, $source, $responseMs, $visitDigest, $searchOutcome, $socialPlatform, $firstVisitSource, $firstVisitPlatform, $publicContentKey): void {
            $now = now();
            DB::table('growth_daily_metrics')->insertOrIgnore([
                'day' => $day,
                'metrics' => json_encode(['views' => 0, 'visits' => 0], JSON_THROW_ON_ERROR),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $row = DB::table('growth_daily_metrics')->where('day', $day)->lockForUpdate()->first(['metrics']);
            $metrics = json_decode((string) ($row->metrics ?? '{}'), true);
            if (! is_array($metrics)) {
                $metrics = [];
            }
            $metrics['views'] = ($metrics['views'] ?? 0) + 1;
            $metrics['pages'][$group] = ($metrics['pages'][$group] ?? 0) + 1;
            if ($publicContentKey !== null) {
                $metrics['public_content_views'] = $this->countContentView(
                    is_array($metrics['public_content_views'] ?? null) ? $metrics['public_content_views'] : [],
                    $publicContentKey
                );
            }
            $metrics['sources'][$source] = ($metrics['sources'][$source] ?? 0) + 1;
            if ($socialPlatform !== null) {
                $metrics['social_platform_views'][$socialPlatform] = ($metrics['social_platform_views'][$socialPlatform] ?? 0) + 1;
            }
            if ($source === 'search') {
                $metrics['search_landing_pages'][$group] = ($metrics['search_landing_pages'][$group] ?? 0) + 1;
            }
            $metrics['response_ms_sum'] = ($metrics['response_ms_sum'] ?? 0) + max(0, $responseMs);
            if ($group === 'search' && $searchOutcome !== null) {
                $metrics['search_submissions'] = ($metrics['search_submissions'] ?? 0) + 1;
                if (($searchOutcome['empty'] ?? false) === true) {
                    $metrics['search_no_results'] = ($metrics['search_no_results'] ?? 0) + 1;
                }
                foreach (array_unique((array) ($searchOutcome['groups'] ?? [])) as $resultGroup) {
                    if (in_array($resultGroup, ['events', 'news', 'places', 'articles', 'organizers', 'shop', 'community', 'features'], true)) {
                        $metrics['search_results_by_group'][$resultGroup] = ($metrics['search_results_by_group'][$resultGroup] ?? 0) + 1;
                    }
                }
            }
            if ($visitDigest !== null && DB::table('growth_visit_markers')->insertOrIgnore([
                'day' => $day, 'digest' => $visitDigest, 'created_at' => $now,
            ])) {
                $metrics['visits'] = ($metrics['visits'] ?? 0) + 1;
                $metrics['visit_sources'][$firstVisitSource] = ($metrics['visit_sources'][$firstVisitSource] ?? 0) + 1;
                if ($firstVisitSource !== $source && $source === 'internal') {
                    $metrics['first_touch_recovered'] = ($metrics['first_touch_recovered'] ?? 0) + 1;
                }
                $entryPlatform = in_array($firstVisitSource, ['social', 'tagged_social'], true)
                    ? ($firstVisitPlatform ?? ($firstVisitSource === $source ? $socialPlatform : null)) : null;
                if ($entryPlatform !== null) {
                    $metrics['social_platform_visits'][$entryPlatform] = ($metrics['social_platform_visits'][$entryPlatform] ?? 0) + 1;
                    $metrics['social_platform_entry_sections'][$entryPlatform][$group] = ($metrics['social_platform_entry_sections'][$entryPlatform][$group] ?? 0) + 1;
                }
                $metrics['first_visit_sections'][$group] = ($metrics['first_visit_sections'][$group] ?? 0) + 1;
                if ($firstVisitSource === 'search') {
                    $metrics['search_first_visits'][$group] = ($metrics['search_first_visits'][$group] ?? 0) + 1;
                }
            }
            // A session may explore several sections. Count it once in each
            // section it actually opens, without retaining a path or identity.
            if ($visitDigest !== null) {
                $sectionDigest = hash_hmac('sha256', 'section:'.$group.':'.$visitDigest, (string) config('app.key'));
                if (DB::table('growth_visit_markers')->insertOrIgnore([
                    'day' => $day, 'digest' => $sectionDigest, 'created_at' => $now,
                ])) {
                    $metrics['section_visits'][$group] = ($metrics['section_visits'][$group] ?? 0) + 1;
                }
            }
            DB::table('growth_daily_metrics')->where('day', $day)->update([
                'metrics' => json_encode($metrics, JSON_THROW_ON_ERROR),
                'updated_at' => $now,
            ]);
        }, 3);
    }

    public function forDay(string $day): ?array
    {
        $encoded = DB::table('growth_daily_metrics')->where('day', $day)->value('metrics');
        $metrics = is_string($encoded) ? json_decode($encoded, true) : null;

        return is_array($metrics) ? $metrics : null;
    }

    /** Ranked public pages only; bounds make evicted heavy-hitter counts explicit. */
    public static function topPublicPages(?array $metrics, string $group, int $limit = 10): array
    {
        $counts = $metrics['public_content_views'] ?? [];
        if (! is_array($counts) || ! in_array($group, ['events', 'news', 'places'], true)) return [];
        $pages = [];
        foreach ($counts as $key => $value) {
            if (! is_string($key) || ! self::validContentKey($key, $group) || ! is_array($value)) continue;
            $views = max(0, (int) ($value['views'] ?? 0));
            $error = min($views, max(0, (int) ($value['error'] ?? 0)));
            if ($views > 0) $pages[] = ['url' => '/'.$key, 'views' => $views, 'minimum' => $views - $error];
        }
        usort($pages, static fn (array $a, array $b): int =>
            ($b['minimum'] <=> $a['minimum']) ?: ($b['views'] <=> $a['views']) ?: strcmp($a['url'], $b['url']));

        return array_slice($pages, 0, max(0, min(10, $limit)));
    }

    private static function validContentKey(?string $key, string $group): bool
    {
        if ($key === null || ! in_array($group, ['events', 'news', 'places'], true)
            || ! str_starts_with($key, $group.'/')) return false;

        return match ($group) {
            'events', 'news' => (bool) preg_match('~^'.$group.'/[A-Za-z0-9][A-Za-z0-9-]{0,99}$~D', $key),
            'places' => (bool) preg_match('~^places/(?:[A-Z]{2}/)?[A-Za-z0-9][A-Za-z0-9-]{0,99}$~D', $key),
        };
    }

    private function countContentView(array $counts, string $key): array
    {
        if (isset($counts[$key]) && is_array($counts[$key])) {
            $counts[$key]['views'] = max(0, (int) ($counts[$key]['views'] ?? 0)) + 1;
            return $counts;
        }
        if (count($counts) < self::MAX_CONTENT_PAGES) {
            $counts[$key] = ['views' => 1, 'error' => 0];
            return $counts;
        }
        // Space-Saving replacement: a newly popular page can enter a full
        // table instead of being permanently hidden behind early one-off hits.
        $smallest = null;
        $minimum = PHP_INT_MAX;
        foreach ($counts as $candidate => $count) {
            $views = is_array($count) ? max(0, (int) ($count['views'] ?? 0)) : 0;
            if ($views < $minimum) {
                $minimum = $views;
                $smallest = $candidate;
            }
        }
        if ($smallest !== null) unset($counts[$smallest]);
        $counts[$key] = ['views' => $minimum + 1, 'error' => $minimum];

        return $counts;
    }
}
