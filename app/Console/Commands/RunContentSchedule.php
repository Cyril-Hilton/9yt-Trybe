<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class RunContentSchedule extends Command
{
    protected $signature = 'content:run-scheduled {--dry-run : Show due jobs without executing or changing state}';
    protected $description = 'Run only entertainment-feed and editorial publishing jobs, with durable run history.';

    public function handle(): int
    {
        $now = now('Africa/Accra');
        $jobs = [
            'news-feed' => ['period'=>$now->format('Y-m-d-H'),'command'=>'news:refresh-landing','arguments'=>[]],
            'event-roundup' => ['period'=>$now->format('Y-m-d-H'),'command'=>'ai:generate-blog-posts','arguments'=>['--count'=>1,'--type'=>'whats-on','--auto-publish'=>true,'--only-if-new-events'=>true]],
        ];
        if ($now->format('H:i') >= '03:10') {
            $jobs['daily-guide'] = ['period'=>$now->format('Y-m-d'),'command'=>'ai:generate-blog-posts','arguments'=>['--count'=>1,'--type'=>'how-to','--auto-publish'=>true]];
        }
        if ($this->option('dry-run')) {
            foreach ($jobs as $name => $job) {
                $this->line($name . ': ' . (Cache::get('content:period:'.$name) === $job['period'] ? 'already completed' : 'due'));
            }
            return self::SUCCESS;
        }
        $lock = Cache::lock('content:schedule:lock', 600);
        if (!$lock->get()) {
            $this->info('Content publishing is already running.');
            return self::SUCCESS;
        }
        $failed = false;
        try {
            foreach ($jobs as $name => $job) {
                if (Cache::get('content:period:'.$name) === $job['period']) continue;
                $record = ['job'=>$name,'started_at'=>now()->toIso8601String(),'status'=>'running'];
                Cache::forever('content:status:'.$name, $record);
                try {
                    $code = Artisan::call($job['command'], $job['arguments']);
                    $record['finished_at'] = now()->toIso8601String();
                    $record['status'] = $code === 0 ? 'completed' : 'failed';
                    $record['exit_code'] = $code;
                    $record['result'] = mb_substr(trim(Artisan::output()), 0, 1500);
                    if ($code === 0) Cache::forever('content:period:'.$name, $job['period']);
                    else $failed = true;
                } catch (\Throwable $exception) {
                    $failed = true;
                    $record['finished_at'] = now()->toIso8601String();
                    $record['status'] = 'failed';
                    $record['result'] = 'The content job failed. Check the server logs before retrying.';
                    Log::error('Scheduled content job failed.', ['job'=>$name,'error_type'=>class_basename($exception)]);
                }
                Cache::forever('content:status:'.$name, $record);
                $this->line($name . ': ' . $record['status']);
            }
        } finally {
            $lock->release();
        }
        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
