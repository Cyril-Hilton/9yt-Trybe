<?php

namespace App\Console\Commands;

use App\Services\Growth\BufferSocialPublisher;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class PublishBufferSocial extends Command
{
    protected $signature = 'growth:publish-social {--dry-run : Inspect the chosen event and channels without sending anything}';

    protected $description = 'Queue one verified event artwork post per connected social channel each day.';

    public function handle(BufferSocialPublisher $publisher): int
    {
        $lock = Cache::lock('growth:publish-social', 120);
        if (! $lock->get()) {
            $this->info('Social publishing is already running.');
            return self::SUCCESS;
        }

        try {
            $result = $publisher->run((bool) $this->option('dry-run'));
            $this->line(json_encode($result, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            return ($result['status'] ?? '') === 'error' ? self::FAILURE : self::SUCCESS;
        } finally {
            $lock->release();
        }
    }
}
