<?php

namespace App\Console\Commands;

use App\Services\EventSources\OsmVenueLeadIntake;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Throwable;

class ImportOsmVenueLeads extends Command
{
    protected $signature = 'events:import-osm-leads {--probe : Probe at most two held venue leads instead of importing an extract}';

    protected $description = 'Import bounded OpenStreetMap venue leads, or check their official calendars without publishing.';

    public function handle(OsmVenueLeadIntake $intake): int
    {
        $lock = Cache::lock('events:import-osm-leads', 180);
        if (! $lock->get()) {
            $this->info('OSM venue lead intake is already running.');
            return self::SUCCESS;
        }
        try {
            $report = $this->option('probe') ? $intake->probe() : $intake->import();
            $this->line(json_encode($report, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
            return self::SUCCESS;
        } catch (Throwable $exception) {
            $this->error('OSM lead intake failed: '.class_basename($exception));
            return self::FAILURE;
        } finally {
            $lock->release();
        }
    }
}
