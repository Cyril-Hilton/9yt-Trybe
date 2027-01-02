<?php
namespace App\Services\Operations;
use Illuminate\Support\Facades\{Cache,DB,Http,Mail,Schema};
final class OperationsAgent
{
 public function incident(string $category,string $summary,array $context=[]): void {
  if(!Schema::hasTable('operations_incidents'))return;
  // Only caller-selected operational facts; never request bodies, credentials or account identifiers.
  $context=array_intersect_key($context,array_flip(['path','status','duration_ms','job','exit_code','error_type']));
  $key=hash('sha256',$category.'|'.$summary.'|'.($context['path']??$context['job']??''));
  $row=DB::table('operations_incidents')->where('fingerprint',$key)->first();
  if($row)DB::table('operations_incidents')->where('id',$row->id)->update(['occurrences'=>DB::raw('occurrences + 1'),'last_seen_at'=>now(),'status'=>'open','resolved_at'=>null,'context'=>json_encode($context),'updated_at'=>now()]);
  else DB::table('operations_incidents')->insertOrIgnore(['fingerprint'=>$key,'category'=>$category,'summary'=>mb_substr($summary,0,500),'context'=>json_encode($context),'status'=>'open','occurrences'=>1,'first_seen_at'=>now(),'last_seen_at'=>now(),'created_at'=>now(),'updated_at'=>now()]);
 }
    public function hasOpenSourceRefreshIncident(): bool
    {
        return Schema::hasTable('operations_incidents') && DB::table('operations_incidents')
            ->where('category', 'source-refresh')->where('status', 'open')->exists();
    }

