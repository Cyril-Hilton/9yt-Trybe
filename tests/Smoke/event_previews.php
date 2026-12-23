<?php

// Real isolated source imports and generated news; no external HTTP, model calls, mail or production writes.
use App\Models\Article;
use App\Models\Event;
use App\Models\EventSource;
use App\Models\EventSourceRecord;
use App\Services\EventSources\AnnouncedEventImporter;
use App\Services\News\EventPreviewPublisher;
use App\Services\News\NewsService;
use App\Services\News\OriginalEventGuidePublisher;
use App\Services\SEO\NewsIndexability;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

require dirname(__DIR__,2).'/vendor/autoload.php';
$app=require dirname(__DIR__,2).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
set_exception_handler(static function(Throwable $error):void{fwrite(STDERR,'FAIL '.get_class($error).': '.$error->getMessage()."\n");exit(1);});
config(['database.default'=>'sqlite','database.connections.sqlite.database'=>':memory:','cache.default'=>'array','queue.default'=>'sync','app.url'=>'https://9yttrybe.com','event_sources.horizon_days'=>1095]);
config(['services.news.currents.api_key'=>null,'services.news.gnews.api_key'=>null,'services.news.newsapi.api_key'=>null]);
Illuminate\Support\Facades\URL::forceRootUrl('https://9yttrybe.com');
DB::purge('sqlite');DB::setDefaultConnection('sqlite');
CarbonImmutable::setTestNow('2026-12-06 12:00:00 UTC');Carbon::setTestNow(CarbonImmutable::now());
Http::preventStrayRequests();Mail::fake();Storage::fake('public');
Schema::create('companies',fn(Blueprint $t)=>$t->id());Schema::create('admins',fn(Blueprint $t)=>$t->id());
foreach(['2025_10_29_000001_create_events_table.php','2025_11_27_112953_make_company_id_nullable_in_events_table.php','2025_11_12_150000_add_external_event_fields_to_events_table.php','2025_10_31_112216_add_region_to_events_table.php','2026_12_06_120000_add_event_source_imports.php','2026_01_14_120000_create_news_articles_table.php','2026_02_01_000001_add_blog_fields_to_news_articles_table.php','2026_12_06_210000_add_source_event_previews_to_articles.php'] as $migration)(require database_path('migrations/'.$migration))->up();
foreach(['event_tickets','event_orders'] as $name)Schema::create($name,function(Blueprint $t){$t->id();$t->unsignedBigInteger('event_id');});
Event::getEventDispatcher()->forget('eloquent.created: '.Event::class);Event::getEventDispatcher()->forget('eloquent.updated: '.Event::class);
$definition=['url'=>'https://calendar.example.com/events','name'=>'Official reviewed artist programme','format'=>'json','enabled'=>true,'official'=>true,'auto_publish'=>true,'verified_at'=>'2026-12-01T00:00:00Z','allowed_hosts'=>['calendar.example.com'],'ticket_hosts'=>['tickets.example.com'],'artwork_hosts'=>['images.example.com']];
config(['event_sources.sources'=>['zaamadisco-com'=>$definition,'live-gyakie-com'=>$definition,'bhimfestival-com'=>$definition,'music-feed'=>$definition,'unverified'=>[...$definition,'official'=>false,'verified_at'=>null],'mood-accra-weekly'=>$definition], 'event_previews.daily_limit'=>6,'event_previews.max_per_run'=>3]);
$base=['id'=>'zaama','title'=>'Zaama Disco','source_url'=>'https://calendar.example.com/events/zaama','start_date'=>'2026-12-20','end_date'=>'2026-12-20','timezone'=>'Africa/Accra','city'=>'Accra','country_code'=>'GH','venue_name'=>'Legon Sports Stadium','artwork_url'=>'https://images.example.com/zaama-flyer.jpg'];
$importer=app(AnnouncedEventImporter::class);$publisher=app(EventPreviewPublisher::class);$news=app(NewsService::class);$checks=0;
$assert=function(bool $condition,string $message)use(&$checks):void{if(!$condition)throw new RuntimeException($message);$checks++;};
$import=function(string $source,array $row)use($importer):Event{$report=$importer->import($source,[$row]);if($report['created']!==1&&$report['review']!==1)throw new RuntimeException('Fixture source import failed: '.json_encode($report));return EventSourceRecord::where('event_source_id',EventSource::where('key',$source)->value('id'))->where('external_id',$row['id'])->firstOrFail()->event;};
$zaama=$import('zaamadisco-com',$base);
$gyakie=$import('live-gyakie-com',[...$base,'id'=>'gyakie','title'=>'Gyakie Live – The New Dawn','source_url'=>'https://calendar.example.com/events/gyakie','start_date'=>'2026-12-12','end_date'=>'2026-12-12','venue_name'=>'Ghud Park','artwork_url'=>'https://images.example.com/gyakie-flyer.jpg']);
$bhimRow=[...$base,'id'=>'bhim','title'=>'BHIM Festival','source_url'=>'https://calendar.example.com/events/bhim','start_date'=>'2026-12-24T17:00:00Z','end_date'=>'2026-12-24','end_time_to_be_confirmed'=>true,'external_ticket_url'=>'https://tickets.example.com/events/bhim2026','artwork_url'=>'https://images.example.com/bhim-flyer.jpg'];
$bhim=$import('bhimfestival-com',$bhimRow);
$revision=Cache::get('public:articles:revision');$dry=$publisher->run(3,20,true);
$assert($dry['created']===3&&Article::count()===0,'Dry run wrote generated news or lost priority candidates.');
$assert(Cache::get('public:articles:revision')===$revision&&Cache::get('news:event-previews:new-cursor')===null,'Dry run changed article/cache state.');
$report=$publisher->run();$assert($report['created']===3&&Article::count()===3,'The three priority official events did not each create one original preview.');
$zaamaArticle=Article::where('source_event_id',$zaama->id)->firstOrFail();$bhimArticle=Article::where('source_event_id',$bhim->id)->firstOrFail();
$assert($zaamaArticle->is_published&&$zaamaArticle->type==='news'&&$zaamaArticle->country_code==='GH'&&$zaamaArticle->city==='Accra','Owned news type or factual location is wrong.');
$assert(str_contains($zaamaArticle->content,'start time is still to be confirmed')&&!str_contains($zaamaArticle->content,'00:00')&&!str_contains($zaamaArticle->content,'23:59'),'Date-only bounds were presented as genuine clocks.');
$assert(str_contains($bhimArticle->content,'17:00')&&!str_contains($bhimArticle->content,'announced finish')&&$bhimArticle->source_event_facts['ticket_url']===$bhimRow['external_ticket_url'],'Known start/unknown finish or actual official booking URL was changed.');
$assert($zaamaArticle->source_event_facts['source_url']===$base['source_url']&&$zaamaArticle->source_event_facts['event_url']===$zaama->public_url&&$zaamaArticle->image_path===$base['artwork_url'],'Official provenance, local event link or genuine flyer was lost.');
$assert(str_contains($zaamaArticle->content,'booking information')&&!str_contains($zaamaArticle->content,'tickets are on sale'),'Missing ticket URL produced a fictional sale claim.');
$assert(count(Cache::get('seo:indexnow:pending_urls',[]))===0
    && !app(NewsIndexability::class)->indexable($zaamaArticle),
    'Thin event previews were submitted or marked as standalone search pages.');
