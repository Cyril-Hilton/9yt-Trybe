<?php
namespace App\Support;
use App\Console\Commands\RefreshEventSources;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
final class InProcessSchedule
{
    public static function command(string $command): CallbackEvent
    {
        return Schedule::call(static function () use ($command): void {
            $started = microtime(true);
            $exit = 1;
            try {
                $exit = Artisan::call($command);
                if ($exit !== 0) {
                    throw new \RuntimeException('Scheduled command failed: '.$command.' (exit '.$exit.').');
                }
            } finally {
                $record = ['command'=>$command, 'finished_at_utc'=>gmdate('c'),
                    'duration_ms'=>round((microtime(true)-$started)*1000), 'exit_code'=>$exit];
                // The refresh worker clears its aggregate alert under the
                // command name, while operations_runs keeps the full schedule.
                $incidentJob = $command === RefreshEventSources::JOB
                    || str_starts_with($command, RefreshEventSources::JOB.' ')
                    ? RefreshEventSources::JOB : $command;
                if ($exit !== 0) { try { app(\App\Services\Operations\OperationsAgent::class)->incident('scheduled-job', 'A scheduled job failed.', ['job'=>$incidentJob,'exit_code'=>$exit]); } catch (\Throwable $ignored) {} }
                try {
                    if (\Illuminate\Support\Facades\Schema::hasTable('operations_runs')) {
                        \Illuminate\Support\Facades\DB::table('operations_runs')->updateOrInsert(
                            ['job'=>mb_substr($command,0,100),'period'=>gmdate('Y-m-d-H-i')],
                            ['status'=>$exit===0?'completed':'failed','started_at'=>date('Y-m-d H:i:s',(int)$started),'finished_at'=>now(),'result'=>json_encode(['exit_code'=>$exit,'duration_ms'=>$record['duration_ms']]),'created_at'=>now(),'updated_at'=>now()]);
                        if ($exit===0 && $command !== RefreshEventSources::JOB
                            && ! str_starts_with($command, RefreshEventSources::JOB.' ')) {
                            app(\App\Services\Operations\OperationsAgent::class)->resolve('scheduled-job', null, $command);
                        }
                    }
                } catch (\Throwable $ignored) {}
                file_put_contents(storage_path('logs/scheduled-commands.log'),
                    json_encode($record, JSON_UNESCAPED_SLASHES).PHP_EOL, FILE_APPEND|LOCK_EX);
            }
        })->name('artisan-in-process:'.$command);
    }
}
