<?php

namespace App\Console\Commands;

use App\Services\EventSources\SocialFlyerIntake;
use Illuminate\Console\Command;

class ProcessSocialFlyers extends Command
{
    protected $signature = 'events:process-social-flyers {--limit=2} {--max-seconds=35} {--dry-run}';

    protected $description = 'Queue reviewed official public posts and cautiously extract their event flyers.';

    public function handle(SocialFlyerIntake $intake): int
    {
        $report = $intake->run((int) $this->option('limit'), (int) $this->option('max-seconds'), (bool) $this->option('dry-run'));
        $this->line(json_encode($report, JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
