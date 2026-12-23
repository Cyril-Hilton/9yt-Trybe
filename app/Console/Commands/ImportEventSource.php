<?php

namespace App\Console\Commands;

use App\Services\EventSources\AnnouncedEventImporter;
use App\Services\EventSources\ConfiguredEventSources;
use App\Services\EventSources\EventFeedParser;
use App\Services\EventSources\EventSourceFetcher;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Throwable;

class ImportEventSource extends Command
{
    protected $signature = 'events:import-source {source : Configured source key} {file : Local JSON or JSON-LD file} {--dry-run : Validate without writing records}';
    protected $description = 'Import explicit, source-backed event announcements; unverified sources create drafts.';

    public function handle(ConfiguredEventSources $sources, EventFeedParser $parser, AnnouncedEventImporter $importer): int
    {
        $lock = Cache::lock('events:refresh-sources', 600);
        if (!$lock->get()) {
            $this->info('An event source refresh is already running.');

            return self::SUCCESS;
        }
        try {
            $definition = $sources->definition($key = $this->argument('source'));
            $file = $this->argument('file');
            if (!is_string($file) || str_contains($file, '://') || !is_file($file) || !is_readable($file)
                || filesize($file) > EventSourceFetcher::MAX_BYTES) {
                throw new \RuntimeException('Provide a readable local import file under 2 MB.');
            }
            $body = file_get_contents($file);
            $decoded = json_decode($body, true);
            $format = is_array($decoded) && isset($decoded['events']) && is_array($decoded['events']) ? 'json' : ($definition['format'] ?? 'json');
            $rows = $parser->parse($body, $format, $definition['url']);
            $report = $importer->import($key, $rows, (bool) $this->option('dry-run'));
            $this->line(json_encode($report, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));

            return $report['errors'] === [] ? self::SUCCESS : self::FAILURE;
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        } finally {
            $lock->release();
        }
    }
}