$newsView=file_get_contents(resource_path('views/public/news/show.blade.php'));
preg_match('/@push\(\x27head\x27\)(.*?)@endpush/s',$newsView,$head);
$schemaHtml=Illuminate\Support\Facades\Blade::render($head[1],['article'=>$bhimArticle,'owned'=>true,'indexable'=>false,'description'=>$bhimArticle->meta_description]);
$assert(!str_contains($schemaHtml,'<script type="application/ld+json">'),'Thin previews exposed standalone NewsArticle schema.');
$links=substr($newsView,strpos($newsView,'@if($owned && $article->event_preview_status'));
$links=substr($links,0,strpos($links,'<div class="mt-12'));
$linksHtml=Illuminate\Support\Facades\Blade::render($links,['article'=>$bhimArticle,'owned'=>true]);
$assert(str_contains($linksHtml,$bhimRow['external_ticket_url'])&&str_contains($linksHtml,$bhimRow['source_url'])&&str_contains($linksHtml,$bhim->public_url),'News detail did not render actual attributed ticket, announcement and event links.');
$cachedPath=App\Services\EventSources\SourceArtworkCache::relativePath($bhimArticle->image_path);Storage::disk('public')->put($cachedPath,'cached poster fixture');
$assert(str_contains($bhimArticle->image_url,'?v=')&&$bhimArticle->image_path===$bhimRow['artwork_url'],'News did not use the versioned cached flyer URL while preserving source ownership.');
foreach(['Zaama','Gyakie','BHIM'] as $query){$result=app(App\Services\News\EntertainmentSearchService::class)->search($query);$assert(collect($result['articles'])->contains(fn($item)=>str_contains($item['title'],$query)),'An initial priority preview is not reachable via news search: '.$query);}
$firstUpdated=$zaamaArticle->getRawOriginal('updated_at');$firstPublished=$zaamaArticle->getRawOriginal('published_at');$firstRevision=Cache::get('public:articles:revision');
CarbonImmutable::setTestNow('2026-12-06 13:00:00 UTC');Carbon::setTestNow(CarbonImmutable::now());
$report=$publisher->run();
$assert($report['created']===0&&$report['unchanged']===3&&Article::count()===3,'Repeat run duplicated unchanged event previews.');
$assert($zaamaArticle->fresh()->getRawOriginal('updated_at')===$firstUpdated&&$zaamaArticle->fresh()->getRawOriginal('published_at')===$firstPublished&&Cache::get('public:articles:revision')===$firstRevision,'Unchanged facts faked modification/publication dates or cache revisions.');
$visible=$news->getLandingArticles('local','Accra');
$assert(count($visible)===3&&collect($visible)->every(fn($item)=>$item['country_code']==='gh'&&$item['city']==='Accra'),'Original previews are missing from locally filtered news.');
$importer->import('zaamadisco-com',[[...$base,'start_date'=>'2026-12-21','end_date'=>'2026-12-21']]);$publisher->run();
$changed=$zaamaArticle->fresh();
$assert(str_contains($changed->description,'21 December 2026')&&$changed->source_facts_hash!==$zaamaArticle->source_facts_hash&&$changed->getRawOriginal('published_at')===$firstPublished,'Material official date update was lost or republished as new news.');
$assert($changed->slug===$zaamaArticle->slug&&$changed->getRawOriginal('updated_at')!==$firstUpdated,'Official update changed the article URL or failed to record a real modification.');
$assert(str_contains(collect($news->getLandingArticles('local','Accra'))->firstWhere('url',$changed->public_url)['description'],'21 December'),'Owned-news cache served stale facts after a committed update.');
$changed->update(['content'=>'An editor has rewritten this report.']);$editorUpdated=$changed->fresh()->getRawOriginal('updated_at');
$importer->import('zaamadisco-com',[[...$base,'start_date'=>'2026-12-22','end_date'=>'2026-12-22']]);$publisher->run();
$assert($changed->fresh()->content==='An editor has rewritten this report.'&&$changed->fresh()->event_preview_status==='editorial_hold'&&$changed->fresh()->getRawOriginal('updated_at')===$editorUpdated,'Automatic refresh overwrote editorial work or invented an editorial modification date.');
$gyakieArticle=Article::where('source_event_id',$gyakie->id)->firstOrFail();$gyakieArticle->update(['is_published'=>false,'published_at'=>null]);$publisher->run();
$assert(!$gyakieArticle->fresh()->is_published&&$gyakieArticle->fresh()->event_preview_status==='editorial_hold','An editor-unpublished preview was automatically republished.');
$bhimPublished=$bhimArticle->getRawOriginal('published_at');$importer->import('bhimfestival-com',[[...$bhimRow,'event_status'=>'cancelled']]);$publisher->run();
$assert(!$bhimArticle->fresh()->is_published&&$bhimArticle->fresh()->event_preview_status==='source_hold'&&$bhimArticle->fresh()->getRawOriginal('published_at')===$bhimPublished,'Cancelled official event remained public or lost its original publication date.');

