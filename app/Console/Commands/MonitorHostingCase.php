<?php

namespace App\Console\Commands;

use App\Services\Operations\HostingCase;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class MonitorHostingCase extends Command
{
    protected $signature='operations:hosting-case {--status} {--carrier= : Result of a native hotspot/TLS check: live, parked or unavailable} {--observed-at= : UTC time of the hotspot check} {--reply= : Trusted official thread classification} {--message-id= : Provider Message-ID for a verified thread reply} {--registered-sent : Record a previously sent reply independently verified in the registered inbox} {--claim : Claim the fixed outgoing reply for the registered mailbox} {--accepted= : Record a claimed reply after mailbox acceptance}';
    protected $description='Monitor the existing Aveshost DNS support case with separate public and affected-network observations.';

    public function handle(HostingCase $case): int
    {
        if (! $case->enabled()) { $this->info('Hosting case monitor is disabled.'); return self::SUCCESS; }
        try {
            $output=Cache::lock('operations:hosting-case-885566',60)->get(function() use($case){
                if ($this->option('status')) return $case->summary();
                if ($this->option('claim')) return $case->claim();
                if ($this->option('accepted')) { $case->accepted($this->option('accepted')); return $case->summary(); }
                if ($this->option('registered-sent')) {
                    if (! $this->option('observed-at')) throw new \InvalidArgumentException('Missing sent message time.');
                    $case->noteSent($this->option('observed-at'));
                } elseif ($this->option('reply')) {
                    if (! $this->option('message-id') || ! $this->option('observed-at')) throw new \InvalidArgumentException('Missing independent support-thread metadata.');
                    $case->noteThread($this->option('reply'),$this->option('message-id'),$this->option('observed-at'));
                } elseif ($this->option('carrier')) {
                    if (! $this->option('observed-at')) throw new \InvalidArgumentException('Missing independent observation time.');
                    $case->observe($this->option('carrier'),$this->option('observed-at'));
                } else $case->check();
                return $case->summary();
            });
            $this->line(json_encode($output ?: ['status'=>'busy or no pending follow-up'],JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
            return self::SUCCESS;
        } catch (\InvalidArgumentException $e) { $this->error($e->getMessage()); return self::FAILURE; }
    }
}
