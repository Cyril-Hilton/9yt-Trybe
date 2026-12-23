<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/** Public web snippets for support answers; never fetches result URLs. */
class SupportWebSearchService
{
    /** @return array<int, array{title: string, url: string, snippet: string}> */
    public function search(string $question, string $identity): array
    {
        $key = trim((string) config('services.support_web_search.api_key'));
        $tavilyEnabled = config('services.support_web_search.enabled', false) && $key !== '';
        $wikiEnabled = config('services.support_web_search.wikimedia_enabled', true);
        if (! $tavilyEnabled && ! $wikiEnabled) return [];

        $query = trim(preg_replace('/\s+/u', ' ', $question));
        if (mb_strlen($query) < 8 || mb_strlen($query) > 180 || $this->containsPrivateData($query)) return [];
        $isCurrent = (bool) preg_match('/\b(today|tonight|now|latest|current|recent|this week|this month|yesterday|tomorrow|'.now()->year.')\b/iu', $query);
        if (! $tavilyEnabled && $isCurrent) return [];

        $cacheKey = 'support:web:result:'.hash('sha256', mb_strtolower($query));
        $cached = Cache::get($cacheKey);
        if (is_array($cached)) return $cached;

        $day = 'support:web:day:'.now()->toDateString();
        $month = 'support:web:month:'.now()->format('Y-m');
        $visitor = $day.':'.hash('sha256', $identity);
        $limits = [
            [$day, (int) config('services.support_web_search.daily_limit', 20), now()->endOfDay()],
            [$month, (int) config('services.support_web_search.monthly_limit', 500), now()->endOfMonth()],
            [$visitor, (int) config('services.support_web_search.visitor_daily_limit', 3), now()->endOfDay()],
        ];
        foreach ($limits as [$counter, $limit, $expires]) {
            if ($limit < 1 || (int) Cache::get($counter, 0) >= $limit) return [];
        }
        // Count attempts, including provider errors, to bound quota and abuse.
        foreach ($limits as [$counter, $limit, $expires]) {
            Cache::add($counter, 0, $expires);
            if ((int) Cache::increment($counter) > $limit) return [];
        }

        try {
            $results = [];
            if ($tavilyEnabled) {
                $response = Http::connectTimeout(2)->timeout(5)->acceptJson()
                    ->withOptions(['allow_redirects' => false])
                    ->withToken($key)->post('https://api.tavily.com/search', [
                        'query' => $query,
                        'search_depth' => 'basic',
                        'topic' => 'general',
                        'max_results' => 3,
                        'include_answer' => false,
                        'include_raw_content' => false,
                        'include_images' => false,
                        'safe_search' => true,
                    ]);
                if ($response->successful()) {
                    foreach ((array) $response->json('results', []) as $result) {
                        if (! is_array($result)) continue;
                        $url = (string) ($result['url'] ?? '');
                        if (! self::safeSourceUrl($url)) continue;
                        $title = $this->clean((string) ($result['title'] ?? ''), 100);
                        $snippet = $this->clean((string) ($result['content'] ?? ''), 300);
                        if ($title === '' || $snippet === '') continue;
                        $results[] = compact('title', 'url', 'snippet');
                        if (count($results) === 3) break;
                    }
                } else Log::warning('Support web search unavailable.', ['http_status' => $response->status()]);
            }
            if (! $results && $wikiEnabled && ! $isCurrent) {
                $response = Http::connectTimeout(2)->timeout(5)->acceptJson()
                    ->withOptions(['allow_redirects' => false])
                    ->withHeaders(['User-Agent' => '9YTTrybeSupport/1.0 (https://9yttrybe.com; support@9yttrybe.com)'])
                    ->get('https://en.wikipedia.org/w/api.php', [
                        'action' => 'query', 'generator' => 'search', 'gsrsearch' => $query,
                        'gsrlimit' => 3, 'prop' => 'extracts', 'exintro' => 1,
                        'explaintext' => 1, 'exsentences' => 2,
                        'format' => 'json', 'formatversion' => 2,
                    ]);
                if ($response->successful()) {
                    foreach ((array) $response->json('query.pages', []) as $page) {
                        if (! is_array($page) || ! is_int($page['pageid'] ?? null) || $page['pageid'] < 1) continue;
                        $title = $this->clean((string) ($page['title'] ?? ''), 100);
                        $snippet = $this->clean((string) ($page['extract'] ?? ''), 300);
                        if ($title === '' || $snippet === '') continue;
                        $url = 'https://en.wikipedia.org/?curid='.$page['pageid'];
                        $results[] = compact('title', 'url', 'snippet');
                        if (count($results) === 3) break;
                    }
                }
            }
            Cache::put($cacheKey, $results, now()->addMinutes(15));
            return $results;
        } catch (\Throwable $e) {
            Log::warning('Support web search failed.', ['error_type' => class_basename($e)]);
            return [];
        }
    }

    public static function safeSourceUrl(string $url): bool
    {
        if (strlen($url) > 1000 || preg_match('/[\x00-\x20\x7f]/', $url)) return false;
        $parts = parse_url($url);
        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || (isset($parts['port']) && $parts['port'] !== 443)) return false;
        $host = strtolower($parts['host']);
        return filter_var($host, FILTER_VALIDATE_IP) === false && str_contains($host, '.')
            && ! str_ends_with($host, '.local') && ! str_ends_with($host, '.internal')
            && ! in_array($host, ['localhost', 'metadata.google.internal'], true);
    }

    private function containsPrivateData(string $query): bool
    {
        return (bool) preg_match('/[\w.+-]+@[\w.-]+\.[A-Za-z]{2,}|\+?\d[\d\s().-]{7,}\d|\b(?:sk-|AIza|ghp_|github_pat_|Bearer\s+)[A-Za-z0-9_.-]{16,}\b|\b(?:my password|my otp|my card|my bank|my account number|my home address)\b/iu', $query);
    }

    private function clean(string $value, int $limit): string
    {
        return mb_substr(trim(preg_replace('/\s+/u', ' ', strip_tags($value))), 0, $limit);
    }
}
