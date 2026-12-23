<?php

namespace App\Console\Commands;

use App\Services\EventSources\CalendarSourceUpgrade;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

final class UpgradeCalendarSources extends Command
{
    protected $signature = 'events:upgrade-calendars {--max-seconds=35 : Bounded official-site verification time, 1-45 seconds} {--source= : Existing verified source key to check}';

    protected $description = 'Upgrade one verified single-event source only when its official site proves a repeatable calendar.';

    public function handle(CalendarSourceUpgrade $upgrade): int
    {
        $seconds = (string) $this->option('max-seconds');
        $key = trim((string) $this->option('source'));
        if (! ctype_digit($seconds) || (int) $seconds < 1 || (int) $seconds > 45
            || ($key !== '' && ! preg_match('/^[a-z0-9][a-z0-9_-]{0,99}$/D', $key))) {
            $this->error('Use a 1-45 second budget and an existing source key.');

            return self::FAILURE;
        }
        $lock = Cache::lock('events:upgrade-calendars', 90);
        if (! $lock->get()) {
            $this->info('A calendar upgrade check is already running.');

            return self::SUCCESS;
        }
        try {
            $this->line(json_encode($upgrade->run((int) $seconds, $key ?: null), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } finally {
            $lock->release();
        }
    }
}