// New event gates and exact foreign-country metadata.
$corporate=$import('music-feed',[...$base,'id'=>'corporate','title'=>'Banking Summit with Music Entertainment','artwork_url'=>'https://images.example.com/corporate.jpg']);
$weekly=$import('music-feed',[...$base,'id'=>'weekly','title'=>'Weekly Jazz Concert','recurrence'=>['frequency'=>'weekly','interval'=>1,'until'=>'2027-01-20']]);
$standing=$import('mood-accra-weekly',[...$base,'id'=>'mood-weekly/jazz/2026-12-20','title'=>'MOOD Weekly Jazz Concert']);
$missing=$import('music-feed',[...$base,'id'=>'missing','title'=>'Accra Music Concert','artwork_url'=>null]);
$draft=$import('unverified',[...$base,'id'=>'unverified','title'=>'Unverified Music Concert']);
$draft->update(['status'=>'approved','approved_at'=>now()]);
$paid=$import('music-feed',[...$base,'id'=>'paid','title'=>'Paid Local Music Concert']);DB::table('event_tickets')->insert(['event_id'=>$paid->id]);
$futureApproval=$import('music-feed',[...$base,'id'=>'future-approval','title'=>'Future Approved Music Concert']);$futureApproval->update(['approved_at'=>now()->addDay()]);
$paris=$import('music-feed',[...$base,'id'=>'paris','title'=>'Paris Jazz Concert','city'=>'Paris','country_code'=>'FR','timezone'=>'Europe/Paris','start_date'=>'2027-01-10T19:30:00+01:00','end_date'=>'2027-01-10T22:00:00+01:00','venue_name'=>'Paris Music Hall','artwork_url'=>'https://images.example.com/paris.jpg']);
$publisher->run();
$assert(Article::whereIn('source_event_id',[$corporate->id,$weekly->id,$standing->id,$missing->id,$draft->id,$paid->id,$futureApproval->id])->count()===0,'Corporate, standing recurrence, missing-artwork, paid/local, future-approved or unverified rows became news.');
$parisArticle=Article::where('source_event_id',$paris->id)->firstOrFail();
$assert($parisArticle->country_code==='FR'&&$parisArticle->city==='Paris'&&str_contains($parisArticle->content,'19:30 (Europe/Paris)')&&!str_contains($parisArticle->content,'Ghana'),'Foreign event preview inherited Ghana or shifted its actual local time.');
$assert(collect($news->getLandingArticles('local','Paris'))->contains(fn($item)=>$item['country_code']==='fr'&&$item['city']==='Paris'),'Foreign preview country/city was not exposed correctly in news.');
$forParis=$news->getLandingArticles('for-you','Paris');$assert($forParis[0]['country_code']==='fr'&&$forParis[0]['city']==='Paris','Paris for-you news incorrectly prioritised Ghana rather than the selected local area.');
CarbonImmutable::setTestNow('2026-12-06 13:05:00 UTC');Carbon::setTestNow(CarbonImmutable::now());
for($index=0;$index<12;$index++)Article::create(['title'=>'New US Music Story '.$index,'slug'=>'foreign-music-'.$index,'type'=>'news','description'=>'Original music entertainment reporting','content'=>'Original music details','source_name'=>'9YT','source_url'=>'https://9yttrybe.com/','country_code'=>'US','city'=>'New York','is_published'=>true,'published_at'=>now()]);
$assert(collect($news->getLandingArticles('local','Paris'))->contains(fn($item)=>$item['url']===$parisArticle->public_url),'Twelve newer foreign stories hid an older genuine Paris preview from its local news feed.');
$forParis=$news->getLandingArticles('for-you','Paris');$assert($forParis[0]['url']===$parisArticle->public_url,'Twelve newer foreign stories displaced the selected Paris preview from for-you priority.');
Cache::put('news:landing:entertainment',array_map(fn($index)=>['title'=>'International Music Story '.$index,'description'=>'Music entertainment','url'=>'https://publisher.example.com/music/'.$index,'country_code'=>'us'],range(1,50)),now()->addHour());
$assert(count($news->getLandingArticles('for-you','Paris'))===30&&count($news->getLandingArticles('international','Paris'))===30,'News display exceeded its bounded thirty-story presentation cap.');
$source=EventSource::where('key','music-feed')->firstOrFail();$source->update(['enabled'=>false]);$publisher->run();
$assert(!$parisArticle->fresh()->is_published,'Paused source left an automatically managed preview public.');
$source->update(['enabled'=>true]);$publisher->run();
$assert($parisArticle->fresh()->is_published,'A verified source resuming did not restore its unchanged, automatically held article.');
$record=$paris->fresh()->sourceRecord;$originalPayload=$record->payload;$record->payload=[...$originalPayload,'cancelled'=>true];$record->save();$publisher->run();
$assert(!$parisArticle->fresh()->is_published&&$parisArticle->fresh()->event_preview_status==='source_hold','An approved/reapproved event overrode an official cancelled source payload.');
$record->payload=$originalPayload;$record->save();$publisher->run();
$paris->update(['start_date'=>'2026-12-01 18:30:00','end_date'=>'2026-12-01 21:00:00']);
$record->payload=[...$originalPayload,'start_date'=>'2026-12-01T18:30:00+00:00','end_date'=>'2026-12-01T21:00:00+00:00','cancelled'=>true];$record->save();$publisher->run();
$assert(!$parisArticle->fresh()->is_published,'A dated archive bypassed an authoritative official cancellation.');
$paris->update(['start_date'=>$originalPayload['start_date'],'end_date'=>$originalPayload['end_date']]);$record->payload=$originalPayload;$record->save();$publisher->run();
$paris->update(['title'=>'An unsourced replacement music concert']);$publisher->run();
$assert(!$parisArticle->fresh()->is_published,'Unsourced manual event facts were attributed to the official announcement.');

