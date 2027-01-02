<?php

namespace App\Http\Middleware;

use App\Services\Operations\GrowthMetricStore;
use Closure;
use Illuminate\Http\Request;

final class GrowthMetrics
{
    public function handle(Request $request, Closure $next)
    {
        $started = microtime(true);
        $response = $next($request);
        if (! $request->isMethod('GET') || $response->getStatusCode() < 200
            || $response->getStatusCode() >= 400 || $request->expectsJson()) {
            return $response;
        }
        $contentType = strtolower((string) $response->headers->get('Content-Type', ''));
        if ($response->getStatusCode() < 300 && $contentType !== '' && ! str_contains($contentType, 'text/html')) {
            return $response;
        }

        $path = $request->path();
        $group = match (true) {
            $path === '/' => 'home',
            preg_match('~^events(?:/|$)~', $path) === 1 => 'events',
            $path === 'today' || $path === 'this-weekend'
                || preg_match('~^locations/[^/]+$~', $path) === 1 => 'events',
            preg_match('~^news(?:/|$)~', $path) === 1 => 'news',
            preg_match('~^blog(?:/|$)~', $path) === 1 => 'blog',
            preg_match('~^places(?:/|$)~', $path) === 1 => 'places',
            $path === 'search' => 'search',
            $path === 'user/register' || $path === 'organization/register' => 'signup',
            default => null,
        };
        // Server jobs and link previews can open public pages without being
        // visitors. Keep them out of the visitor estimate, even when their
        // user agent does not contain the word "bot".
        $userAgent = trim((string) $request->userAgent());
        if ($userAgent === '' || preg_match(
            '/bot|crawler|spider|headless|lighthouse|9yt-trybe\/health|guzzlehttp|curl\/|wget\/|python-requests|go-http-client|apache-httpclient|node-fetch|axios\/|snap url preview service/i',
            $userAgent
        )) {
            return $response;
        }

        $host = strtolower(parse_url($request->header('referer', ''), PHP_URL_HOST) ?? '');
        $mediumValue = $request->query('utm_medium', '');
        $medium = is_string($mediumValue) ? strtolower(trim($mediumValue)) : '';
        $campaignSource = $request->query('utm_source', '');
        $taggedPlatform = in_array($medium, ['social', 'organic_social'], true) && is_string($campaignSource)
            ? strtolower(trim($campaignSource)) : '';
        $source = match (true) {
            $host !== '' && $host !== $request->getHost()
                && preg_match('/(^|\.)(google\.[a-z.]+|bing\.com|search\.yahoo\.com|duckduckgo\.com)$/', $host) === 1 => 'search',
            $host !== '' && $host !== $request->getHost()
                && preg_match('/(^|\.)(facebook\.com|instagram\.com|t\.co|x\.com|tiktok\.com|youtube\.com|youtu\.be|threads\.net)$/', $host) === 1 => 'social',
            $host !== '' && $host !== $request->getHost()
                && preg_match('/(^|\.)(wa\.me|whatsapp\.com|telegram\.org|t\.me)$/', $host) === 1 => 'messaging',
            in_array($medium, ['email', 'newsletter'], true) => 'tagged_email',
            in_array($medium, ['social', 'organic_social'], true) => 'tagged_social',
            in_array($medium, ['messaging', 'whatsapp', 'sms'], true) => 'tagged_messaging',
            in_array($medium, ['cpc', 'ppc', 'paid', 'paid_social', 'display'], true) => 'tagged_paid',
            // Some social apps open links in their own browser without a
            // referrer. Their app marker is useful aggregate attribution;
            // the separate URL-preview agent is excluded above.
            $host === '' && preg_match('/Snapchat\/|Instagram\s|FBAN\/|FBAV\/|TikTok\//i', $userAgent) === 1 => 'social',
            $host === '' => 'direct_or_unknown',
            $host === $request->getHost() => 'internal',
            default => 'other_referral',
        };
        $socialPlatform = match (true) {
            in_array($source, ['tagged_social', 'social'], true) && in_array($taggedPlatform, ['instagram', 'tiktok', 'facebook', 'x'], true) => $taggedPlatform,
            $source === 'social' && preg_match('/(^|\.)instagram\.com$/', $host) === 1 => 'instagram',
            $source === 'social' && preg_match('/(^|\.)tiktok\.com$/', $host) === 1 => 'tiktok',
            $source === 'social' && preg_match('/(^|\.)facebook\.com$/', $host) === 1 => 'facebook',
            $source === 'social' && preg_match('/(^|\.)(?:x\.com|t\.co)$/', $host) === 1 => 'x',
            $source === 'social' && $host === '' && preg_match('/Instagram\s/i', $userAgent) === 1 => 'instagram',
            $source === 'social' && $host === '' && preg_match('/TikTok\//i', $userAgent) === 1 => 'tiktok',
            $source === 'social' && $host === '' && preg_match('/FBAN\/|FBAV\//i', $userAgent) === 1 => 'facebook',
            default => null,
        };

        try {
            $day = gmdate('Y-m-d');
            // Keep only the first allowlisted channel for the day, including
            // an unmeasured HTML entry such as sign-in before an event page.
            // Never retain the raw referrer, URL, IP or query string.
            $firstVisitSource = $source;
            $firstVisitPlatform = $socialPlatform;
            if ($request->hasSession()) {
                $session = $request->session();
                $first = $session->get('growth:first-touch');
                if (! is_array($first) || ($first['day'] ?? null) !== $day) {
                    $first = ['day' => $day, 'source' => $source, 'platform' => $socialPlatform];
                    $session->put('growth:first-touch', $first);
                }
                $firstVisitSource = $first['source'] ?? $source;
                $firstVisitPlatform = $first['platform'] ?? null;
            }
            if ($group === null || $response->getStatusCode() !== 200) return $response;
            // One estimated visit per browser session per UTC day; persist only a keyed digest for three days.
            $sessionId = $request->hasSession() ? $request->session()->getId() : '';
            $appKey = (string) config('app.key');
            $visitDigest = ($sessionId !== '' && $appKey !== '')
                ? hash_hmac('sha256', $sessionId, $appKey)
                : null;
            app(GrowthMetricStore::class)->record($day, $group, $source,
                (int) round((microtime(true) - $started) * 1000), $visitDigest,
                $group === 'search' ? $request->attributes->get('growth_search_outcome') : null,
                $socialPlatform, $firstVisitSource, $firstVisitPlatform,
                $this->publicContentKey($path, $group));
        } catch (\Throwable $e) {
            // Measurement failures must not prevent page delivery.
        }

        return $response;
    }

    /** Only published public detail routes that returned HTTP 200 are eligible. */
    private function publicContentKey(string $path, string $group): ?string
    {
        $slug = '[A-Za-z0-9](?:[A-Za-z0-9-]{0,99})';
        if ($group === 'events' && preg_match('~^events/('.$slug.')$~D', $path, $matches)
            && $matches[1] !== 'calendar') {
            return 'events/'.$matches[1];
        }
        if ($group === 'news' && preg_match('~^news/('.$slug.')$~D', $path, $matches)) {
            return 'news/'.$matches[1];
        }
        if ($group === 'places') {
            if (preg_match('~^places/([A-Za-z]{2})/('.$slug.')$~D', $path, $matches)) {
                return 'places/'.strtoupper($matches[1]).'/'.$matches[2];
            }
            if (preg_match('~^places/('.$slug.')$~D', $path, $matches)) {
                return 'places/'.$matches[1];
            }
        }

        return null;
    }
}