 public function resolve(string $category,?string $path=null,?string $job=null): void {
  if(!Schema::hasTable('operations_incidents'))return;
  foreach(DB::table('operations_incidents')->where('category',$category)->where('status','open')->get() as $r){$c=json_decode($r->context??'{}',true);if($path!==null&&($c['path']??null)!==$path)continue;if($job!==null&&($c['job']??null)!==$job)continue;DB::table('operations_incidents')->where('id',$r->id)->update(['status'=>'resolved','resolved_at'=>now(),'updated_at'=>now()]);}
 }
 public function snapshot(): array {
  $count=fn($table,$fn=null)=>!Schema::hasTable($table)?null:($fn?$fn(DB::table($table)):DB::table($table)->count());
  return [...app(CoverageMetrics::class)->collect(),'generated_at_utc'=>gmdate('c'),'scheduler_heartbeat'=>Cache::get('scheduler:last-heartbeat'),'agent_heartbeat'=>Cache::get('operations:last-heartbeat'),
   'events_upcoming'=>$count('events',fn($q)=>$q->where('status','approved')->where('end_date','>=',now())->count()),
   'events_added_7_days'=>$count('events',fn($q)=>$q->where('created_at','>=',now()->subDays(7))->count()),
   'events_external'=>$count('events',fn($q)=>$q->where('is_external',true)->where('end_date','>=',now())->count()),
   'published_articles'=>$count((new \App\Models\Article)->getTable(),fn($q)=>$q->where('is_published',true)->count()),
   'support_replies_7_days'=>$count('support_inbox_messages',fn($q)=>$q->where('replied_at','>=',now()->subDays(7))->count()),
   'support_needs_review'=>$count('support_inbox_messages',fn($q)=>$q->whereIn('status',['needs_review','reply_failed','reply_sending'])->count()),
   'chat_needs_review'=>$count('chat_messages',fn($q)=>$q->where('status','pending')->count()),
   'outreach_contacted_7_days'=>$count('outreach_prospects',fn($q)=>$q->where('last_contacted_at','>=',now()->subDays(7))->count()),
   'outreach_opted_out'=>$count('outreach_prospects',fn($q)=>$q->whereNotNull('opted_out_at')->count()),
   'source_records_needing_review'=>$count('event_source_records',fn($q)=>$q->where('review_status','needs_review')->count()),
   'health'=>Cache::get('operations:public-health',[]),
   'seo_indexability'=>Cache::get('seo:indexability:last-audit',[]),
   'search_console'=>Cache::get('seo:gsc:last-audit',[]),
   'hosting_case'=>app(HostingCase::class)->summary(),
   'proactive_manager'=>Cache::get(ProactiveOperationsManager::HEALTH_KEY,[]),
   'social_flyer_health'=>Cache::get(\App\Services\EventSources\SocialFlyerVision::HEALTH_KEY,[]),
   'recent_runs'=>Schema::hasTable('operations_runs')?DB::table('operations_runs')->where('job','!=','weekly-report')->orderByDesc('id')->limit(15)->get()->map(fn($r)=>['job'=>$r->job,'status'=>$r->status,'finished_at'=>$r->finished_at])->all():[],
   'open_incidents'=>Schema::hasTable('operations_incidents')?DB::table('operations_incidents')->where('status','open')->select('id','category','summary','context','occurrences','first_seen_at','last_seen_at')->limit(30)->get()->all():[]];
 }
 public function reportBody(): string {
  $s=$this->snapshot();$lines=['9YT !TRYBE operations report','Generated: '.$s['generated_at_utc'],'',...app(CoverageMetrics::class)->reportLines($s),'','Operational totals:'];
  foreach(['scheduler_heartbeat','agent_heartbeat','events_upcoming','events_added_7_days','events_external','published_articles','support_replies_7_days','support_needs_review','chat_needs_review','outreach_contacted_7_days','outreach_opted_out','source_records_needing_review'] as $key)$lines[]=str_replace('_',' ',$key).': '.($s[$key]??'Not available');
  $manager=$s['proactive_manager'];$lines[]='';$lines[]='Proactive coverage actions:';
  $lines[]='Last pass: '.($manager['at']??'Not yet recorded').' / '.($manager['status']??'Not yet recorded');
  foreach(($manager['actions']??[])as $action)$lines[]=($action['action']??'unknown').': '.($action['status']??'unknown').'; approved events added '.($action['observed_new_approved']??0).'; verified sources added '.($action['observed_new_verified_sources']??0).'; flyers added '.($action['observed_flyers_added']??0);
  $vision=$s['social_flyer_health'];$lines[]='Flyer reader: '.($vision['status']??'Not yet recorded').'; HTTP '.($vision['http_status']??0).'; duration '.($vision['duration_ms']??0).' ms';
  $seo=is_array($s['seo_indexability'])?$s['seo_indexability']:[];
  $lines[]='Public SEO eligibility: '.($seo['status']??'not yet checked').'; checked '.($seo['checked_at']??'never').'; original news guides in sitemap '.($seo['checks']['original_guides_in_sitemap']??'unknown').'; failed site checks '.implode(', ',$seo['failed_checks']??[]).'. This is a site-side audit, not Google indexing or organic traffic.';
  $lines[]=$this->searchConsoleEvidence()['summary'];
  if($s['hosting_case'])$lines[]=HostingCase::reportLine($s['hosting_case']);
  $lines[]='';$lines[]='Open incidents: '.count($s['open_incidents']);foreach($s['open_incidents']as $i)$lines[]='#'.$i->id.' '.$i->category.': '.$i->summary;
  $lines[]='';$lines[]='Recent operational checks:';foreach($s['recent_runs']as $r)$lines[]=$r['job'].': '.$r['status'].' / '.($r['finished_at']??'not finished');
  $lines[]='';$lines[]='Outreach counts mean messages accepted by the mail transport, not inbox delivery or client conversions. Public listings require verified source dates. Source coverage is limited to configured official feeds. Payments, refunds, permissions and code deployment are not delegated to customer messages or external feeds.';
  $lines[]='Operations dashboard: '.url('/admin/operations');return implode("\n",$lines);
 }
 public function weeklyReport(bool $force=false): bool {
  $period=now(config('operations.timezone'))->format('o-W');$lock=Cache::lock('operations:weekly-report',120);if(!$lock->get())return false;
  try{$key=['job'=>'weekly-report','period'=>$period];$claimed=DB::table('operations_runs')->insertOrIgnore($key+['status'=>'sending','started_at'=>now(),'created_at'=>now(),'updated_at'=>now()]);if(!$claimed)return false;
   try{Mail::raw($this->reportBody(),fn($m)=>$m->to(config('operations.report_email'))->subject('9YT !TRYBE weekly operations report — '.$period));DB::table('operations_runs')->where($key)->update(['status'=>'completed','finished_at'=>now(),'updated_at'=>now()]);return true;}
   catch(\Throwable $e){DB::table('operations_runs')->where($key)->update(['status'=>'review_required','finished_at'=>now(),'updated_at'=>now()]);$this->incident('report-delivery','Weekly report delivery needs review before retrying.',['error_type'=>class_basename($e)]);return false;}
  }finally{$lock->release();}
 }
 private function dailyResultSnapshot(array $metrics): array {
  $c=$metrics['coverage'];$g=$metrics['growth'];$t=$metrics['traffic'];
  return ['upcoming'=>(int)$c['upcoming'],'countries'=>count(array_diff_key($c['countries'],['Unknown'=>0])),
   'with_flyers'=>(int)$c['with_flyers'],'searchable_city_guides'=>(int)($c['searchable_city_guides']??0),
   'repeatable_calendars'=>(int)$c['verified_indexed_calendars_24h'],
   'source_failures'=>(int)$c['source_failures'],'search_referrals_7d'=>(int)$t['seven_day_search_referrals'],
   'completed_day_visits'=>(int)$t['yesterday_visits'],'search_visits_7d'=>(int)$t['seven_day_search_visits'],
   'ready_prospects'=>(int)$g['ready'],'replies'=>(int)$g['replied'],'conversions'=>(int)$g['converted']];
 }
 private function searchConsoleEvidence(): array {
  $action='To verify organic clicks, grant a private read-only service account access to the sc-domain:9yttrybe.com Search Console property, configure its credential file outside the app, enable the integration, and run seo:check-google. Never count site referrers as verified Google clicks.';
  if(!config('search_console.enabled',false))return [
   'summary'=>'Google Search Console: disabled; verified organic clicks and impressions unavailable. Search-referrer visits are a separate site estimate.',
   'priority'=>'Search measurement: integration disabled. '.$action,
  ];
  $credential=(string)config('search_console.service_account_file','');
  if($credential===''||!is_file($credential)||!is_readable($credential))return [
   'summary'=>'Google Search Console: enabled but its private credential file is missing or unreadable; verified organic clicks and impressions unavailable.',
   'priority'=>'Search measurement: private Search Console credential missing or unreadable. '.$action,
  ];
  $audit=Cache::get('seo:gsc:last-audit');
  if(!is_array($audit)||$audit===[])return [
   'summary'=>'Google Search Console: credential configured, but no successful read-only audit is recorded; verified organic clicks and impressions unavailable.',
   'priority'=>'Search measurement: run seo:check-google and confirm the service account has property read access. Site referrers are not verified Google clicks.',
  ];
  $checked=is_string($audit['checked_at']??null)?strtotime($audit['checked_at']):false;
  $now=now()->timestamp;
  $fresh=$checked!==false&&$checked<=$now+300&&$checked>=$now-48*3600;
  $window=$audit['performance_window']??null;
  $validWindow=is_array($window)&&count($window)===2
   &&preg_match('/^\d{4}-\d{2}-\d{2}$/D',(string)($window[0]??''))
   &&preg_match('/^\d{4}-\d{2}-\d{2}$/D',(string)($window[1]??''))
   &&$window[0]<=$window[1];
  $measured=in_array($audit['status']??null,['healthy','needs_attention'],true)
   &&$fresh&&$validWindow
   &&is_int($audit['web_clicks']??null)&&$audit['web_clicks']>=0
   &&is_int($audit['web_impressions']??null)&&$audit['web_impressions']>=0;
  if(!$measured)return [
   'summary'=>'Google Search Console: latest read-only audit is unavailable, incomplete or older than 48 hours; verified organic clicks and impressions unavailable.',
   'priority'=>'Search measurement: rerun seo:check-google and review the seo-search-console incident if it fails. Do not use cached or referrer-based counts as verified Google clicks.',
  ];
  $summary='Google Search Console (verified API data, '.$window[0].' to '.$window[1].'): web clicks '.$audit['web_clicks'].'; web impressions '.$audit['web_impressions'].'. Site search-referrer visits are a separate measure. URL inspections sample pages, not the whole index.';
  if($audit['status']==='needs_attention')$summary.=' The sitemap or sampled URL check needs attention.';
  return ['summary'=>$summary,'priority'=>null];
 }
 private function socialOutcomeEvidence(array $traffic): string {
  $result=Cache::get(\App\Services\Growth\BufferOutcomes::CACHE_KEY);
  $siteVisits=(int)($traffic['seven_day_visit_sources']['social']??0);
  $todaySiteVisits=(int)($traffic['today_visit_sources']['social']??0);
  $platformVisits=$traffic['seven_day_social_platform_visits']??[];
  if(!is_array($result)||($result['status']??null)!=='checked'
   ||!is_array($result['channels']??null)
   ||!is_array($result['window']??null)||count($result['window'])!==2
   ||!is_string($result['checked_at']??null)
   ||($checked=strtotime($result['checked_at']))===false
   ||$checked<now()->timestamp-48*3600||$checked>now()->timestamp+300)
   return 'Owned social outcomes: Buffer metrics not freshly verified. Site-recorded social-attributed visits: '.$todaySiteVisits.' today, '.$siteVisits.' in the today-inclusive seven-day window. This does not establish platform reach or conversions.';
  $parts=[];
  foreach(['instagram'=>'Instagram','tiktok'=>'TikTok','x'=>'X'] as $key=>$label){
   $row=$result['channels'][$key]??null;
   if(!is_array($row))continue;
   if(($row['status']??null)!=='measured'){$parts[]=$label.' unavailable';continue;}
   $parts[]=$label.' '.max(0,(int)($row['sent_posts']??0)).' sent posts, '
    .(($row['views']??null)===null?'views not reported':(int)$row['views'].' views').', '
    .(($row['reach']??null)===null?'reach not reported':(int)$row['reach'].' reach').', '
    .(($row['impressions']??null)===null?'impressions not reported':(int)$row['impressions'].' impressions');
  }
  $entries=[];
  foreach(['instagram'=>'Instagram','tiktok'=>'TikTok','x'=>'X'] as $key=>$label)
   $entries[]=$label.' '.max(0,(int)($platformVisits[$key]??0));
  return 'Owned social outcomes (Buffer sent posts, '.$result['window'][0].' to '.$result['window'][1].'): '
   .($parts?implode('; ',$parts):'no channel metrics available').'. Site-recorded social-attributed visits: '.$todaySiteVisits.' today, '.$siteVisits.' in the today-inclusive seven-day window ('.implode('; ',$entries).'). Site and Buffer windows differ by one day. Reach and views happen on social platforms; site visits attributed by tags or referrers are measured separately and do not prove new followers or conversions.';
 }
 public function dailyProgress(?array $metrics=null,?array $previous=null): string {
  $m=$metrics??app(CoverageMetrics::class)->collect();$c=$m['coverage'];$g=$m['growth'];$t=$m['traffic'];
  $socialConfigured=(bool)config('buffer_social.enabled',false)
   && trim((string)config('buffer_social.api_key',''))!==''
   && trim((string)config('buffer_social.organization_id',''))!==''
   && collect(['instagram','tiktok','twitter'])->contains(fn($service)=>trim((string)config('buffer_social.'.$service.'_channel_id',''))!==''
       && ($service!=='tiktok'||(bool)config('buffer_social.tiktok_photo_enabled',false)));
  $socialQueued=$socialConfigured&&Schema::hasTable('operations_runs')
   ? DB::table('operations_runs')->where('job','buffer-social')->where('status','completed')
       ->where('period','like',now('Africa/Accra')->toDateString().':%')->count() : 0;
  $browsed=array_filter($t['seven_day_section_visits']??[],fn($count)=>$count>0);arsort($browsed);
  $channels=array_filter($t['seven_day_visit_sources']??[],fn($count)=>$count>0);arsort($channels);
  $topSection=$browsed ? (string)array_key_first($browsed) : 'not measured';
  $topChannel=$channels ? (string)array_key_first($channels) : 'not measured';
  $completedDayPages=Schema::hasTable('growth_daily_metrics')
   ? app(GrowthMetricStore::class)->forDay(now('UTC')->subDay()->toDateString()) : null;
  $pageSummary=static function(string $section) use ($completedDayPages): string {
   $pages=GrowthMetricStore::topPublicPages($completedDayPages,$section);
   if($pages===[])return 'none measured';
   return implode('; ',array_map(static fn(array $page): string => $page['url'].' '
    .($page['minimum']===$page['views'] ? $page['views'] : $page['minimum'].'–'.$page['views']).' views',$pages));
  };
  $countryCount=count(array_diff_key($c['countries'],['Unknown'=>0]));
  $lines=['9YT !TRYBE daily progress','Date: '.now(config('operations.timezone'))->toDateString(),'',
   'Results observed',
   'Upcoming approved events: '.$c['upcoming'].' in '.$countryCount.' countries; specific artwork: '.$c['with_flyers'].'; missing: '.$c['missing_flyers'].'.',
   'Healthy verified repeatable calendars with upcoming approved events refreshed in 24 hours: '.$c['verified_indexed_calendars_24h'].' / goal 1,000; gap '.max(0, 1000 - $c['verified_indexed_calendars_24h']).'. Refreshed but empty: '.($c['repeatable_without_upcoming_24h'] ?? 0).'. All source refreshes: '.$c['sources_refreshed_24h'].'; failures: '.$c['source_failures'].'.',
   'Source cycle conversion in 24 hours: '.($c['verified_sources_attempted_24h'] ?? 0).' verified calendars attempted; '.($c['attempted_without_completed_cycle_24h'] ?? 0).' have no clean full-cycle success. Partial multi-page attempts do not count toward the 1,000-source goal.',
   'Worldwide discovery search partitions sampled: '.($c['discovery']['markets_sampled'] ?? 0).' / '.($c['discovery']['markets_configured'] ?? 0).'. These are markets searched for leads, not countries with published events or verified sources.',
   'Searchable city event guides backed by at least three approved upcoming events: '.($c['searchable_city_guides'] ?? 0).'. Empty cities and unverified source leads do not create public guide pages.',
   'Latest official iCalendar discovery: '.($c['organizer_discovery']['attempted'] ?? 0).' sites checked; '.($c['organizer_discovery']['verified'] ?? 0).' verified; '.($c['organizer_discovery']['held'] ?? 0).' held. Hold reasons: '.(! empty($c['organizer_discovery']['hold_reasons'])
    ? implode('; ',array_map(fn($reason,$count)=>$reason.': '.$count,array_keys($c['organizer_discovery']['hold_reasons']),$c['organizer_discovery']['hold_reasons']))
    : 'none recorded').'. Held sites are not counted as active sources.',
   'Estimated visits yesterday: '.$t['yesterday_visits'].'; seven days: '.$t['seven_day_visits'].'; search-referred estimated visits: '.$t['seven_day_search_visits'].'.',
   'Complete-day traffic trend: yesterday '.($t['yesterday_visits']??0).'; previous day '.($t['day_before_yesterday_visits']??0).'. Investigate any decline against site health, acquisition sources, and published content; these are estimated sessions, not unique people.',
   'Page views yesterday: '.$t['yesterday_views'].'; seven days: '.$t['seven_day_views'].'; search-referred page views: '.$t['seven_day_search_referrals'].'.',
   'Most opened public detail pages yesterday (up to 10 per section): events '.$pageSummary('events').'; news '.$pageSummary('news').'; places '.$pageSummary('places').'. These are page views, not visitors or proven acquisition. A range means the bounded counter evicted older low-traffic pages.',
   'Sessions opening each section today: '.implode('; ',array_map(fn($section,$count)=>$section.': '.$count,array_keys($t['today_section_visits']??[]),$t['today_section_visits']??[])).'. Sessions can open multiple sections; this is observed browsing, not confirmed intent. Tracking starts at deployment.',
   'Estimated first measured public-page sources today: '.implode('; ',array_map(fn($source,$count)=>$source.': '.$count,array_keys($t['today_visit_sources']??[]),$t['today_visit_sources']??[])).'. Internal means the browser came from another 9YT !TRYBE page before its first measured public page; it does not identify how the visitor originally arrived. Missing referrers are direct or unknown; campaign tags are unverified; search referrers are not verified organic clicks.',
   'Acquisition attribution quality: '.min((int)($t['today_visits']??0),max(0,(int)($t['today_visit_sources']['internal']??0))).' of '.($t['today_visits']??0).' estimated visits first appeared with an internal site referrer. First touches recovered from earlier unmeasured app pages: '.($t['today_first_touch_recovered']??0).'. The original channel remains unknown for internally attributed visits; do not count them as proven search, social, or new-customer acquisition.',
   'Social entry visits: '.implode('; ', array_map(
       fn ($platform) => ucfirst($platform).' '.($t['today_social_platform_visits'][$platform]??0).' today / '.($t['seven_day_social_platform_visits'][$platform]??0).' in seven days',
       ['instagram', 'tiktok', 'facebook', 'x']
   )).'. Count actual site entries; follower growth and post reach need connected social account analytics.',
   $this->socialOutcomeEvidence($t),
   'Navigation and booking actions today: '.implode('; ',array_map(fn($interest,$count)=>$interest.': '.$count,array_keys($t['today_interest_clicks']??[]),$t['today_interest_clicks']??[])).'. Navigation clicks require analytics consent; booking steps are counted when used. These are not stated visitor motives or completed purchases.',
   'Attendee registrations: '.($t['registrations_today']??0).' today; '.($t['registrations_yesterday']??0).' yesterday; '.($t['registrations_seven_days']??0).' in seven days. External booking guest starts: '.($t['today_interest_clicks']['external_booking_intent']??0).'; departures to official sellers: '.($t['today_interest_clicks']['external_booking_outbound']??0).'. Booking steps are aggregated by session, not matched to an account or confirmed ticket sales.',
   'Seven-day navigation interests: '.implode('; ',array_map(fn($interest,$count)=>$interest.': '.$count,array_keys($t['seven_day_interest_clicks']??[]),$t['seven_day_interest_clicks']??[])).'. Compare with section visits, search outcomes and entry channels before changing content priorities.',
   'Growth learning: most opened measured section in seven days is '.$topSection.'; largest first measured public-page source is '.$topChannel.'. Prioritize accurate listings and original content for the sections visitors use, link those sections to related events and places, then compare next week against this baseline. If the source is internal, direct or unknown, original acquisition remains unresolved; do not claim a campaign or SEO win.',
   'Aspirational target: at least 1,000 estimated visits per completed day. Yesterday: '.$t['yesterday_visits'].'; today so far: '.$t['today_visits'].'. Today is incomplete. Sessions are not unique people or confirmed organic traffic.',
   'Published content today: '.($m['content']['blog_today'] ?? 0).' blog articles and '.($m['content']['news_today'] ?? 0).' news articles; seven days: '.($m['content']['blog_seven_days'] ?? 0).' blog and '.($m['content']['news_seven_days'] ?? 0).' news articles.',
   'News search quality today: '.($m['content']['news_guides_today'] ?? 0).' original guides with a search quality gate; '.($m['content']['news_previews_today'] ?? 0).' event previews available in-app but excluded from search indexing.',
   $this->searchConsoleEvidence()['summary'],
   'Public SEO eligibility audit: '.(Cache::get('seo:indexability:last-audit')['status']??'not yet checked').'. This checks the site’s canonical, robots and sitemap signals; it does not measure Google indexing.',
   'Outreach accepted by transport today: '.$g['contacted_today'].'; ready prospects: '.$g['ready'].'; recorded replies: '.$g['replied'].'; recorded conversions: '.$g['converted'].'.',
   'Distribution reality: '.($socialConfigured ? 'Buffer has an enabled owned-channel configuration; '.$socialQueued.' post queue records completed today. Queue acceptance is not proof of publication, reach or site visits.' : 'AI social snippets are drafts stored inside the app; no enabled Buffer publishing channel is configured.').' Drafts and completed SEO jobs do not bring visitors by themselves. Prospect outreach can only use verified eligible contacts; its ready queue currently has '.$g['ready'].'.',
   ''];
  if(is_array($c['discovery_funnel_7d']??null)){
   $f=$c['discovery_funnel_7d'];
   $lines[]='Seven-day venue discovery conversion: '.($f['verified_candidates']??0).' verified candidates from '.($f['checked_hosts']??0).' checked hosts; '.($f['held_hosts']??0).' held, including '.($f['identity_holds']??0).' venue-identity holds and '.($f['no_current_event_holds']??0).' without a complete upcoming event. These are source leads, not additional active calendars.';
   if(is_array($f['priority_market_yield_7d']??null)){
    $markets=[];
    foreach($f['priority_market_yield_7d'] as $country=>$yield){
     if(!preg_match('/^[A-Z]{2}$/D',(string)$country)||!is_array($yield))continue;
     $markets[]=$country.' '.(int)($yield['verified_candidates']??0).'/'.(int)($yield['checked']??0)
      .((int)($yield['converted_later']??0)>0?' +'.(int)$yield['converted_later'].' reviewed conversions':'');
    }
    $lines[]='Priority-market verified candidate yield in seven days: '.($markets?implode('; ',$markets):'no priority markets configured').'. These are verification outcomes, not 24-hour healthy-source counts; low sample sizes need more observation.';
   }
   if(is_array($f['search_lane_yield_7d']??null) && $f['search_lane_yield_7d']!==[]){
    $lanes=[];
    foreach($f['search_lane_yield_7d'] as $lane=>$yield){
     if(!is_array($yield)||!($lane==='text'||$lane==='geoapify-venue-pilot'||preg_match('/^type:Q\d+$/D',(string)$lane)))continue;
     $lanes[]=$lane.' '.(int)($yield['verified_candidates']??0).'/'.(int)($yield['checked']??0)
      .' verified, '.(int)($yield['imported_events']??0).' events'
      .((int)($yield['converted_later']??0)>0?', +'.(int)$yield['converted_later'].' later':'');
    }
    if($lanes)$lines[]='Seven-day discovery search-lane outcomes: '.implode('; ',$lanes).'. Missing lane data predates tracking; candidates still require current official-source checks.';
   }
  }
  if(is_array($t['measurement_gap']??null))$lines[]='Measurement gap: temporary traffic counters reset at '.($t['measurement_gap']['at']??'unknown time').'. At least '.(int)($t['measurement_gap']['last_observed_today_visits']??0).' estimated visits were observed before the reset; current cache counts are partial.';
  $jobs=[
   'News feed'=>'news:refresh-cache',
   'Event preview articles'=>'news:publish-event-previews --limit=3 --max-seconds=20',
   'Event roundups'=>'ai:generate-blog-posts --count=1 --type=whats-on --auto-publish --only-if-new-events',
   'Daily guide'=>'ai:generate-blog-posts --count=1 --type=how-to --auto-publish',
   'Event SEO'=>'seo:maintain-calendar --limit=500',
   'Index submission'=>'seo:submit-indexnow',
  ];
  $lines[]='Publishing and SEO job checks:';
  if(Schema::hasTable('operations_runs'))foreach($jobs as $label=>$command){
   $run=DB::table('operations_runs')->where('job',$command)->orderByDesc('id')->first(['status','finished_at']);
   $lines[]=$label.': '.($run->status??'no recorded run').' / '.($run->finished_at??'unknown time').'. A completed run can produce zero new articles.';
  }
  $lines[]='';$lines[]='Change since yesterday';
  $current=$this->dailyResultSnapshot($m);
  if($previous===null)$lines[]='No comparable completed daily report is available yet.';
  else foreach(['upcoming'=>'Upcoming events','countries'=>'Countries with upcoming events','with_flyers'=>'Events with artwork',
   'searchable_city_guides'=>'Searchable city event guides',
   'repeatable_calendars'=>'Healthy verified repeatable calendars refreshed in 24 hours','source_failures'=>'Sources with errors',
   'search_referrals_7d'=>'Seven-day search-referred page views','completed_day_visits'=>'Estimated visits on the last completed day',
   'search_visits_7d'=>'Seven-day search-referred estimated visits','ready_prospects'=>'Ready prospects',
   'replies'=>'Recorded prospect replies','conversions'=>'Recorded prospect conversions'] as $key=>$label){
   if(!is_numeric($previous[$key]??null))continue;
   $delta=$current[$key]-(int)$previous[$key];
   $lines[]=$label.': '.($delta>0?'+':'').$delta.' ('.$current[$key].' now).';
  }
  $lines[]='';$lines[]='Next operational priority';
  $searchMeasurementPriority=$this->searchConsoleEvidence()['priority'];
  if($searchMeasurementPriority!==null)$lines[]=$searchMeasurementPriority;
  if(($g['ready']??0)===0)$lines[]='Acquisition blocker: the prospect queue is empty. Continue bounded, verified contact discovery; report eligible contacts, messages accepted and replies separately. Do not count scanned entities or mail acceptance as new visitors.';
  if(!$socialConfigured)$lines[]='Distribution blocker: generated social copy has no enabled publishing destination. Connect an owned channel before calling drafts promotions.';
  elseif($socialQueued===0)$lines[]='Distribution check: Buffer is configured, but no completed queue record exists today. Check the publishing job and channel status before claiming promotion.';
  else $lines[]='Distribution check: '.$socialQueued.' Buffer queue records completed today. Verify actual publication in the channels and compare tagged site entries; queue acceptance alone is not audience growth.';
  if(($t['seven_day_search_visits']??0)===0)$lines[]='Growth check: no search-referred sessions were recorded in seven days. Review Search Console organic clicks and indexing, check whether event/news pages answer search intent, and keep publishing verified original content. Do not infer ranking from page views.';
  if(($c['attempted_without_completed_cycle_24h']??0)>0)$lines[]='Refresh priority: '.($c['attempted_without_completed_cycle_24h']??0).' verified calendars were attempted without a clean full cycle in 24 hours. Review saved page cursors and source errors; let bounded retries finish before counting them as healthy.';
  if($c['verified_indexed_calendars_24h']<1000)$lines[]='Grow healthy repeatable official calendars toward 1,000: verify venue identity, upgrade eligible single-event sources, and monitor first and later refreshes. Current gap: '.max(0, 1000 - $c['verified_indexed_calendars_24h']).'.';
  elseif($c['missing_flyers']>0)$lines[]='Recover only verified event artwork from official source evidence.';
  elseif($g['ready']===0)$lines[]='Find eligible public business contacts before attempting more outreach.';
  else $lines[]='Review calendar gaps and refresh the weakest verified sources first.';
  $lines[]='';
  $lines[]='Limits: cookie-based daily sessions estimate visits, not unique people. Page views are separate; owner tests and disguised bots may affect traffic. Search referrers do not prove organic acquisition. Refresh counts do not make single-event pages repeatable sources. Mail acceptance does not prove delivery or a new client.';
  $lines[]='Dashboard: '.url('/admin/operations');
  return implode("\n",$lines);
 }
 public function sendDailyProgress(): string {
  if(!config('operations.enabled',true)||!Schema::hasTable('operations_runs')||!filter_var(config('operations.recommendation_email'),FILTER_VALIDATE_EMAIL))return 'unavailable';
  $localDay=now(config('operations.timezone'));$period=$localDay->toDateString();$key=['job'=>'daily-progress','period'=>$period];
  $lock=Cache::lock('operations:daily-progress',120);if(!$lock->get())return 'busy';
  try{
   if(!DB::table('operations_runs')->insertOrIgnore($key+['status'=>'sending','started_at'=>now(),'created_at'=>now(),'updated_at'=>now()]))return 'already-recorded';
   $metrics=app(CoverageMetrics::class)->collect();
   $prior=DB::table('operations_runs')->where('job','daily-progress')->where('period',$localDay->copy()->subDay()->toDateString())->where('status','completed')->value('result');
   $prior=is_string($prior)?json_decode($prior,true):null;
   $previous=is_array($prior)&&is_array($prior['metrics']??null)?$prior['metrics']:null;
   try{Mail::raw($this->dailyProgress($metrics,$previous),fn($mail)=>$mail->to(config('operations.recommendation_email'))->subject('9YT !TRYBE daily progress — '.$period));}
   catch(\Throwable $e){DB::table('operations_runs')->where($key)->update(['status'=>'review_required','finished_at'=>now(),'result'=>json_encode(['error_type'=>class_basename($e)]),'updated_at'=>now()]);return 'review-required';}
   DB::table('operations_runs')->where($key)->update(['status'=>'completed','finished_at'=>now(),'result'=>json_encode(['metrics'=>$this->dailyResultSnapshot($metrics)],JSON_THROW_ON_ERROR),'updated_at'=>now()]);return 'sent';
  }finally{$lock->release();}
 }
 public function scanOwnerDecisions(): void {
  if(Schema::hasTable('chat_messages'))foreach(DB::table('chat_messages')->where('status','pending')->orderByDesc('id')->limit(100)->get(['id','message']) as $row) {
   if($this->ownerDecisionText($row->message))$this->incident('owner-decision','A customer request needs owner review.',['job'=>'chat:'.$row->id,'path'=>'admin/chat']);
  }
  if(Schema::hasTable('support_inbox_messages'))foreach(DB::table('support_inbox_messages')->whereIn('status',['needs_review','reply_failed','reply_sending'])->orderByDesc('id')->limit(100)->get(['id','status','classification','subject','body']) as $row) {
   if(in_array($row->status,['reply_failed','reply_sending'],true)||$row->classification==='technical')$this->incident('support-mail-review','Support email #'.$row->id.' needs technical review.',['job'=>'support-email:'.$row->id,'path'=>'/admin/operations']);
   if($this->emailNeedsOwnerDecision($row))$this->incident('owner-decision','An email request needs an owner decision.',['job'=>'email:'.$row->id]);
  }
 }
 private function ownerDecisionText(?string $text): bool {
  return (bool)preg_match('/\b(?:partners?(?:hip)?|sponsors?(?:hip)?|invest(?:ment|ments|or|ors|ing)?|financ(?:e|es|ial|ing)|refund|payout|contract|agreement|fraud|chargeback|charged)\b|\bpayment\b.*(?:fail|missing|pending|dispute)/i',$text??'');
 }
 private function emailNeedsOwnerDecision(object $email): bool {
  return in_array($email->classification??'',['financial','finance','partnership'],true)||$this->ownerDecisionText(($email->subject??'')."\n".($email->body??''));
 }
 private function shouldNotifyOwner(object $incident): bool {
  if($incident->category!=='owner-decision')return false;
  $context=json_decode($incident->context??'{}',true);$job=is_array($context)?($context['job']??null):null;
  if(!is_string($job)||!preg_match('/^email:([1-9][0-9]{0,17})$/D',$job,$match)||!Schema::hasTable('support_inbox_messages'))return true;
  $email=DB::table('support_inbox_messages')->where('id',$match[1])->first(['classification','subject','body']);
  // Keep legacy rows open for review; suppress generic owner mail only when
  // current case evidence safely shows no financial or partnership decision.
  return !$email||$this->emailNeedsOwnerDecision($email);
 }
 public function dispatchIncidents(): int {
  $url=config('operations.incident_webhook');$secret=config('operations.incident_webhook_secret');
  if(!$url||!$secret||!str_starts_with($url,'https://')) {
   $items=DB::table('operations_incidents')->where('status','open')->where('category','owner-decision')->whereNull('last_notified_at')->limit(100)->get()->filter(fn($incident)=>$this->shouldNotifyOwner($incident))->take(20);if($items->isEmpty())return 0;
   $key=['job'=>'incident-alert','period'=>gmdate('Y-m-d-H')];if(!DB::table('operations_runs')->insertOrIgnore($key+['status'=>'sending','started_at'=>now(),'created_at'=>now(),'updated_at'=>now()]))return 0;
   try{$body="9YT !TRYBE needs a financial or partnership decision. No such commitment has been made automatically.\n\n";foreach($items as $i)$body.='#'.$i->id.' '.$i->category.': An owner review is required.'."\n";$body.="\nReview: ".url('/admin/operations');Mail::raw($body,fn($m)=>$m->to(config('operations.escalation_email'))->subject('9YT !TRYBE — financial or partnership decision'));DB::table('operations_incidents')->whereIn('id',$items->pluck('id'))->update(['last_notified_at'=>now()]);DB::table('operations_runs')->where($key)->update(['status'=>'completed','finished_at'=>now(),'updated_at'=>now()]);return $items->count();}
   catch(\Throwable $e){DB::table('operations_runs')->where($key)->update(['status'=>'review_required','finished_at'=>now(),'updated_at'=>now()]);return 0;}
  }
  // The legacy push destination receives the exact same safe projection as
  // the authenticated pull feed. Stored summaries and free-form context never leave.
  $safe=collect(app(TechnicalIncidentFeed::class)->payload()['incidents'])->where('status','open')->keyBy('id');
  $sent=0;foreach(DB::table('operations_incidents')->whereIn('id',$safe->keys())->whereNull('last_notified_at')->limit(10)->get(['id'])as $i){$body=json_encode($safe[$i->id]);try{$r=Http::connectTimeout(3)->timeout(8)->withOptions(['allow_redirects'=>false])->withHeaders(['X-Trybe-Signature'=>hash_hmac('sha256',$body,$secret)])->withBody($body,'application/json')->post($url);if($r->successful()){DB::table('operations_incidents')->where('id',$i->id)->update(['last_notified_at'=>now()]);$sent++;}}catch(\Throwable $e){}}
  return $sent;
 }
}