// Future publication never leaks into detail or news; external source records stay excluded.
$future=Article::create(['title'=>'Future Music Concert','slug'=>'future-music-news','type'=>'news','description'=>'Music event preview','content'=>'Future preview','source_name'=>'9YT','source_url'=>'https://9yttrybe.com/','is_published'=>true,'published_at'=>now()->addDay()]);
$external=Article::create(['title'=>'External Music Concert','slug'=>'external-music-news','type'=>'news','description'=>'Music entertainment','source_name'=>'External publisher','source_url'=>'https://external-publisher.example.com/story','is_published'=>true,'published_at'=>now()]);
$assert(!collect($news->getLandingArticles())->contains(fn($item)=>str_contains($item['url'],'future-music-news')||str_contains($item['url'],'external-music-news')),'Future or externally copied article bypassed the owned-news gate.');
try{app(App\Http\Controllers\Public\NewsController::class)->show('future-music-news');$visibleFuture=true;}catch(Illuminate\Database\Eloquent\ModelNotFoundException){$visibleFuture=false;}
$assert(!$visibleFuture,'Future-dated news detail page was publicly accessible.');
$assert(!$news->isEntertainmentArticle(['title'=>'Banking Summit Music Entertainment','description'=>'music'])&&!$news->isEntertainmentArticle(['title'=>'Election Festival','description'=>'music']),'Strict entertainment filter allowed corporate or political news.');
$lock=Cache::lock('news:publish-event-previews',60);$lock->get();$assert(Artisan::call('news:publish-event-previews')===0&&str_contains(Artisan::output(),'already running'),'Preview command ignored its overlap lock.');$lock->release();
$assert(Cache::get(EventPreviewPublisher::HEALTH_KEY)['paid_api_requests']===0,'Preview health implied paid generation work.');
// The durable daily budget and publication claims survive cache clearing and editorial deletion.
for($index=0;$index<4;$index++)$import('music-feed',[...$base,'id'=>'more-'.$index,'title'=>'Accra Music Concert '.($index+1),'artwork_url'=>'https://images.example.com/extra-'.$index.'.jpg']);
$report=$publisher->run();
$assert($report['created']===2&&DB::table('event_preview_publications')->count()===6,'A repeated worker pass exceeded its durable six-per-day limit.');
$removed=Article::where('source_event_id',$bhim->id)->firstOrFail();$removed->delete();
$assert(DB::table('event_preview_publications')->where('event_id',$bhim->id)->value('article_id')===null,'Editorial deletion lost the permanent publication claim.');
Cache::forget('news:event-previews:new-cursor');Cache::forget('news:event-previews:existing-cursor');$report=$publisher->run();
$assert($report['created']===0&&!Article::where('source_event_id',$bhim->id)->exists(),'Cache clearing or article deletion bypassed the daily cap or recreated withdrawn news.');
$revision=Cache::get('public:articles:revision');$queued=Cache::get('seo:indexnow:pending_versions');$count=Article::count();
try{DB::transaction(function()use($base){Article::create(['title'=>'Rolled back Music Concert','slug'=>'rollback-news','type'=>'news','description'=>'Music preview','content'=>'Original content','source_name'=>'9YT','source_url'=>'https://9yttrybe.com/','is_published'=>true,'published_at'=>now()]);throw new RuntimeException('Fixture rollback');});}catch(RuntimeException){}
$assert(Article::count()===$count&&Cache::get('public:articles:revision')===$revision&&Cache::get('seo:indexnow:pending_versions')===$queued,'A rolled-back article leaked into public caches or the SEO queue.');

