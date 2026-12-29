<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Company;
use App\Models\Conference;
use App\Models\Event;
use App\Models\Poll;
use App\Models\ShopProduct;
use App\Models\Survey;
use App\Models\Article;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class SitemapController extends Controller
{
    /**
     * Generate XML sitemap for search engines
     */
    public function index()
    {
        // The sitemap contains thousands of event URLs. Building it on every
        // crawler request needlessly repeats the same database work.
        $cacheKey = 'seo:sitemap:xml:v3';
        $cached = Cache::get($cacheKey);
        if (is_string($cached)) {
            return $this->xmlResponse($cached);
        }

        // Use array to build sitemap for better performance
        $urls = [];
        
        // Static public pages (only URLs that exist and should be indexed)
        $staticPages = [
            ['/', null, 'daily', '1.0'],
            ['/events', null, 'daily', '0.9'],
            ['/events/calendar', null, 'weekly', '0.7'],
            ['/gallery', null, 'weekly', '0.6'],
            ['/shop', null, 'weekly', '0.7'],
            ['/organizers', null, 'weekly', '0.6'],
            ['/polls', null, 'weekly', '0.6'],
            ['/news', null, 'daily', '0.7'],
            ['/places', null, 'daily', '0.7'],
            ['/blog', null, 'daily', '0.7'],
            ['/today', null, 'daily', '0.7'],
            ['/this-weekend', null, 'weekly', '0.7'],
            ['/jobs', null, 'monthly', '0.4'],
            ['/team', null, 'monthly', '0.4'],
            ['/about', null, 'monthly', '0.3'],
            ['/contact', null, 'monthly', '0.3'],
            ['/fee-calculator', null, 'monthly', '0.3'],
            ['/terms-and-conditions', null, 'yearly', '0.2'],
            ['/privacy-policy', null, 'yearly', '0.2'],
            ['/cookie-policy', null, 'yearly', '0.2'],
            ['/refund-policy', null, 'yearly', '0.2'],
            ['/disclaimer', null, 'yearly', '0.2'],
        ];

        foreach ($staticPages as [$path, $lastmod, $changefreq, $priority]) {
            $urls[] = $this->buildUrl($path, $lastmod, $changefreq, $priority);
        }

        // Events
        // Searchers looking for tickets need current dates. Keep past event
        // pages reachable as archives, but stop advertising them as upcoming
        // discovery targets in the sitemap.
        $events = Event::approved()->upcoming()
            ->select(['id', 'slug', 'updated_at', 'banner_image'])
            ->whereNotNull('slug')
            ->where('slug', '!=', '')
            ->orderBy('updated_at', 'desc')
            ->get();

        foreach ($events as $event) {
            $url = "/events/{$event->slug}";
            $image = $event->banner_image ? $event->banner_url : null;
            $urls[] = $this->buildUrl($url, $event->updated_at, 'weekly', '0.8', $image);
        }

        // A bounded set of useful, publicly crawlable city/neighbourhood directories.
        foreach (array_keys(\App\Http\Controllers\Public\PlacesDirectoryController::AREAS) as $area) {
            $urls[] = $this->buildUrl('/places/'.$area, null, 'daily', '0.7');
        }
        // City pages exist only where multiple approved future events make a
        // useful, factual guide. Unverified or empty places never enter XML.
        foreach (app(\App\Services\SEO\CityEventGuideCatalog::class)->entries() as $entry) {
            $urls[] = $this->buildUrl('/places/'.$entry['country_code'].'/'.$entry['slug'], null, 'daily', '0.7');
        }

        // Only owned, relevant published reporting belongs in our news sitemap.
        $newsService = app(\App\Services\News\NewsService::class);
        foreach (Article::where('type','news')->where('is_published',true)->where('published_at','<=',now())->whereNotNull('slug')->get() as $article) {
            $host = strtolower(parse_url($article->source_url ?? '', PHP_URL_HOST) ?: '');
            $owned = !$host || in_array($host,['9yttrybe.com','www.9yttrybe.com',strtolower(request()->getHost())],true);
            if ($owned && app(\App\Services\SEO\NewsIndexability::class)->indexable($article)
                && $newsService->isEntertainmentArticle(['title'=>$article->title,'description'=>$article->description??''])) {
                $urls[] = $this->buildUrl('/news/'.$article->slug,$article->updated_at,'daily','0.7',$article->image_url);
            }
        }

        // Region landing pages
        $regions = Event::approved()
            ->whereNotNull('region')
            ->where('region', '!=', '')
            ->distinct()
            ->pluck('region');

        foreach ($regions as $region) {
            $slug = Str::slug($region);
            $url = "/locations/{$slug}";
            $urls[] = $this->buildUrl($url, null, 'weekly', '0.6');
        }

        // Blog articles
        $blogArticles = Article::where('type', 'blog')
            ->select(['id', 'slug', 'updated_at', 'image_path', 'category', 'content'])
            ->where('is_published', true)
            ->where('published_at', '<=', now())
            ->whereNotNull('slug')
            ->where('slug', '!=', '')
            ->orderBy('updated_at', 'desc')
            ->get();

        foreach ($blogArticles as $article) {
            if (! app(\App\Services\SEO\BlogIndexability::class)->indexable($article)) {
                continue;
            }
            $url = "/blog/{$article->slug}";
            $image = $article->image_path ? $article->image_url : null;
            $urls[] = $this->buildUrl($url, $article->updated_at, 'weekly', '0.7', $image);
        }

        // Categories
        $categories = Category::active()
            ->select(['id', 'slug', 'updated_at'])
            ->whereNotNull('slug')
            ->where('slug', '!=', '')
            ->orderBy('updated_at', 'desc')
            ->get();

        foreach ($categories as $category) {
            $url = "/categories/{$category->slug}";
            $urls[] = $this->buildUrl($url, $category->updated_at, 'weekly', '0.6');
        }

        // Organizers
        $organizers = Company::where(function ($q) {
                $q->where('is_suspended', false)->orWhereNull('is_suspended');
            })
            ->select(['id', 'slug', 'updated_at'])
            ->whereNotNull('slug')
            ->where('slug', '!=', '')
            ->orderBy('updated_at', 'desc')
            ->get();

        foreach ($organizers as $organizer) {
            $url = "/organizers/{$organizer->slug}";
            $urls[] = $this->buildUrl($url, $organizer->updated_at, 'weekly', '0.6');
        }

        // Conferences (public registration)
        $conferences = Conference::where('status', 'active')
            ->select(['id', 'slug', 'updated_at'])
            ->whereNotNull('slug')
            ->where('slug', '!=', '')
            ->orderBy('updated_at', 'desc')
            ->get();

        foreach ($conferences as $conference) {
            $url = "/register/{$conference->slug}";
            $urls[] = $this->buildUrl($url, $conference->updated_at, 'weekly', '0.7');
        }

        // Surveys
        $surveys = Survey::where('status', 'active')
            ->select(['id', 'slug', 'updated_at'])
            ->whereNotNull('slug')
            ->where('slug', '!=', '')
            ->orderBy('updated_at', 'desc')
            ->get();

        foreach ($surveys as $survey) {
            $url = "/survey/{$survey->slug}";
            $urls[] = $this->buildUrl($url, $survey->updated_at, 'weekly', '0.5');
        }

        // Polls
        $polls = Poll::where('status', 'active')
            ->select(['id', 'slug', 'updated_at'])
            ->whereNotNull('slug')
            ->where('slug', '!=', '')
            ->orderBy('updated_at', 'desc')
            ->get();

        foreach ($polls as $poll) {
            $url = "/polls/{$poll->slug}";
            $urls[] = $this->buildUrl($url, $poll->updated_at, 'weekly', '0.6');
        }

        // Shop products
        $products = ShopProduct::where('status', 'approved')
            ->select(['id', 'slug', 'updated_at', 'image_path'])
            ->where('is_active', true)
            ->whereNotNull('slug')
            ->where('slug', '!=', '')
            ->orderBy('updated_at', 'desc')
            ->get();

        foreach ($products as $product) {
            $url = "/shop/{$product->slug}";
            $image = $product->image_path ? asset('storage/' . $product->image_path) : null;
            $urls[] = $this->buildUrl($url, $product->updated_at, 'weekly', '0.6', $image);
        }

        // Build complete sitemap XML
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $xml .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"';
        $xml .= ' xmlns:image="http://www.google.com/schemas/sitemap-image/1.1">' . "\n";
        $xml .= implode("\n", $urls);
        $xml .= "\n" . '</urlset>';

        Cache::put($cacheKey, $xml, now()->addMinutes(10));

        return $this->xmlResponse($xml);
    }

    /** Public XML can be compressed independently of the cache's raw copy. */
    private function xmlResponse(string $xml)
    {
        $headers = ['Content-Type' => 'application/xml; charset=UTF-8',
            'Cache-Control' => 'public, max-age=300', 'Vary' => 'Accept-Encoding'];
        if (preg_match('/(?:^|,)\s*gzip(?:\s*;\s*q=(?!0(?:\.0*)?(?:,|$))[0-9.]+)?\s*(?:,|$)/i',
            (string) request()->header('Accept-Encoding', '')) === 1) {
            $compressed = gzencode($xml, 6);
            if ($compressed !== false) {
                return response($compressed, 200, [...$headers, 'Content-Encoding' => 'gzip']);
            }
        }
        return response($xml, 200, $headers);
    }

    /**
     * Helper method to build URL entry for sitemap
     */
    private function buildUrl($path, $lastmod = null, $changefreq = 'weekly', $priority = '0.5', $image = null)
    {
        $url = '<url>';
        $url .= '<loc>' . e(url($path)) . '</loc>';

        if ($lastmod) {
            $url .= '<lastmod>' . $lastmod->toAtomString() . '</lastmod>';
        }

        $url .= '<changefreq>' . $changefreq . '</changefreq>';
        $url .= '<priority>' . $priority . '</priority>';

        if ($image) {
            $url .= '<image:image>';
            $url .= '<image:loc>' . e($image) . '</image:loc>';
            $url .= '</image:image>';
        }

        $url .= '</url>';

        return $url;
    }
}
