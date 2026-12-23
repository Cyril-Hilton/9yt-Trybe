<?php

namespace App\Http\Controllers\Public;

use App\Http\Controllers\Controller;
use App\Services\News\NewsService;
use App\Models\Article;
use Illuminate\Http\Request;

class NewsController extends Controller
{
    public function __construct(
        private readonly NewsService $newsService
    )
    {
    }

    public function index(Request $request)
    {
        $request->validate(['q'=>'nullable|string|max:80','period'=>'nullable|in:recent,archive','location'=>'nullable|string|max:80','page'=>'nullable|integer|min:1|max:100000']);
        $query = $request->string('q')->trim()->value();
        $scope = in_array($request->input('scope'), ['for-you', 'local', 'international', 'event-previews'], true) ? $request->input('scope') : 'for-you';
        $location = trim((string) $request->input('location', $scope === 'event-previews' ? '' : 'Ghana'));
        $previews = $scope === 'event-previews' ? $this->newsService->eventPreviewPage($location, $query) : null;
        $articles = $previews ? $previews->items() : $this->newsService->getLandingArticles($scope, $location);
        $searchMessage = null;
        $searchStatus = null;
        if (! $previews && $query && $request->boolean('expand')) {
            $searchResult = app(\App\Services\News\EntertainmentSearchService::class)->search($query, $request->input('period','recent'));
            $articles = $searchResult['articles'];
            $searchMessage = $searchResult['message'];
            $searchStatus = $searchResult['status'];
        } elseif (! $previews && $query) {
            $needle = mb_strtolower($query);
            $articles = array_values(array_filter($articles, fn($article) => str_contains(mb_strtolower(($article['title'] ?? '') . ' ' . ($article['description'] ?? '')), $needle)));
        }
        $aiDigest = null;

        // Fetch calls commonly send Accept: */*. The route itself is the source
        // of truth here, so API callers always receive lightweight JSON.
        if ($request->wantsJson() || $request->is('api/*')) {
            return response()->json([
                'query' => $query,
                'search_status' => $searchStatus,
                'message' => $searchMessage,
                'count' => count($articles),
                ...($previews ? ['total' => $previews->total(), 'next_page_url' => $previews->nextPageUrl()] : []),
                'articles' => $articles,
                'ai_digest' => $aiDigest,
                'updated_at' => \Illuminate\Support\Facades\Cache::get('news:landing:updated-at'),
            ]);
        }

        return view('public.news.index', [
            'articles' => $articles,
            'query' => $query,
            'aiDigest' => $aiDigest,
            'previews' => $previews,
            'scope' => $scope,
            'location' => $location,
            'searchMessage' => $searchMessage,
            'searchStatus' => $searchStatus,
        ]);
    }
    public function show(string $slug)
    {
        $article = Article::where('type', 'news')->where('is_published', true)->where('published_at', '<=', now())->where('slug', $slug)->firstOrFail();
        abort_unless($this->newsService->isEntertainmentArticle(['title'=>$article->title,'description'=>$article->description??'']),404);
        return view('public.news.show',compact('article'));
    }

}