// Reproduce two separate ticket sources billing the same BHIM show and marketing it with a year and artist.
CarbonImmutable::setTestNow('2026-12-07 10:00:00 UTC'); Carbon::setTestNow(CarbonImmutable::now());
config(['event_previews.daily_limit'=>24]);
$variant = $import('music-feed',[...$bhimRow,'id'=>'partner-bhim','title'=>'BHIM Festival 2026 with Stonebwoy','venue_name'=>'Legon Sports Stadium, Accra']);
$matinee = $import('music-feed',[...$bhimRow,'id'=>'early-bhim','title'=>'BHIM Festival','start_date'=>'2026-12-24T13:00:00Z']);
$otherVenue = $import('music-feed',[...$bhimRow,'id'=>'bhim-other-venue','title'=>'BHIM Festival','venue_name'=>'Conference Hall']);
for ($index=0; $index<24; $index++) {
    $import('music-feed',[...$base,'id'=>'gh-queue-'.$index,'title'=>'December Music Concert '.($index+10)]);
}
foreach (['DE'=>'Berlin','CA'=>'Toronto','GB'=>'London'] as $country=>$city) {
    for ($index=1; $index<=4; $index++) {
        $import('music-feed',[...$base,'id'=>$country.'-'.$index,'title'=>'Music concert '.$city.' '.$index,'country_code'=>$country,'city'=>$city]);
    }
}
$before = DB::table('event_preview_publications')->count();
$first = $publisher->run();
$firstCountries=Event::whereIn('id',array_column($first['previews'],'event_id'))->distinct()->pluck('country_code');
$assert($first['created']===3 && $firstCountries->contains('GH') && $firstCountries->count()===3,'The batch did not share its three slots across Ghana and two other qualifying markets.');
foreach (range(1,14) as $_) $publisher->run();
$assert(DB::table('event_preview_publications')->count()-$before===24,'The publisher failed to respect its expanded UTC day budget.');
$assert(!Article::where('source_event_id',$variant->id)->exists(),'A second ticket feed generated another article for the same festival, including after editorial deletion.');
$assert(Article::where('source_event_id',$matinee->id)->exists() && Article::where('source_event_id',$otherVenue->id)->exists(),'Deduplication dropped a distinct time or venue.');
$assert(Article::where('country_code','DE')->count()>0 && Article::where('country_code','CA')->count()>0 && Article::where('country_code','GB')->count()>0,'An eligible international market was persistently starved.');
$guideResult=app(OriginalEventGuidePublisher::class)->run();
$assert($guideResult['status']==='created' && $guideResult['events']>=3,
    'New verified announcements did not produce one original city guide.');
