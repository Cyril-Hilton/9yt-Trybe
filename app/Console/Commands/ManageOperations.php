<?php

namespace App\Console\Commands;

use App\Services\Operations\ProactiveOperationsManager;
use Illuminate\Console\Command;
use Throwable;

class ManageOperations extends Command
{
    protected $signature = 'operations:manage {--max-seconds=30 : Bounded pass, 1-30 seconds}';

    protected $description = 'Turn measured event-coverage gaps into bounded existing-worker actions and verify actual outcomes.';

    public function handle(ProactiveOperationsManager $manager): int
    {
        $seconds = (string) $this->option('max-seconds');
        if (! ctype_digit($seconds) || (int) $seconds < 1 || (int) $seconds > 30) {
            $this->error('max-seconds must be between 1 and 30.');

            return self::FAILURE;
        }
        try {
            $report = $manager->run((int) $seconds);
            $this->line(json_encode($report, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            return in_array($report['status'], ['setup_required', 'storage_retry'], true) ? self::FAILURE : self::SUCCESS;
        } catch (Throwable) {
            $this->error('This operations pass could not finish. Existing queued work remains available for a later attempt.');

            return self::FAILURE;
        }
    }
}
