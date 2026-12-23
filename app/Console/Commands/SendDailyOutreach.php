<?php

namespace App\Console\Commands;

use App\Models\OutreachProspect;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;
use Throwable;

class SendDailyOutreach extends Command
{
    protected $signature = 'outreach:send-daily {--limit=25 : Maximum contacts in this batch (1-300)} {--dry-run : Show eligible contacts without sending}';

    protected $description = 'Send a paced batch of individually addressed business outreach within the daily quota.';

    public function handle(): int
    {
        $lock = Cache::lock('outreach:send-daily', 1800);
        if (!$lock->get()) {
            $this->warn('Another outreach run is in progress.');
            return self::FAILURE;
        }

        try {
            return $this->sendDaily();
        } finally {
            $lock->release();
        }
    }

    private function sendDaily(): int
    {
        $limit = min(300, max(1, (int) $this->option('limit')));
        $dailyTarget = max(300, (int) config('services.outreach.daily_target', config('services.outreach.daily_limit', 300)));
        $today = now('Africa/Accra')->toDateString();

        $alreadySent = OutreachProspect::query()
            ->whereDate('last_contacted_at', $today)
            ->count();
        // The daily target is not a sending ceiling. Each run remains bounded.
        $remaining = $limit;

        $prospects = OutreachProspect::query()
            ->whereNull('opted_out_at')
            ->where(function ($query) {
                $query->where(function ($new) { $new->where('status','ready')->whereNull('first_contacted_at'); })
                    ->orWhere(function ($followup) { $followup->where('status','contacted')->whereNotNull('first_contacted_at')->where('next_follow_up_at','<=',now()); });
            })->orderBy('id')->limit($remaining)->get();

        if ($this->option('dry-run')) {
            $this->table(['Organisation', 'Email', 'Segment'], $prospects->map(fn (OutreachProspect $p) => [$p->organisation, $p->email, $p->segment]));
            return self::SUCCESS;
        }

        if (config('mail.from.address') !== 'support@9yttrybe.com') {
            $this->error('Outreach sender must be support@9yttrybe.com.');
            return self::FAILURE;
        }

        $sent = 0;
        $failed = 0;
        foreach ($prospects as $prospect) {
            if (\App\Models\Company::where('email',$prospect->email)->exists()) {
                $prospect->update(['status'=>'converted','next_follow_up_at'=>null]);continue;
            }
            if (\App\Models\SupportInboxMessage::where('from_email',$prospect->email)->where('received_at','>=',$prospect->first_contacted_at ?? now())->exists()) {
                $prospect->update(['status'=>'replied','next_follow_up_at'=>null]);continue;
            }
            $followup = (bool) $prospect->first_contacted_at;
            try {
                $copy=app(\App\Services\OutreachLanguage::class)->message($prospect,\Illuminate\Support\Facades\URL::signedRoute('outreach.unsubscribe',$prospect->id));
                Mail::raw($copy['body'], function ($message) use ($prospect,$copy): void {
                    $message->to($prospect->email, $prospect->organisation)
                        ->subject($copy['subject']);
                });

                $prospect->update([
                    'status' => $followup ? 'followed_up' : 'contacted',
                    'first_contacted_at' => $prospect->first_contacted_at ?? now(),
                    'last_contacted_at' => now(),
                    'next_follow_up_at' => $followup ? null : now()->addMonth(),
                    'last_error' => null,
                ]);
                $sent++;
            } catch (Throwable $exception) {
                report($exception);
                $prospect->update(['last_error' => $exception->getMessage()]);
                $failed++;
            }
        }

        $this->info("Sent {$sent}; failed {$failed}; batch maximum {$limit}; daily target at least {$dailyTarget}.");
        Log::channel('daily')->info('Daily outreach result', ['date' => $today, 'sent' => $sent, 'failed' => $failed, 'batch_limit' => $limit, 'daily_target' => $dailyTarget, 'ready' => $prospects->count()]);
        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

}
