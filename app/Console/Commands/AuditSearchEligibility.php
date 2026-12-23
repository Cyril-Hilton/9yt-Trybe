<?php

namespace App\Console\Commands;

use App\Services\Operations\OperationsAgent;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use SimpleXMLElement;
use Throwable;

/** Check our own crawl signals; Google indexing decisions are measured separately in Search Console. */
final class AuditSearchEligibility extends Command
{
    protected $signature = 'seo:audit-indexability';

    protected $description = 'Check public canonical, robots and sitemap signals for search eligibility.';

    public function handle(OperationsAgent $agent): int
    {
        $base = rtrim((string) config('app.url', 'https://9yttrybe.com'), '/');
        $paths = ['/', '/events', '/news', '/places', '/blog'];
        $checks = [];
        $failures = [];

        try {
            $robots = $this->fetch($base.'/robots.txt');
            $robotsOk = $robots['status'] === 200
                && preg_match('~^Sitemap:\s*'.preg_quote($base, '~').'/sitemap\.xml\s*$~im', $robots['body']) === 1
                && preg_match('~^Disallow:\s*/\s*$~im', $robots['body']) !== 1;
            $checks['robots'] = $robotsOk;
            if (! $robotsOk) $failures[] = 'robots';

            $sitemap = $this->fetch($base.'/sitemap.xml');
            $xml = $sitemap['status'] === 200 ? @simplexml_load_string($sitemap['body'], SimpleXMLElement::class, LIBXML_NONET) : false;
            $urls = [];
            if ($xml !== false) {
                foreach ($xml->url as $node) $urls[] = (string) $node->loc;
            }
            $checks['sitemap'] = $xml !== false && (in_array($base, $urls, true) || in_array($base.'/', $urls, true));
            if (! $checks['sitemap']) $failures[] = 'sitemap';
            $guideUrl = collect($urls)->first(fn ($url) => str_starts_with($url, $base.'/news/'));
            $checks['original_guides_in_sitemap'] = collect($urls)->filter(fn ($url) => str_starts_with($url, $base.'/news/'))->count();
            // Check a real event leaf, not the calendar landing page. A healthy
            // homepage and sitemap cannot establish that event details are usable.
            $eventUrl = collect($urls)->first(fn ($url) => str_starts_with($url, $base.'/events/')
                && $url !== $base.'/events/calendar');
            $checks['event_pages_in_sitemap'] = collect($urls)->filter(fn ($url) => str_starts_with($url, $base.'/events/')
                && $url !== $base.'/events/calendar')->count();
            if ($checks['event_pages_in_sitemap'] === 0) $failures[] = 'event_pages_in_sitemap';

            foreach ([...$paths, ...($guideUrl ? [substr($guideUrl, strlen($base))] : []),
                ...($eventUrl ? [substr($eventUrl, strlen($base))] : [])] as $path) {
                $response = $this->fetch($base.$path);
                $canonical = $this->tagValue($response['body'], 'link', 'rel', 'canonical', 'href');
                $robotsMeta = $this->tagValue($response['body'], 'meta', 'name', 'robots', 'content');
                $ok = $response['status'] === 200
                    && rtrim((string) $canonical, '/') === rtrim($base.$path, '/')
                    && $robotsMeta !== null && ! str_contains(strtolower($robotsMeta), 'noindex')
                    && ! str_contains(strtolower((string) ($response['x_robots_tag'] ?? '')), 'noindex');
                $key = $path === '/' ? 'home' : trim($path, '/');
                $checks[$key] = $ok;
                if (! $ok) $failures[] = $key;
                if ($eventUrl && $base.$path === $eventUrl) {
                    $eventData = $this->eventSchema($response['body']);
                    $checks['sample_event_schema'] = $eventData !== null
                        && ! empty($eventData['name']) && ! empty($eventData['startDate'])
                        && ! empty($eventData['location']);
                    if (! $checks['sample_event_schema']) $failures[] = 'sample_event_schema';
                }
            }
        } catch (Throwable $error) {
            $failures[] = 'unavailable';
            $checks['error_type'] = class_basename($error);
        }

        $report = [
            'checked_at' => now()->toIso8601String(),
            'status' => $failures ? 'failed' : 'healthy',
            'checks' => $checks,
            'failed_checks' => array_values(array_unique($failures)),
            'scope' => 'site-side crawl eligibility only; Google index coverage and organic clicks require Search Console',
        ];
        Cache::put('seo:indexability:last-audit', $report, now()->addDays(2));
        if ($failures) {
            $agent->incident('seo-indexability', 'Public search eligibility checks failed.', ['path' => '/admin/operations']);
            $this->error('Search eligibility failed: '.implode(', ', $report['failed_checks']));
            return self::FAILURE;
        }

        $agent->resolve('seo-indexability');
        $this->info('Search eligibility healthy; '.($checks['original_guides_in_sitemap'] ?? 0).' original news guides in sitemap.');
        return self::SUCCESS;
    }

    private function fetch(string $url): array
    {
        $response = Http::withHeaders(['User-Agent' => '9YT-Trybe/health'])->timeout(10)->get($url);
        return ['status' => $response->status(), 'body' => $response->body(), 'x_robots_tag' => $response->header('X-Robots-Tag')];
    }

    private function tagValue(string $html, string $tag, string $key, string $match, string $attribute): ?string
    {
        preg_match_all('~<'.preg_quote($tag, '~').'\b[^>]*>~i', $html, $tags);
        foreach ($tags[0] as $candidate) {
            if (preg_match('~\b'.preg_quote($key, '~').'\s*=\s*["\']'.preg_quote($match, '~').'["\']~i', $candidate) !== 1) continue;
            if (preg_match('~\b'.preg_quote($attribute, '~').'\s*=\s*["\']([^"\']+)["\']~i', $candidate, $value) === 1) return html_entity_decode($value[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        return null;
    }

    private function eventSchema(string $html): ?array
    {
        preg_match_all('~<script\b[^>]*type=["\']application/ld\+json["\'][^>]*>(.*?)</script>~is', $html, $matches);
        foreach ($matches[1] as $payload) {
            $data = json_decode($payload, true);
            if (is_array($data) && ($data['@type'] ?? null) === 'Event') return $data;
        }
        return null;
    }
}