$guide=Article::where('slug',$guideResult['slug'])->firstOrFail();
$assert($guide->source_event_id===null && $guide->category==='event-guide'
    && app(NewsIndexability::class)->indexable($guide)
    && substr_count($guide->content,'https://9yttrybe.com/events/')>=3
    && str_contains($guide->content,'Official announcement:'),
    'An original guide lacked verified links or the standalone news quality gate.');
$newsLead=$news->getLandingArticles('for-you','Accra');
$assert(($newsLead[0]['url']??null)===$guide->public_url
    && ($newsLead[0]['is_original_guide']??false),
    'The indexable original local guide was hidden behind derivative event previews.');
$assert(Article::where('slug',$guideResult['slug'])->count()===1,
    'The original guide duplicated its public URL.');
(require database_path('migrations/2026_12_06_210000_add_source_event_previews_to_articles.php'))->down();
$assert(!Schema::hasColumn('news_articles','source_event_id')&&!Schema::hasTable('event_preview_publications'),'Preview migration did not roll back its trace columns and publication ledger.');
Mail::assertNothingSent();Mail::assertNothingQueued();Http::assertNothingSent();
echo "PASS {$checks} checks: verified3-event publication, exact facts/times/flyers/links, idempotency, original publication dates, cache/SEO, editorial/cancellation/source holds, strict entertainment, foreign location, future guards, dry-run and lock. In-memory only.\n";
