<?php

namespace App\Console\Commands;

use App\Services\EventSources\OfficialOrganizerIcsDiscovery;
use Illuminate\Console\Command;

class DiscoverOfficialOrganizerIcs extends Command
{
    protected $signature = 'events:discover-organizer-ics {--max-candidates=2 : Maximum held official sites to inspect} {--max-seconds=35 : Bounded pass duration}';

    protected $description = 'Verify linked same-host organizer iCalendar feeds from held official website candidates.';

    public function handle(OfficialOrganizerIcsDiscovery $discovery): int
    {
        $count = filter_var($this->option('max-candidates'), FILTER_VALIDATE_INT);
        $seconds = filter_var($this->option('max-seconds'), FILTER_VALIDATE_INT);
        if ($count === false || $count < 1 || $count > 4 || $seconds === false || $seconds < 5 || $seconds > 60) {
            $this->error('Organizer discovery must stay within four sites and sixty seconds per run.');

            return self::FAILURE;
        }
        $this->line(json_encode($discovery->run($count, $seconds), JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
