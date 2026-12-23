<?php

namespace App\Services\News;

use App\Models\Article;
use App\Services\Discovery\WorldLocationCatalog;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class NewsService
{
    /** Cached English entertainment feed; the scheduler performs network work. */
    public function getLandingArticles(string $scope = 'for-you', string $location = 'Ghana'): array
    {
        $ownedKey = 'news:owned:entertainment:v4:'.\App\Support\ReleaseRevision::current().':'.Cache::get('public:articles:revision', '0');
        $owned = Cache::remember($ownedKey, now()->addMinutes(5), function () {
            return Article::where('type','news')->where('is_published',true)->whereNotNull('slug')->where('slug','!=','')
                ->where('published_at','<=',now())->orderByDesc('published_at')->orderByDesc('id')->limit(100)->get()
                ->filter(function ($article) {
                    $host=strtolower(parse_url($article->source_url??'',PHP_URL_HOST)?:'');
                    return (!$host || in_array($host,['9yttrybe.com','www.9yttrybe.com',strtolower(request()->getHost())],true))
                        && $this->isEntertainmentArticle(['title'=>$article->title,'description'=>$article->description??'']);
                })->map(fn (Article $article) => $this->ownedStory($article))->values()->all();
        });
        $articles = Cache::get('news:landing:entertainment', Cache::get('news:landing:last-good', []));
        $articles = array_merge($owned, is_array($articles)?$articles:[]);
        $articles = array_values(array_filter($articles, fn($article) => $this->isEntertainmentArticle($article)));
        $location = mb_strtolower(trim($location));
        $selectedCountry = $this->countryForNewsFocus($location);
        // A busy city overseas should not displace this audience's previews from the global cache.
        if ($location !== '' && in_array($scope, ['for-you', 'local'], true)) {
            $key = $ownedKey.':preview-focus:'.sha1($location);
            $previews = Cache::remember($key, now()->addMinutes(5), function () use ($location, $selectedCountry) {
                return $this->previewQuery($location, $selectedCountry)->limit(4)->get()
                    ->map(fn (Article $article) => $this->ownedStory($article))->all();
            });
            $articles = collect(array_merge($articles, $previews))->unique('url')->values()->all();
        }
        $isLocal = function (array $article) use ($location, $selectedCountry): bool {
            if ($location === '') return false;
            if ($selectedCountry && ! empty($article['country_code'])) return mb_strtolower($article['country_code']) === mb_strtolower($selectedCountry['code']);
            if (! empty($article['city'])) return mb_strtolower($article['city']) === $location;
            $text = mb_strtolower(($article['title'] ?? '') . ' ' . ($article['description'] ?? '') . ' ' . ($article['source'] ?? '') . ' ' . ($article['city'] ?? '') . ' ' . ($article['country_code'] ?? ''));

            return str_contains($text, $location);
        };
        $filtered = array_values(array_filter($articles, function (array $article) use ($scope, $isLocal) {
            $local = $isLocal($article);
            return $scope === 'local' ? $local : ($scope === 'international' ? !$local : true);
        }));
        if ($scope === 'for-you') {
            $local = array_values(array_filter($filtered, $isLocal));
            $global = array_values(array_filter($filtered, fn ($article) => ! $isLocal($article)));
            // Give original reporting a discoverable link ahead of derivative previews.
            $guides = array_values(array_filter($local, fn ($article) => $article['is_original_guide'] ?? false));
            usort($guides, fn ($left, $right) => strcmp($right['published_at'] ?? '', $left['published_at'] ?? ''));
            $previews = array_values(array_filter($local, fn ($article) => $article['is_event_preview'] ?? false));
            usort($previews, fn ($left, $right) => strcmp($right['published_at'] ?? '', $left['published_at'] ?? ''));
            $lead = array_slice(array_merge(array_slice($guides, 0, 1), $previews), 0, 4);
            $regional = [];
            foreach (['ng', 'gb', 'us', 'kr'] as $country) {
                $story = collect($global)->first(fn ($article) => ($article['country_code'] ?? '') === $country);
                if ($story) $regional[] = $story;
            }
            // Keep local original coverage visible in the six-card homepage grid.
            if (count($lead) < 2) {
                $lead = collect(array_merge($lead, $local))->unique('url')->take(2)->all();
            }
            return collect(array_merge($lead, $regional, $filtered))->unique('url')->take(30)->values()->all();
        }
        return array_slice($filtered, 0, 30);
    }

    private function ownedStory(Article $article): array
    {
        return [
            'title' => $article->title, 'description' => strip_tags($article->description ?? ''),
            'url' => route('news.show', $article->slug), 'image' => $article->image_url,
            'source' => $article->source_name ?: '9YT !TRYBE', 'author' => $article->author,
            'published_at' => $article->published_at?->toIso8601String(),
            'country_code' => strtolower($article->country_code ?? ''), 'city' => $article->city,
            'is_event_preview' => $article->source_event_id !== null && $article->event_preview_status === 'published',
            'is_original_guide' => $article->category === 'event-guide'
                && app(\App\Services\SEO\NewsIndexability::class)->indexable($article),
        ];
    }

    private function countryForNewsFocus(string $location): ?array
    {
        return collect(app(WorldLocationCatalog::class)->countries())->first(fn ($country) =>
            in_array(mb_strtolower($location), [mb_strtolower($country['name']), mb_strtolower($country['code'])], true));
    }

    private function previewQuery(string $location, ?array $country): Builder
    {
        $query = Article::where('type', 'news')->where('is_published', true)
            ->where('event_preview_status', 'published')->whereNotNull('source_event_id')
            ->where('published_at', '<=', now())->whereNotNull('slug')->where('slug', '!=', '');
        if ($location !== '') {
            $focus = mb_strtolower($location);
            if ($country) {
                $query->whereRaw('UPPER(country_code) = ?', [strtoupper($country['code'])]);
            } else {
                $query->whereRaw('LOWER(city) = ?', [$focus]);
            }
        }
        return $query->orderByDesc('published_at')->orderByDesc('id');
    }

    public function eventPreviewPage(string $location, string $search): LengthAwarePaginator
    {
        $query = $this->previewQuery($location, $this->countryForNewsFocus($location));
        if ($search !== '') {
            $query->where(fn ($q) => $q->where('title', 'like', '%'.$search.'%')
                ->orWhere('description', 'like', '%'.$search.'%'));
        }
        return $query->paginate(12)
            ->appends(array_filter(['scope' => 'event-previews', 'location' => $location, 'q' => $search], fn ($value) => $value !== ''))
            ->through(fn (Article $article) => $this->ownedStory($article));
    }

    public function refreshLandingArticles(): int
    {
        $feeds = [
            'https://feeds.bbci.co.uk/news/entertainment_and_arts/rss.xml' => 'BBC Entertainment & Arts',
            'https://www.billboard.com/feed/' => 'Billboard',
            'https://rss.modernghana.com/entertainment.xml' => 'Modern Ghana Entertainment',
            'https://www.bellanaija.com/category/music/feed/' => 'BellaNaija Music',
            'https://www.bellanaija.com/category/movies-tv/feed/' => 'BellaNaija Film & TV',
            'https://www.theguardian.com/music/rss' => 'The Guardian Music',
            'https://www.theguardian.com/film/rss' => 'The Guardian Film',
            'https://variety.com/feed/' => 'Variety',
            'https://www.soompi.com/feed' => 'Soompi',
            'https://www.vogue.com/feed/rss' => 'Vogue',
        ];
        $articles = [];
        if (config('services.news.currents.api_key')) {
            $freeStories = Cache::remember('news:currents:landing:v1', now()->addHours(2), function () {
                $budgetKey = 'news:currents:requests:'.now()->utc()->format('Y-m-d');
                Cache::add($budgetKey, 0, now()->utc()->endOfDay());
                if (Cache::increment($budgetKey) > 240) return [];
                try {
                    $response = Http::connectTimeout(3)->timeout(8)->acceptJson()
                        ->withToken(config('services.news.currents.api_key'))
                        ->get('https://api.currentsapi.services/v1/search', [
                            'query'=>'music OR film OR television OR fashion', 'language'=>'en', 'page_size'=>20,
                            'start_date'=>now()->utc()->subDays(6)->format('Y-m-d\\TH:i:s\\Z'),
                        ]);
                    if (!$response->successful()) return [];
                    return collect($response->json('news', []))->filter(fn ($item) => ($item['language'] ?? 'en') === 'en')
                        ->map(fn ($item) => ['title'=>$item['title'] ?? '', 'description'=>$item['description'] ?? '',
                            'url'=>$item['url'] ?? '', 'image'=>$item['image'] ?? '',
                            'source'=>parse_url($item['url'] ?? '', PHP_URL_HOST) ?: 'Publisher',
                            'published_at'=>$item['published'] ?? null, 'country_code'=>$item['country'] ?? ''])
                        ->all();
                } catch (\Throwable $error) { return []; }
            });
            $articles = array_merge($articles, is_array($freeStories) ? $freeStories : []);
        }
        // Optional aggregator coverage; verified publisher feeds work without a key.
        $key = config('services.news.gnews.api_key');
        if ($key && !config('services.news.free_only', true)) {
            try {
                $response = Http::connectTimeout(2)->timeout(4)->get('https://gnews.io/api/v4/top-headlines', [
                    'category' => 'entertainment', 'lang' => 'en', 'max' => 10, 'apikey' => $key,
                ]);
                if ($response->successful()) foreach ($response->json('articles', []) as $article) {
                    $articles[] = ['title' => $article['title'], 'description' => $article['description'] ?? '',
                        'url' => $article['url'], 'image' => $article['image'] ?? '',
                        'source' => $article['source']['name'] ?? 'Entertainment news', 'published_at' => $article['publishedAt'] ?? ''];
                }
            } catch (\Throwable $e) { /* Publisher feeds remain available. */ }
        }
        foreach ($feeds as $url => $source) {
            try {
                $response = Http::timeout(4)->get($url);
                if (!$response->ok()) continue;
                $xml = @simplexml_load_string($response->body(), \SimpleXMLElement::class, LIBXML_NONET);
                if (!$xml) continue;
                foreach (array_slice(iterator_to_array($xml->channel->item ?? [], false), 0, 10) as $item) {
                    $media = $item->children('http://search.yahoo.com/mrss/');
                    $image = isset($media->thumbnail) ? (string) $media->thumbnail->attributes()->url : '';
                    if (!$image && isset($media->content)) $image = (string) $media->content->attributes()->url;
                    if (!$image && isset($item->enclosure) && str_starts_with((string) $item->enclosure->attributes()->type, 'image/')) $image = (string) $item->enclosure->attributes()->url;
                    if (!$image) {
                        $content = $item->children('http://purl.org/rss/1.0/modules/content/');
                        $markup = (string) ($content->encoded ?? $item->description);
                        if (preg_match('/<img[^>]+src=[\"\']([^\"\']+)/i', $markup, $match)) $image = html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    }
                    $articles[] = [
                        'title' => (string) $item->title,
                        'description' => html_entity_decode(strip_tags((string) $item->description), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                        'url' => (string) $item->link,
                        'image' => $image,
                        'source' => $source,
                        'country_code' => match (true) { str_contains($url, 'modernghana') => 'gh', str_contains($url, 'bellanaija') => 'ng', str_contains($url, 'bbci') || str_contains($url, 'theguardian') => 'gb', str_contains($url, 'soompi') => 'kr', default => 'us' },
                        'published_at' => (string) $item->pubDate,
                    ];
                }
            } catch (\Throwable $e) {
                // Keep the last usable cache when a publisher is unavailable.
            }
        }
        $articles = $this->normalizeArticles(array_values(array_filter($articles, fn($article) => $this->isEntertainmentArticle($article))), 100);
        if ($articles) {
            Cache::forever('news:landing:last-good', $articles);
            Cache::put('news:landing:entertainment', $articles, now()->addDay());
            Cache::put('news:landing:updated-at', now()->toIso8601String(), now()->addDay());
        }
        return count($articles);
    }

    public function isEntertainmentArticle(array $article): bool
    {
        $title = mb_strtolower(html_entity_decode($article['title'] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $text = $title . ' ' . mb_strtolower(strip_tags($article['description'] ?? ''));
        // Dedicated publisher sections plus a topic gate keep broad RSS stories out.
        if (preg_match('/\b(politics|political|elections?|midterms?|parliament|president|prime minister|minister|ministry|ministries|government|senate|congress|legislation|stock market|mortgage|inflation|tax policy|banking|corporate|summit|business conference|investment conference|property expo|trade expo|violence|assault|abuse|health advice)\b/u', $title)) return false;
        // A sporting fixture can contain a music keyword in its proper name.
        if (preg_match('/\b(music city bowl|super bowl)\b/u', $title)
            && ! preg_match('/\b(halftime|half-time|perform(?:s|er|ers|ance|ing|ed)?|sing(?:s|er|ing)?|concert|anthem|soundtrack)\b/u', $title)) return false;
        return (bool) preg_match('/\b(fashion|runway|couture|fashion week|streetwear|designer|designers|red carpet|style icon|music|musician|musicians|musical|singer|singers|song|songs|songwriter|album|albums|rapper|rap|hip.hop|r.b|concert|concerts|tour|band|bands|dj|djs|film|films|filmmaker|movie|movies|cinema|actor|actors|actress|actresses|acting|entertainer|entertainers|entertainment|celebrity|celebrities|hollywood|nollywood|television|tv|comedy|comedian|theatre|theater|performance|performer|dance|dancer|dancing|festival|festivals|grammy|oscars|billboard hot|reality show|streaming|box office|soundtrack|screen icons)\b/u', $text);
    }

    public function getArticles(?string $query = null): array
    {
        $query = $query ?: config('services.news.default_query');
        $provider = config('services.news.provider', 'gnews');
        if (config('services.news.free_only', true) && in_array($provider, ['gnews', 'newsapi', 'x'], true)) $provider = 'rss';
        $cacheMinutes = (int) config('services.news.cache_minutes', 60);
        $cacheKey = 'news:' . $provider . ':' . Str::slug($query).':'.Cache::get('public:articles:revision', '0');

        return Cache::remember($cacheKey, now()->addMinutes($cacheMinutes), function () use ($provider, $query) {
            $localArticles = $this->fetchLocalArticles($query);
            
            // If provider is local, don't even try external to save time/resources
            if ($provider === 'local') {
                return $localArticles;
            }

            $externalArticles = [];
            try {
                if ($provider === 'x') {
                    $externalArticles = $this->fetchFromX($query);
                } elseif ($provider === 'newsapi') {
                    $externalArticles = $this->fetchFromNewsApi($query);
                } elseif ($provider === 'gnews') {
                    $externalArticles = $this->fetchFromGnews($query);
                }
            } catch (\Throwable $e) {
                // Fail silently for external providers to keep the site running
                report($e);
            }

            if (empty($externalArticles)) {
                $externalArticles = $this->fetchFromRssFeeds();
            }

            // Merge local and external articles, prioritizing local
            $merged = array_merge($localArticles, $externalArticles);

            return $this->normalizeArticles($merged);
        });
    }

    /**
     * Return homepage news without making external HTTP or AI requests.
     *
     * The scheduled news refresh keeps the shared cache warm. On a cold cache,
     * fall back to locally stored articles so the homepage remains fast.
     */
    public function getHomepageArticles(?string $query = null): array
    {
        $query = $query ?: config('services.news.default_query');
        $provider = config('services.news.provider', 'gnews');
        $cacheKey = 'news:' . $provider . ':' . Str::slug($query);
        $cachedArticles = Cache::get($cacheKey);

        if (is_array($cachedArticles)) {
            return $cachedArticles;
        }

        // A cold shared cache should still be fast: serve a short-lived local cache
        // instead of making every first visitor rebuild the database fallback.
        $localCacheKey = 'news:homepage-local:'.\App\Support\ReleaseRevision::current().':'.Str::slug($query);

        return Cache::remember($localCacheKey, now()->addMinutes(10), function () use ($query) {
            return $this->normalizeArticles($this->fetchLocalArticles($query));
        });
    }

    public function warmCache(?string $query = null): array
    {
        $query = $query ?: config('services.news.default_query');
        $provider = config('services.news.provider', 'gnews');
        $cacheMinutes = (int) config('services.news.cache_minutes', 60);
        $cacheKey = 'news:' . $provider . ':' . Str::slug($query);

        Cache::forget($cacheKey);

        return $this->getArticles($query);
    }

    private function fetchFromGnews(string $query): array
    {
        $apiKey = config('services.news.gnews.api_key');
        $baseUrl = rtrim(config('services.news.gnews.base_url', 'https://gnews.io/api/v4'), '/');
        $language = config('services.news.language', 'en');
        $max = (int) config('services.news.max_results', 20);

        if (empty($apiKey)) {
            return [];
        }

        $externalArticles = [];
        $url = "{$baseUrl}/search";
        $params = [
            'q' => $query,
            'lang' => $language,
            'max' => $max,
            'token' => $apiKey,
        ];

        try {
            $response = Http::timeout(5)
                ->when(app()->environment('local'), fn($h) => $h->withoutVerifying())
                ->get($url, $params);
            
            if ($response->successful()) {
                $articles = $response->json()['articles'] ?? [];
                
                foreach ($articles as $article) {
                    $externalArticles[] = [
                        'title' => $article['title'] ?? '',
                        'description' => $article['description'] ?? '',
                        'url' => $article['url'] ?? '',
                        'image' => $article['image'] ?? $article['urlToImage'] ?? '',
                        'source' => $article['source']['name'] ?? 'GNews',
                        'published_at' => $article['publishedAt'] ?? now()->toIso8601String(),
                        'author' => $article['source']['name'] ?? 'Editorial',
                    ];
                }
            }
        } catch (\Exception $e) {
            \Log::warning("Failed to fetch from GNews: " . $e->getMessage());
        }

        return $externalArticles;
    }

    private function fetchFromNewsApi(string $query): array
    {
        $apiKey = config('services.news.newsapi.api_key');
        $baseUrl = rtrim(config('services.news.newsapi.base_url', 'https://newsapi.org/v2'), '/');
        $language = config('services.news.language', 'en');
        $max = (int) config('services.news.max_results', 20);

        if (empty($apiKey)) {
            return [];
        }

        try {
            $response = Http::timeout(5)->get("{$baseUrl}/everything", [
                'q' => $query,
                'language' => $language,
                'pageSize' => $max,
                'sortBy' => 'publishedAt',
                'apiKey' => $apiKey,
            ]);
        } catch (\Throwable $e) {
            return [];
        }

        if (!$response->ok()) {
            return [];
        }

        $payload = $response->json();
        $articles = $payload['articles'] ?? [];

        return collect($articles)->map(function (array $article) {
            return [
                'title' => $article['title'] ?? '',
                'description' => $article['description'] ?? '',
                'url' => $article['url'] ?? '',
                'image' => $article['urlToImage'] ?? '',
                'source' => $article['source']['name'] ?? 'Unknown',
                'published_at' => $article['publishedAt'] ?? '',
                'author' => $article['author'] ?? 'Unknown',
            ];
        })->values()->all();
    }

    private function fetchFromX(string $query): array
    {
        $bearerToken = config('services.x.bearer_token');
        if (empty($bearerToken)) {
            return [];
        }

        $language = config('services.news.language', 'en');
        $maxResults = max(5, min(100, (int) config('services.news.max_results', 20)));
        $baseQuery = $query ?: config('services.news.x.default_query', 'entertainment OR culture OR pop culture OR music OR film OR celebrity');
        $searchQuery = trim("{$baseQuery} -is:retweet lang:{$language}");

        try {
            $response = Http::withToken($bearerToken)
                ->acceptJson()
                ->timeout(5)
                ->get('https://api.twitter.com/2/tweets/search/recent', [
                    'query' => $searchQuery,
                    'max_results' => $maxResults,
                    'tweet.fields' => 'created_at,author_id',
                    'expansions' => 'author_id',
                    'user.fields' => 'name,username,profile_image_url',
                ]);
        } catch (\Throwable $e) {
            return [];
        }

        if (!$response->ok()) {
            return [];
        }

        $payload = $response->json();
        $tweets = $payload['data'] ?? [];
        $users = collect($payload['includes']['users'] ?? [])->keyBy('id');

        return collect($tweets)->map(function (array $tweet) use ($users) {
            $user = $users->get($tweet['author_id'], []);
            $username = $user['username'] ?? 'twitter';
            $text = trim(preg_replace('/\s+/', ' ', $tweet['text'] ?? ''));

            return [
                'title' => Str::limit($text, 90),
                'description' => Str::limit($text, 160),
                'url' => "https://twitter.com/{$username}/status/{$tweet['id']}",
                'image' => $user['profile_image_url'] ?? '',
                'source' => $user['name'] ?? 'X',
                'published_at' => $tweet['created_at'] ?? now()->toIso8601String(),
                'author' => $user['name'] ?? $username,
            ];
        })->unique('url')->values()->all();
    }

    private function fetchFromRssFeeds(): array
    {
        $feeds = config('services.news.rss_feeds', []);
        $max = (int) config('services.news.max_results', 20);

        if (empty($feeds) || !is_array($feeds)) {
            $feeds = [
                'https://www.vogue.com/rss',
                'https://www.gq.com/feed/rss',
                'https://www.vanityfair.com/feed/rss',
                'https://www.hypebeast.com/feed',
                'https://www.elle.com/rss/all.xml',
            ];
        }

        // Limit feeds to process to prevent timeout (max 5 feeds per hit)
        // Shuffle to get varied content on different cache refreshes
        $feedsToProcess = collect($feeds)->shuffle()->take(5)->all();
        $articles = [];
        $startTime = microtime(true);

        foreach ($feedsToProcess as $feedUrl) {
            // Check if we are running out of time (faster fail for homepage, limit to 4s total)
            if (microtime(true) - $startTime > 4) {
                break;
            }

            try {
                $response = Http::timeout(1)
                    ->when(app()->environment('local'), fn($h) => $h->withoutVerifying())
                    ->get($feedUrl);
                if (!$response->ok()) {
                    continue;
                }

                $xml = @simplexml_load_string($response->body());
                if (!$xml) {
                    continue;
                }

                $items = $xml->channel->item ?? [];
                foreach ($items as $item) {
                    $title = (string) ($item->title ?? '');
                    $link = (string) ($item->link ?? '');
                    $description = strip_tags((string) ($item->description ?? ''));
                    $publishedAt = (string) ($item->pubDate ?? '');
                    $sourceName = (string) ($xml->channel->title ?? 'RSS');

                    $image = '';
                    $media = $item->children('http://search.yahoo.com/mrss/');
                    if ($media && isset($media->content)) {
                        $attributes = $media->content->attributes();
                        $image = (string) ($attributes['url'] ?? '');
                    }

                    if (empty($image) && isset($item->enclosure)) {
                        $enclosureAttributes = $item->enclosure->attributes();
                        $image = (string) ($enclosureAttributes['url'] ?? '');
                    }

                    $articles[] = [
                        'title' => $title,
                        'description' => $description,
                        'url' => $link,
                        'image' => $image,
                        'source' => $sourceName,
                        'published_at' => $publishedAt,
                        'author' => $sourceName,
                    ];
                }
            } catch (\Throwable $e) {
                continue;
            }
        }

        return collect($articles)
            ->unique('url')
            ->sortByDesc('published_at')
            ->take($max)
            ->values()
            ->all();
    }

    private function fetchLocalArticles(?string $query = null): array
    {
        try {
            $queryBuilder = Article::where('is_published', true)
                ->where('published_at', '<=', now())
                ->where('type', 'news');

            if ($query) {
                $defaultQuery = trim(config('services.news.default_query'));
                $currentQuery = trim($query);

                // If query matches default, return all published articles
                if ($currentQuery === $defaultQuery || empty($currentQuery)) {
                    return $queryBuilder->orderBy('published_at', 'desc')
                        ->limit(20)
                        ->get()
                        ->map(function ($article) {
                            return [
                                'title' => $article->title,
                                'description' => $article->description,
                                'url' => $article->public_url,
                                'image' => $article->image_url ?? '',
                                'source' => $article->source_name,
                                'published_at' => $article->published_at ? $article->published_at->toIso8601String() : now()->toIso8601String(),
                                'author' => $article->author,
                            ];
                        })
                        ->toArray();
                }

                // Handle composite queries (e.g., "fashion OR lifestyle")
                if (str_contains($currentQuery, ' OR ')) {
                    $terms = explode(' OR ', $currentQuery);
                    $queryBuilder->where(function ($q) use ($terms) {
                        foreach ($terms as $term) {
                            $term = trim($term);
                            $q->orWhere('title', 'like', "%{$term}%")
                              ->orWhere('description', 'like', "%{$term}%")
                              ->orWhere('content', 'like', "%{$term}%");
                        }
                    });
                } else {
                    $queryBuilder->where(function ($q) use ($query) {
                        $q->where('title', 'like', "%{$query}%")
                          ->orWhere('description', 'like', "%{$query}%")
                          ->orWhere('content', 'like', "%{$query}%");
                    });
                }
            }

            return $queryBuilder->orderBy('published_at', 'desc')
                ->limit(10)
                ->get()
                ->map(function ($article) {
                    return [
                        'title' => $article->title,
                        'description' => $article->description,
                        'url' => $article->public_url,
                        'image' => $article->image_url ?? '', // Use accessor
                        'source' => $article->source_name,
                        'published_at' => $article->published_at ? $article->published_at->toIso8601String() : now()->toIso8601String(),
                        'author' => $article->author,
                    ];
                })
                ->toArray();
        } catch (\Throwable $e) {
            report($e);
            return [];
        }
    }

    private function normalizeArticles(array $articles, ?int $limit = null): array
    {
        $maxAgeDays = (int) config('services.news.max_age_days', 60);
        $maxResults = $limit ?? (int) config('services.news.max_results', 20);
        $now = now();

        $normalized = collect($articles)
            ->map(function ($article) use ($now) {
                $publishedAt = $article['published_at'] ?? null;
                $parsed = null;

                if (!empty($publishedAt)) {
                    try {
                        $parsed = Carbon::parse($publishedAt);
                    } catch (\Throwable $e) {
                        $parsed = null;
                    }
                }

                $article['published_at'] = $parsed?->toIso8601String();
                $article['_published_at'] = $parsed ?: $now;
                $article['description'] = Str::limit(strip_tags((string) ($article['description'] ?? '')), 280, '');
                if (!empty($article['image']) && !in_array(parse_url($article['image'], PHP_URL_SCHEME), ['http', 'https'], true)) $article['image'] = '';

                return $article;
            })
            ->filter(fn ($article) => $this->isEntertainmentArticle($article))
            ->filter(fn ($article) => !empty($article['title']) && in_array(parse_url($article['url'] ?? '', PHP_URL_SCHEME), ['http', 'https'], true))
            ->filter(function ($article) use ($maxAgeDays, $now) {
                if (!$article['_published_at'] instanceof Carbon) {
                    return true;
                }

                return $article['_published_at']->diffInDays($now) <= $maxAgeDays;
            })
            ->unique(function ($article) {
                $url = trim((string) ($article['url'] ?? ''));
                if ($url !== '') {
                    return $url;
                }

                return Str::slug((string) ($article['title'] ?? ''));
            })
            ->sortByDesc(function ($article) {
                return $article['_published_at'];
            })
            ->values()
            ->map(function ($article) {
                unset($article['_published_at']);
                return $article;
            })
            ->take($maxResults)
            ->all();

        return $normalized;
    }
}
