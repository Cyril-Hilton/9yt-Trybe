<?php
namespace App\Console\Commands;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use App\Models\Article;
class GrowthAutomationStatus extends Command
{
    protected $signature = 'growth:status';
    protected $description = 'Show SEO, publishing and prospect outreach health without private contact data.';
    public function handle(): int
    {
        $this->info('9YT !TRYBE — growth automation');
        $this->table(['Channel','Current evidence'],[
            ['SEO','Metadata/indexing jobs scheduled; ranking and traffic require analytics'],
            ['Auto blogging',Article::where('type','blog')->where('is_published',true)->count().' published original articles'],
            ['Latest publication',(string)(Article::where('type','blog')->where('is_published',true)->max('published_at') ?: 'None')],
        ]);
        if (!Schema::hasTable('outreach_prospects')) { $this->warn('Outreach prospect table missing.'); return self::FAILURE; }
        $q=DB::table('outreach_prospects');
        $this->table(['Outreach stage','Count'],[
            ['Ready, never contacted',(clone $q)->where('status','ready')->whereNull('first_contacted_at')->whereNull('opted_out_at')->count()],
            ['Contacted today',(clone $q)->whereDate('first_contacted_at',now('Africa/Accra')->toDateString())->count()],
            ['Due follow-ups',(clone $q)->where('status','contacted')->whereNull('opted_out_at')->where('next_follow_up_at','<=',now())->count()],
            ['Opted out',(clone $q)->whereNotNull('opted_out_at')->count()],
            ['Delivery issues',(clone $q)->whereNotNull('last_error')->count()],
        ]);
        $discovery=\Illuminate\Support\Facades\Cache::get('growth:discovery-status',[]);
        $this->line('Last discovery: '.json_encode($discovery));
        $metrics=Schema::hasTable('growth_daily_metrics')
            ? (app(\App\Services\Operations\GrowthMetricStore::class)->forDay(gmdate('Y-m-d')) ?? [])
            : \Illuminate\Support\Facades\Cache::get('growth:metrics:'.gmdate('Y-m-d'),[]);
        $this->line('Today aggregate public traffic: '.json_encode($metrics));
        $this->line('Views count public page loads. Visits estimate one cookie-based browser session per UTC day and began later than views; neither counts unique people or verified client conversions. No IP, user ID, raw session ID or raw referrer is stored.');
        $this->line('Daily outreach uses its existing hosting cron. Do not add a duplicate scheduler job.');
        $this->line('Worldwide business-contact discovery is scheduled daily. Outreach target: at least '.max(300,(int)config('services.outreach.daily_target',config('services.outreach.daily_limit',300))).' per day; this is a target, not a hard cap. Actual volume depends on eligible prospects and provider acceptance.');
        $this->line('One follow-up is scheduled after a month; replies, opt-outs and registered businesses are suppressed.');
        return self::SUCCESS;
    }
}
