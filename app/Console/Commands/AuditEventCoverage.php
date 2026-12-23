<?php

namespace App\Console\Commands;

use App\Services\Operations\CalendarCoverageAudit;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class AuditEventCoverage extends Command
{
    protected $signature = 'events:audit-coverage';

    protected $description = 'Check factual priority-city event coverage and maintain one quiet technical follow-up.';

    public function handle(CalendarCoverageAudit $audit): int
    {
        $lock = Cache::lock('events:audit-coverage', 120);
        if (! $lock->get()) {
            $this->info('A coverage audit is already running.');

            return self::SUCCESS;
        }
        try {
            $this->line(json_encode($audit->run(), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } finally {
            $lock->release();
        }
    }
}
