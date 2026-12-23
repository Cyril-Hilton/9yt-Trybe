<?php

use App\Http\Controllers\Public\NewsController;
use App\Services\News\NewsService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
config(['database.default'=>'sqlite', 'database.connections.sqlite.database'=>':memory:', 'cache.default'=>'array']);
DB::purge('sqlite');
Http::preventStrayRequests();
Schema::create('companies', fn (Blueprint $table) => $table->id());
Schema::create('admins', fn (Blueprint $table) => $table->id());
foreach (['2025_10_29_000001_create_events_table.php','2026_01_14_120000_create_news_articles_table.php',
    '2026_02_01_000001_add_blog_fields_to_news_articles_table.php','2026_12_06_210000_add_source_event_previews_to_articles.php'] as $migration) {
    (require database_path('migrations/'.$migration))->up();
}
DB::table('companies')->insert(['id'=>1]);
function ensureNews(bool $ok,string $message): void { if (! $ok) throw new RuntimeException($message); }
$now=now()->startOfMinute();
$story=['type'=>'news','description'=>'Music concert preview','source_name'=>'9YT !TRYBE event previews','source_url'=>'https://9yttrybe.com/events/test','published_at'=>$now->copy()->subDay(),'is_published'=>true];
for ($i=1;$i<=17;$i++) {
    DB::table('events')->insert(['id'=>$i,'company_id'=>1,'slug'=>'concert-'.$i,'title'=>'Concert '.$i,'start_date'=>$now,'end_date'=>$now->copy()->addDay()]);
    DB::table('news_articles')->insert(array_merge($story,['source_event_id'=>$i,'event_preview_status'=>$i===17?'source_hold':'published',
        'is_published'=>$i!==16, 'published_at'=>$i===15?$now->copy()->addDay():$story['published_at'],
        'title'=>'Concert preview '.$i,'slug'=>'event-preview-'.$i,'city'=>$i===14?'Paris':'Accra','country_code'=>$i===14?'FR':'GH']));
}
for ($i=0;$i<105;$i++) DB::table('news_articles')->insert(array_merge($story,['title'=>'Music review '.$i,'slug'=>'music-'.$i,'source_name'=>'9YT !TRYBE','city'=>'New York','country_code'=>'US','published_at'=>$now]));
$syndicated=[];
foreach (['ng','gb','us','kr'] as $country) $syndicated[]=['title'=>'Music review from '.$country,'description'=>'Album review','source'=>'Entertainment desk','url'=>'https://publisher.example/'.$country,'country_code'=>$country];
Cache::put('news:landing:entertainment',$syndicated);
$news=app(NewsService::class);
$cards=array_slice($news->getLandingArticles('for-you','Accra'),0,6);
ensureNews(count(array_filter($cards,fn($c)=>($c['is_event_preview']??false)&&$c['city']==='Accra'))===4,'Accra originals disappeared behind other markets.');
ensureNews(count(array_unique(array_column($cards,'url')))===6,'Duplicate homepage story.');
ensureNews(! $news->isEntertainmentArticle(['title'=>'Penn State to face Kentucky in Music City Bowl']),'Football fixture was classified as music.');
ensureNews($news->isEntertainmentArticle(['title'=>'Singer to perform the Super Bowl halftime show']),'Halftime music reporting was rejected.');
$controller=app(NewsController::class);
function edition(NewsController $controller, array $params): array {
    $r=Request::create('/api/news','GET',['scope'=>'event-previews',...$params]);
    app()->instance('request',$r);
    return $controller->index($r)->getData(true);
}
$a=edition($controller,['location'=>'Accra']); $b=edition($controller,['location'=>'Accra','page'=>2]); $world=edition($controller,[]);
ensureNews($a['total']===13 && count($a['articles'])===12 && $b['count']===1,'Pagination or publication filtering failed.');
ensureNews(!in_array($b['articles'][0]['url'],array_column($a['articles'],'url'),true),'Pages overlap.');
ensureNews($world['total']===14 && edition($controller,['location'=>'Ghana'])['total']===13 && edition($controller,['location'=>'Paris'])['total']===1,'Country, city or world catalog is wrong.');
ensureNews(edition($controller,['q'=>'preview 13','expand'=>'1'])['count']===1,'Archive search leaked to a provider.');
ensureNews(collect($a['articles'])->every(fn ($c)=>$c['is_event_preview']&&$c['city']==='Accra'),'Unverified content appeared in archive.');
$filtered = edition($controller, ['location' => 'Accra', 'q' => 'Concert']);
parse_str(parse_url($filtered['next_page_url'], PHP_URL_QUERY), $next);
ensureNews($filtered['total'] === 13 && $next['location'] === 'Accra' && $next['q'] === 'Concert'
    && $next['scope'] === 'event-previews' && $next['page'] === '2', 'Pagination lost an archive filter.');
ensureNews(edition($controller, ['location' => 'Paris', 'q' => 'preview 13'])['total'] === 0, 'A city filter leaked an unrelated keyword match.');
$archiveRequest = Request::create('/news', 'GET', ['scope' => 'event-previews', 'location' => 'Accra', 'q' => 'Concert']);
app()->instance('request', $archiveRequest);
view()->share('errors', new Illuminate\Support\ViewErrorBag());
$view = $controller->index($archiveRequest);
$html = $view->renderSections()['content'];
ensureNews(preg_match('~<form[^>]+aria-label="Event previews"[^>]*>(.*?)</form>~s', $html, $form) === 1, 'No visible archive filters.');
foreach (['scope' => 'event-previews', 'q' => 'Concert', 'location' => 'Accra'] as $name => $value) {
    ensureNews(str_contains($form[1], 'name="'.$name.'"') && str_contains($form[1], 'value="'.$value.'"'), 'Missing archive filter '.$name);
}
ensureNews(! str_contains($form[1], 'name="expand"') && ! str_contains($form[1], 'name="page"'), 'Archive searches must reset to page one without provider expansion.');
echo "Passed homepage ranking, mixed headlines, archive pagination, locality, publication gates and search.\n";
