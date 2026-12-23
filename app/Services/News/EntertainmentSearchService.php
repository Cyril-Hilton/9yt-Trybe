<?php
namespace App\Services\News;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

final class EntertainmentSearchService
{
    public function __construct(private readonly NewsService $news) {}

    public function search(string $query, string $period = 'recent'): array
    {
        $query = trim(mb_substr($query, 0, 80));
        $period = $period === 'archive' ? 'archive' : 'recent';
        if (!$this->news->isEntertainmentArticle(['title'=>$query,'description'=>'entertainment fashion'])) {
            return ['articles'=>[],'status'=>'filtered','message'=>'No entertainment or fashion stories matched that search.'];
        }
        $cached = array_values(array_filter($this->news->getLandingArticles(), fn ($article) => str_contains(mb_strtolower(($article['title']??'').' '.($article['description']??'')), mb_strtolower($query))));
        $owned = \App\Models\Article::where('type','news')->where('is_published',true)->where('published_at','<=',now())
            ->where(function($builder) use ($query) { $builder->where('title','like','%'.$query.'%')->orWhere('description','like','%'.$query.'%'); })
            ->latest('published_at')->limit(30)->get()->filter(function($article) {
                $host=strtolower(parse_url($article->source_url??'',PHP_URL_HOST)?:'');
                return (!$host || in_array($host,[strtolower(request()->getHost()),strtolower(parse_url(config('app.url'),PHP_URL_HOST)?:''),'9yttrybe.com','www.9yttrybe.com'],true))
                    && $this->news->isEntertainmentArticle(['title'=>$article->title,'description'=>$article->description]);
            })->map(fn($article)=>['title'=>$article->title,'description'=>Str::limit(strip_tags($article->description??''),260,''),'url'=>$article->public_url,'image'=>$article->image_url,'source'=>$article->source_name?:'9YT !TRYBE°','published_at'=>$article->published_at?->toIso8601String(),'country_code'=>strtolower($article->country_code??''),'city'=>$article->city])->all();
        $cached=collect(array_merge($owned,$cached))->unique('url')->values()->all();
        $providers = [];
        if (config('services.news.currents.api_key')) $providers[] = 'currents';
        if (!config('services.news.free_only', true) && config('services.news.gnews.api_key')) $providers[] = 'gnews';
        if (!config('services.news.free_only', true) && config('services.news.newsapi.api_key')) $providers[] = 'newsapi';
        if (!$providers) return ['articles'=>$cached,'status'=>'cached','message'=>'Showing stories available in our feed. More stories are temporarily unavailable.'];
        $key = 'news:search:entertainment:v2:'.hash('sha256',mb_strtolower($query).'|'.$period.'|'.implode(',',$providers).'|'.Cache::get('public:articles:revision','0'));
        $result = Cache::get($key);
        if (is_array($result)) return $result;
        $safeQuery = '"'.str_replace(['"','\\'], ' ', $query).'" AND (entertainment OR music OR film OR fashion)';
        foreach ($providers as $provider) {
            try {
                $params = ['q'=>$safeQuery,'sortby'=>'relevance','lang'=>'en','max'=>20,'apikey'=>config('services.news.gnews.api_key')];
                $url = rtrim(config('services.news.gnews.base_url'),'\/').'/search';
                if ($provider === 'currents') {
                    $budgetKey = 'news:currents:requests:'.now()->utc()->format('Y-m-d');
                    Cache::add($budgetKey, 0, now()->utc()->endOfDay());
                    if (Cache::increment($budgetKey) > (int) config('services.news.currents.daily_budget', 200)) continue;
                    $params = ['query'=>$safeQuery,'language'=>'en','page_size'=>20,'start_date'=>now()->utc()->subDays(6)->format('Y-m-d\\TH:i:s\\Z')];
                    $url = 'https://api.currentsapi.services/v1/search';
                } elseif ($provider === 'newsapi') {
                    $params = ['q'=>$safeQuery,'sortBy'=>'relevancy','language'=>'en','pageSize'=>20,'apiKey'=>config('services.news.newsapi.api_key')];
                    $url = rtrim(config('services.news.newsapi.base_url'),'\/').'/everything';
                }
                if ($provider !== 'currents' && $period === 'recent') $params['from'] = now()->subDays(30)->toIso8601String();
                $client = Http::connectTimeout(3)->timeout(8)->acceptJson();
                if ($provider === 'currents') $client->withToken(config('services.news.currents.api_key'));
                $response = $client->get($url,$params);
                if (!$response->successful()) continue;
                $articles = [];
                foreach ($response->json($provider === 'currents' ? 'news' : 'articles',[]) as $item) {
                    $article = ['title'=>trim((string)($item['title']??'')),'description'=>Str::limit(strip_tags((string)($item['description']??'')),260,''),'url'=>$item['url']??'','image'=>$item['image']??$item['urlToImage']??'','source'=>$item['source']['name']??(parse_url($item['url']??'',PHP_URL_HOST)?:'Publisher'),'published_at'=>$item['publishedAt']??$item['published']??null];
                    try { $article['published_at'] = $article['published_at'] ? \Carbon\Carbon::parse($article['published_at'])->toIso8601String() : null; } catch (\Throwable $error) { $article['published_at'] = null; }
                    if (($item['language']??'en') !== 'en') continue;
                    if (!$article['title'] || !$this->news->isEntertainmentArticle($article) || !in_array(parse_url($article['url'],PHP_URL_SCHEME),['http','https'],true)) continue;
                    if ($article['image'] && !in_array(parse_url($article['image'],PHP_URL_SCHEME),['http','https'],true)) $article['image']='';
                    $articles[]=$article;
                }
                $result=['articles'=>collect(array_merge($articles,$cached))->unique('url')->take(30)->values()->all(),'status'=>'live','message'=>$provider === 'currents' ? 'Showing coverage from the past seven days available on the free news feed.' : ($period==='archive'?'Archive coverage depends on the publisher and provider plan.':null)];
                Cache::put($key,$result,now()->addMinutes(20));
                return $result;
            } catch (\Throwable $error) { /* Other providers or cached stories remain usable. */ }
        }
        $result=['articles'=>$cached,'status'=>'unavailable','message'=>'More stories are temporarily unavailable. You can browse the latest feed and try again shortly.'];
        Cache::put($key,$result,now()->addMinutes(2));
        return $result;
    }
}
