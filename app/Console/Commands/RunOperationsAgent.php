<?php
namespace App\Console\Commands;
use App\Services\Operations\OperationsAgent;
use App\Services\Operations\SourceRefreshScheduleWatchdog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\{Cache,Schema};
class RunOperationsAgent extends Command {
 protected $signature='operations:run {--report : Send this week’s report if not already sent} {--status : Show aggregate operational status only}';
 protected $description='Run always-on operational supervision and weekly reporting; never executes customer-supplied commands.';
 public function handle(OperationsAgent $agent):int{
  if(!Schema::hasTable('operations_runs')){$this->error('Operations migration must be applied first.');return self::FAILURE;}
  if($this->option('status')){$this->line(json_encode($agent->snapshot(),JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES));return self::SUCCESS;}
  if(!config('operations.enabled')){$this->info('Operations agent is paused.');return self::SUCCESS;}
  $lock=Cache::lock('operations:supervisor',55);if(!$lock->get())return self::SUCCESS;
  try{Cache::put('operations:last-heartbeat',gmdate('c'),now()->addDays(2));$stamp=Cache::get('scheduler:last-heartbeat');if(!$stamp||strtotime($stamp)<now()->timestamp-900)$agent->incident('scheduler','General scheduler heartbeat is stale.');else {$agent->resolve('scheduler');app(SourceRefreshScheduleWatchdog::class)->inspect($agent);}
   $n=now(config('operations.timezone'));if($this->option('report')||($n->dayOfWeek==config('operations.report_day')&&$n->hour>=config('operations.report_hour')))$agent->weeklyReport();
   if($n->hour>=8)$agent->sendDailyProgress();
   \Illuminate\Support\Facades\DB::table('operations_runs')->where('created_at','<',now()->subDays(35))->where('job','!=',\App\Services\Operations\HostingCase::JOB)->delete();
   $agent->scanOwnerDecisions();
   $agent->dispatchIncidents();$this->info('Operations supervisor completed.');return self::SUCCESS;
  }finally{$lock->release();}
 }
}
