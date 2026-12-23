<?php
namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class ContentAutomationStatus extends Command
{
    protected $signature = 'content:automation-status';
    protected $description = 'Show the latest feed and automatic publishing runs without exposing credentials.';
    public function handle(): int
    {
        foreach (['news-feed','event-roundup','daily-guide'] as $job) {
            $record = Cache::get('content:status:'.$job);
            if (!$record) { $this->line($job . ': no recorded run'); continue; }
            $this->line($job . ': ' . $record['status']);
            $this->line('Last start: ' . ($record['started_at'] ?? 'unknown'));
            $this->line('Last finish: ' . ($record['finished_at'] ?? 'not yet completed'));
            if (!empty($record['result'])) $this->line($record['result']);
        }
        return self::SUCCESS;
    }
}
