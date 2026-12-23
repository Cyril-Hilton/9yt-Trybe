<?php

namespace App\Console\Commands;

use App\Services\SEO\CalendarSeoMaintenance;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class MaintainCalendarSeo extends Command
{
    protected $signature = 'seo:maintain-calendar {--limit=500 : Maximum events with metadata gaps to repair} {--dry-run : Inspect gaps without writing metadata or health state}';

    protected $description = 'Maintain factual event SEO and indexing health without paid AI requests or republishing events.';

    public function handle(CalendarSeoMaintenance $maintenance): int
    {
        $limit = (string) $this->option('limit');
        if (! ctype_digit($limit) || (int) $limit < 1 || (int) $limit > 5000) {
            $this->error('The event limit must be between 1 and 5000.');

            return self::FAILURE;
        }
        $lock = Cache::lock('seo:maintain-calendar', 600);
        if (! $lock->get()) {
            $this->info('Calendar SEO maintenance is already running.');

            return self::SUCCESS;
        }
        try {
            $report = $maintenance->run((int) $limit, (bool) $this->option('dry-run'));
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return $report['errors'] === [] ? self::SUCCESS : self::FAILURE;
        } finally {
            $lock->release();
        }
    }
}
