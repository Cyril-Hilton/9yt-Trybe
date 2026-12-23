<?php

namespace App\Console\Commands;

use App\Services\Operations\ImprovementDigest;
use Illuminate\Console\Command;

class SendImprovementRecommendations extends Command
{
    protected $signature = 'operations:recommendations {--preview : Show the proposed digest without sending email}';

    protected $description = 'Send one weekly feature and innovation digest using aggregate app evidence and official public sources.';

    public function handle(ImprovementDigest $digest): int
    {
        if ($this->option('preview')) {
            $this->line($digest->build()['body']);

            return self::SUCCESS;
        }

        $status = $digest->weekly()['status'];
        $this->info('Recommendations digest: '.$status.'.');

        return in_array($status, ['unavailable', 'review-required'], true) ? self::FAILURE : self::SUCCESS;
    }
}
