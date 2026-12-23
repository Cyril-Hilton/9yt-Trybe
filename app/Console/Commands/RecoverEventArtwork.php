<?php

namespace App\Console\Commands;

use App\Services\EventSources\EventArtworkRecovery;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class RecoverEventArtwork extends Command
{
    protected $signature = 'events:recover-artwork {--limit=3 : Maximum official pages to retry} {--max-seconds=25 : Maximum batch duration} {--source= : Restrict a follow-up batch to one verified source}';

    protected $description = 'Audit missing imported flyers and recover only matching official event artwork.';

    public function handle(EventArtworkRecovery $recovery): int
    {
        $seconds = min(45, max(1, (int) $this->option('max-seconds')));
        $lock = Cache::lock('events:recover-artwork', $seconds + 30);
        if (! $lock->get()) {
            $this->info('An artwork follow-up batch is already running.');

            return self::SUCCESS;
        }
        try {
            $source = trim((string) $this->option('source'));
            if ($source !== '' && ! preg_match('/^[a-z0-9-]{3,100}$/D', $source)) {
                $this->error('The source key is invalid.');

                return self::FAILURE;
            }
            $report = $recovery->run(min(8, max(1, (int) $this->option('limit'))), $seconds, $source ?: null);
            $this->line(json_encode($report, JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        } finally {
            $lock->release();
        }
    }
}
