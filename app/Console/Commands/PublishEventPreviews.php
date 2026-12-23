<?php

namespace App\Console\Commands;

use App\Services\News\EventPreviewPublisher;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class PublishEventPreviews extends Command
{
    protected $signature = 'news:publish-event-previews {--limit=3 : Maximum new original previews} {--max-seconds=20 : Maximum batch duration} {--dry-run : Review candidates without writes}';

    protected $description = 'Publish short factual entertainment previews from verified official event announcements.';

    public function handle(EventPreviewPublisher $publisher): int
    {
        $seconds = min(45, max(1, (int) $this->option('max-seconds')));
        $lock = Cache::lock('news:publish-event-previews', $seconds + 30);
        if (! $lock->get()) {
            $this->info('An event preview batch is already running.');

            return self::SUCCESS;
        }
        try {
            $this->line(json_encode($publisher->run(min(10, max(1, (int) $this->option('limit'))), $seconds, (bool) $this->option('dry-run')), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } finally {
            $lock->release();
        }
    }
}
