<?php
// Factual roundup and indexing checks in isolated SQLite. No AI or network requests.
use App\Models\Article;
use App\Models\Event;
use App\Services\SEO\BlogIndexability;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'cache.default' => 'array']);
config(['app.url' => 'https://9yttrybe.com']);
\Illuminate\Support\Facades\URL::forceRootUrl('https://9yttrybe.com');
\Illuminate\Support\Facades\URL::forceScheme('https');
DB::purge('sqlite'); DB::setDefaultConnection('sqlite');
Carbon::setTestNow('2026-12-11 12:00:00 UTC'); CarbonImmutable::setTestNow(Carbon::now());
Http::preventStrayRequests();
Schema::create('companies', fn (Blueprint $table) => $table->id());
Schema::create('admins', fn (Blueprint $table) => $table->id());
foreach (['2025_10_29_000001_create_events_table.php', '2025_11_27_112953_make_company_id_nullable_in_events_table.php', '2025_11_12_150000_add_external_event_fields_to_events_table.php', '2025_10_31_112216_add_region_to_events_table.php', '2026_12_06_120000_add_event_source_imports.php', '2026_01_14_120000_create_news_articles_table.php', '2026_02_01_000001_add_blog_fields_to_news_articles_table.php'] as $migration) {
    (require database_path('migrations/'.$migration))->up();
}
$checks=0;
$assert=static function(bool $ok,string $message) use (&$checks):void { if(!$ok) throw new RuntimeException($message); $checks++; };
$seed=static function(string $slug,string $region,string $starts):void {
    DB::table('events')->insert(['title'=>ucwords(str_replace('-', ' ', $slug)), 'slug'=>$slug, 'summary'=>'An announced evening with a verified date and venue.',
        'event_type'=>'single', 'start_date'=>$starts, 'end_date'=>CarbonImmutable::parse($starts)->addHours(4)->toDateTimeString(),
        'timezone'=>'Africa/Accra', 'location_type'=>'venue', 'venue_name'=>'National Theatre', 'region'=>$region,
        'city'=>'Accra', 'country_code'=>'GH', 'status'=>'approved', 'approved_at'=>now(), 'created_at'=>now(), 'updated_at'=>now()]);
};
$seed('accra-design-weekend','Greater Accra','2026-12-12 20:00:00');
$assert(Artisan::call('ai:generate-blog-posts',['--count'=>1,'--type'=>'whats-on','--auto-publish'=>true,'--only-if-new-events'=>true])===0,
    'Roundup command failed with one verified event.');
$assert(Article::where('category','whats-on')->count()===0,'One event produced a thin regional article.');
$seed('accra-jazz-night','Greater Accra','2026-12-13 20:00:00');
$seed('accra-dance-showcase','Greater Accra','2027-01-04 20:00:00');
$seed('lancashire-single-show','Lancashire','2026-12-14 20:00:00');
DB::table('events')->where('slug','lancashire-single-show')->update(['approved_at'=>now()->addMinute(), 'updated_at'=>now()->addMinute()]);
$assert(Artisan::call('ai:generate-blog-posts',['--count'=>1,'--type'=>'whats-on','--auto-publish'=>true,'--only-if-new-events'=>true])===0,
    'Factual roundup command failed with three verified events.');
$article=Article::where('category','whats-on')->firstOrFail();
$assert($article->is_published && str_contains($article->title,'Greater Accra') && str_contains($article->title,'Upcoming Dates') && !str_contains($article->title,'December 2026'),
    'A sparse newest region blocked a richer region or the roundup title was misleading.');
$assert(substr_count($article->content,'https://9yttrybe.com/events/')===3 && app(BlogIndexability::class)->indexable($article),
    'The roundup lacks three linked current events or sufficient factual content.');
$assert(str_contains($article->content, 'https://9yttrybe.com/places/accra')
    && str_contains($article->content, '8:00 PM GMT')
    && str_contains($article->content, 'Where: National Theatre, Accra')
    && str_contains($article->content, 'Dec 12, 2026 to Jan 04, 2027'),
    'The roundup lacks useful event-specific facts or a real local places link.');
$originalPublication = $article->published_at->toIso8601String();
Carbon::setTestNow('2026-12-11 14:00:00 UTC'); CarbonImmutable::setTestNow(Carbon::now());
config(['services.ai.blog.whats_on_regions' => ['Greater Accra']]);
DB::table('events')->where('slug','accra-jazz-night')->update(['summary'=>'Live jazz announced at the National Theatre in Accra.']);
$assert(Artisan::call('ai:generate-blog-posts',['--count'=>1,'--type'=>'whats-on','--auto-publish'=>true])===0,
    'The refreshed factual roundup failed.');
$article->refresh();
$assert($article->published_at->toIso8601String()===$originalPublication
    && str_contains($article->content,'Live jazz announced'),
    'A changed roundup lost its original publication date or did not update its facts.');
DB::table('events')->where('slug','accra-dance-showcase')->update(['start_date'=>'2026-12-01 20:00:00','end_date'=>'2026-12-02 00:00:00']);
$assert(!app(BlogIndexability::class)->indexable($article),'A stale roundup remained eligible for search indexing.');
Http::assertNothingSent();
echo "PASS {$checks} checks: minimum events, accurate timeframe, linked facts and places, preserved publication date, stale roundup indexing gate. Isolated database; no AI or network calls.\n";
