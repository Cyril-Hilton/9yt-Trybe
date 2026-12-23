<?php

namespace App\Console\Commands;

use App\Services\Operations\ComplianceMonitor;
use Illuminate\Console\Command;

class MonitorCompliance extends Command
{
    protected $signature = 'operations:compliance {--preview : Show review gaps without sending email}';

    protected $description = 'Monitor limited compliance review gaps and official references; never certifies legal compliance.';

    public function handle(ComplianceMonitor $monitor): int
    {
        if ($this->option('preview')) {
            $this->line($monitor->build()['body']);

            return self::SUCCESS;
        }
        $status = $monitor->weekly()['status'];
        $this->info('Compliance review monitor: '.$status.'.');

        return in_array($status, ['unavailable', 'review-required'], true) ? self::FAILURE : self::SUCCESS;
    }
}
