<?php

namespace App\Console\Commands;

use App\Services\EventSources\VenueCalendarDiscovery;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class DiscoverVenueCalendars extends Command
{
    protected $signature = 'events:discover-calendars {--max-candidates=2 : Maximum new official hosts to probe (1-10)} {--max-seconds=30 : Total run budget, 1-45 seconds} {--retry-host= : Recheck one previously held official host after a verifier upgrade}';

    protected $description = 'Discover and verify official venue calendars, automatically importing proven announcements while holding uncertainty for review.';

    public function handle(VenueCalendarDiscovery $discovery): int
    {
        foreach (['max-candidates' => 10, 'max-seconds' => 45] as $option => $maximum) {
            if (! ctype_digit((string) $this->option($option)) || (int) $this->option($option) < 1 || (int) $this->option($option) > $maximum) {
                $this->error("{$option} must be between 1 and {$maximum}.");

                return self::FAILURE;
            }
        }
        $retryHost = strtolower(trim((string) $this->option('retry-host')));
        if ($retryHost !== '' && (! preg_match('/^[a-z0-9](?:[a-z0-9.-]{0,251}[a-z0-9])?$/D', $retryHost)
            || ! str_contains($retryHost, '.') || str_contains($retryHost, '..'))) {
            $this->error('The retry host must be an existing public domain.');

            return self::FAILURE;
        }
        $lock = Cache::lock('events:discover-calendars', 90);
        if (! $lock->get()) {
            $this->info('Venue discovery is already running.');

            return self::SUCCESS;
        }
        try {
            $report = $discovery->run((int) $this->option('max-candidates'), (int) $this->option('max-seconds'), $retryHost ?: null);
            $this->line(json_encode($report, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));

            return $report['errors'] === [] ? self::SUCCESS : self::FAILURE;
        } finally {
            $lock->release();
        }
    }
}
