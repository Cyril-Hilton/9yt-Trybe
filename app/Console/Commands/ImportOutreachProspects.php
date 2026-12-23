<?php

namespace App\Console\Commands;

use App\Models\OutreachProspect;
use Illuminate\Console\Command;

class ImportOutreachProspects extends Command
{
    protected $signature = 'outreach:import {file : CSV with organisation,email,segment,source_url}';

    protected $description = 'Add researched public business contacts to the daily outreach queue.';

    public function handle(): int
    {
        $path = $this->argument('file');
        if (!is_file($path) || !is_readable($path)) {
            $this->error('CSV file is not readable.');
            return self::FAILURE;
        }

        $handle = fopen($path, 'rb');
        $headers = array_map(fn ($header) => strtolower(trim((string) $header)), fgetcsv($handle) ?: []);
        foreach (['organisation', 'email', 'segment', 'source_url'] as $required) {
            if (!in_array($required, $headers, true)) {
                fclose($handle);
                $this->error('Missing CSV column: ' . $required);
                return self::FAILURE;
            }
        }

        $added = 0;
        $skipped = 0;
        while (($values = fgetcsv($handle)) !== false) {
            $row = array_combine($headers, array_pad($values, count($headers), ''));
            if (!$row) { $skipped++; continue; }
            $email = strtolower(trim($row['email']));
            $name = trim($row['organisation']);
            $source = trim($row['source_url']);
            if (!$name || !filter_var($email, FILTER_VALIDATE_EMAIL) || !filter_var($source, FILTER_VALIDATE_URL)
                || !in_array(parse_url($source, PHP_URL_SCHEME), ['http', 'https'], true)) {
                $skipped++;
                continue;
            }

            if (OutreachProspect::where('email', $email)->exists()) {
                $skipped++;
                continue;
            }

            OutreachProspect::create([
                'organisation' => $name,
                'email' => $email,
                'segment' => trim($row['segment']),
                'source_url' => $source,
                'status' => 'ready',
            ]);
            $added++;
        }

        fclose($handle);
        $this->info("Added {$added}; skipped {$skipped} existing or invalid contacts.");
        return self::SUCCESS;
    }
}
