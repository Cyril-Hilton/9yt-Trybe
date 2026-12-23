<?php

namespace App\Services\Operations;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class TechnicalIncidentFeed
{
    public const PATH = '/api/operations/technical-incidents';

    public const CATEGORIES = ['public-health', 'scheduled-job', 'scheduler', 'report-delivery', 'support-case', 'source-refresh', 'source-discovery', 'source-import', 'support-mail-review', 'artwork-coverage', 'calendar-coverage'];

    private const JOBS = ['health:check-public', 'operations:run', 'operations:manage', 'support:process-inbox', 'events:refresh-sources', 'events:process-social-flyers', 'events:materialize-recurring', 'events:discover-calendars', 'events:upgrade-calendars', 'events:recover-artwork', 'events:audit-coverage', 'events:cache-artwork', 'outreach:send-daily', 'outreach:discover', 'seo:maintain-calendar', 'ai:generate-blog-posts', 'news:fetch', 'news:publish-event-previews', 'support-case'];

    public function authenticate(Request $request): void
    {
        $key = (string) config('operations.incident_feed_key', '');
        abort_if(strlen($key) < 32, 404);
        abort_unless($request->getRealMethod() === 'GET' && $request->getPathInfo() === self::PATH && $request->query->count() === 0, 403);
        $timestamp = $request->header('X-Trybe-Timestamp', '');
        $signature = $request->header('X-Trybe-Signature', '');
        abort_unless(preg_match('/^[1-9][0-9]{9}$/D', $timestamp) && abs(now('UTC')->timestamp - (int) $timestamp) <= 300
            && preg_match('/^[a-f0-9]{64}$/D', $signature), 403);
        $expected = hash_hmac('sha256', $timestamp."\nGET\n".self::PATH, $key);
        abort_unless(hash_equals($expected, $signature), 403);
        // A valid signed timestamp is a one-use nonce; it must remain consumed
        // through the whole allowed future/past clock-skew window.
        abort_unless(Cache::add('operations:incident-feed:used:'.hash('sha256', $timestamp.'|'.$signature), true, now()->addSeconds(601)), 409);
    }

    public function payload(): array
    {
        abort_unless(Schema::hasTable('operations_incidents'), 503);
        $base = DB::table('operations_incidents')->whereIn('category', self::CATEGORIES)
            ->select(['id', 'category', 'status', 'context', 'occurrences', 'last_seen_at']);
        $rows = (clone $base)->where('status', 'open')->orderBy('id')->limit(100)->get()
            ->concat((clone $base)->where('status', 'resolved')->where('resolved_at', '>=', now()->subDays(7))->orderByDesc('id')->limit(100)->get());
        $incidents = [];
        foreach ($rows as $row) {
            $seen = (string) $row->last_seen_at;
            if (! preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}(?:[+-]\d{2}:\d{2}|Z)?$/D', $seen)) {
                continue;
            }
            try {
                $seenAt = Carbon::parse($seen, 'UTC')->utc()->toIso8601String();
            } catch (\Throwable) {
                continue;
            }
            $context = strlen($row->context ?? '') <= 4096 ? json_decode($row->context ?? '{}', true) : [];
            $context = is_array($context) ? $context : [];
            $path = $this->safePath($context['path'] ?? null);
            $job = $this->safeJob($row->category, $context);
            $item = ['id' => (int) $row->id, 'category' => $row->category, 'status' => $row->status, 'occurrences' => max(1, (int) $row->occurrences), 'last_seen_at' => $seenAt];
            if ($job !== null) {
                $item['job'] = $job;
            }
            if ($path !== null) {
                $item['path'] = $path;
            }
            $incidents[] = $item;
        }

        return ['version' => 1, 'generated_at' => now('UTC')->toIso8601String(), 'incidents' => $incidents];
    }

    private function safePath(mixed $value): ?string
    {
        if (! is_string($value) || strlen($value) > 1000) {
            return null;
        }
        $path = parse_url($value, PHP_URL_PATH);
        if (! is_string($path)) {
            return null;
        }
        $path = '/'.ltrim($path, '/');
        if (in_array($path, ['/', '/events', '/news', '/places', '/blog', '/shop', '/user/login', '/user/register', '/organization/login', '/robots.txt', '/sitemap.xml', '/fee-calculator', '/admin/chat', '/admin/operations'], true)) {
            return $path;
        }
        if (preg_match('~^/events/[^/]+/?$~D', $path)) {
            return '/events/{event}';
        }
        if (preg_match('~^/blog/[^/]+/?$~D', $path)) {
            return '/blog/{article}';
        }

        return null;
    }

    private function safeJob(string $category, array $context): ?string
    {
        $job = $context['job'] ?? null;
        if (is_string($job) && preg_match('/^support-(?:case|email):[1-9][0-9]{0,17}$/D', $job)) {
            return $job;
        }
        if ($category === 'support-case' && is_string($context['path'] ?? null) && strlen($context['path']) < 1000) {
            $path = parse_url($context['path'], PHP_URL_PATH);
            parse_str(parse_url($context['path'], PHP_URL_QUERY) ?? '', $query);
            $case = $query['case'] ?? null;
            if ($path === '/admin/chat' && is_scalar($case) && preg_match('/^[1-9][0-9]{0,17}$/D', (string) $case)) {
                return 'support-case:'.$case;
            }
        }
        if (! is_string($job)) {
            return null;
        }
        $base = explode(' ', $job, 2)[0];

        return in_array($base, self::JOBS, true) ? $base : null;
    }
}
