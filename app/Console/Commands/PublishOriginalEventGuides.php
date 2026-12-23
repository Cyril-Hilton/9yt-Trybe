<?php

namespace App\Console\Commands;

use App\Services\News\OriginalEventGuidePublisher;
use Illuminate\Console\Command;

final class PublishOriginalEventGuides extends Command
{
    protected $signature = 'news:publish-original-event-guides';
    protected $description = 'Publish bounded, original guides from newly verified event announcements.';

    public function handle(OriginalEventGuidePublisher $publisher): int
    {
        $result = $publisher->run();
        $this->line(json_encode($result, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
