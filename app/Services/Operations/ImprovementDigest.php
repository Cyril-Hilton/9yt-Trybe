<?php

namespace App\Services\Operations;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;

final class ImprovementDigest
{
    // Fixed official sources only. Feed links are citations, never fetch targets.
    public const SOURCES = [
        'Laravel' => 'https://api.github.com/repos/laravel/framework/releases?per_page=20',
        'PHP' => 'https://www.php.net/releases/index.php?json=1&version=8&max=5',
        'Browser' => 'https://developer.chrome.com/static/blog/feed.xml',
    ];

    public function __construct(private OperationsAgent $operations) {}

    /** @return array{status: string} */
    public function weekly(): array
    {
        if (! config('operations.enabled', true)) {
            return ['status' => 'paused'];
        }
        if (! Schema::hasTable('operations_runs') || ! filter_var(config('operations.recommendation_email'), FILTER_VALIDATE_EMAIL)) {
            return ['status' => 'unavailable'];
        }

        $lock = Cache::lock('operations:weekly-recommendations', 180);
        if (! $lock->get()) {
            return ['status' => 'busy'];
        }

        try {
            $key = ['job' => 'weekly-recommendations', 'period' => now('UTC')->format('o-W')];
            // The unique database key protects against cache loss, concurrent runs,
            // process crashes and an expired lock. There is deliberately no force-send.
            $claimed = DB::table('operations_runs')->insertOrIgnore($key + [
                'status' => 'preparing', 'started_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            if (! $claimed) {
                return ['status' => 'already-recorded'];
            }

            try {
                $draft = $this->build();
                DB::table('operations_runs')->where($key)->update([
                    'status' => 'sending', 'result' => json_encode(['source_state' => $draft['source_state']]), 'updated_at' => now(),
                ]);
                Mail::raw($draft['body'], fn ($mail) => $mail
                    ->to(config('operations.recommendation_email'))
                    ->subject('9YT !TRYBE weekly feature and innovation recommendations — '.$key['period']));
            } catch (\Throwable $exception) {
                // SMTP may have accepted the message before a failure was reported.
                // Hold this period for review rather than risk a duplicate email.
                DB::table('operations_runs')->where($key)->update([
                    'status' => 'review_required', 'finished_at' => now(),
                    'result' => json_encode(['error_type' => class_basename($exception)]), 'updated_at' => now(),
                ]);

                return ['status' => 'review-required'];
            }

            DB::table('operations_runs')->where($key)->update(['status' => 'completed', 'finished_at' => now(), 'updated_at' => now()]);
            Cache::put('operations:recommendations:last-state', $draft['source_state'], now()->addWeeks(12));

            return ['status' => 'sent'];
        } finally {
            $lock->release();
        }
    }

    /** Build a reviewable preview. This never sends mail or claims a weekly run. */
    public function build(): array
    {
        $dependencies = $this->dependencies();
        try {
            $snapshot = $this->operations->snapshot();
        } catch (\Throwable) {
            $snapshot = [];
        }
        $previous = Cache::get('operations:recommendations:last-state');
        if (! is_array($previous)) {
            $stored = Schema::hasTable('operations_runs') ? DB::table('operations_runs')->where('job', 'weekly-recommendations')->where('status', 'completed')->orderByDesc('id')->value('result') : null;
            $previous = json_decode($stored ?? '{}', true)['source_state'] ?? [];
        }
        $state = $previous;
        $lines = [
            '9YT !TRYBE weekly feature and innovation recommendations',
            'Prepared: '.now('UTC')->toIso8601String(),
            'These are proposals for review. No packages, features or deployments have been changed.', '',
            'Observed application dependencies',
            'Laravel lockfile: '.$dependencies['laravel'].'; PHP constraint: '.$dependencies['php_constraint'].'; digest runtime PHP: '.PHP_VERSION,
            'Frontend lockfile: Vite '.$dependencies['vite'].'; Tailwind '.$dependencies['tailwind'].'; Alpine '.$dependencies['alpine'].'.',
            'The digest runtime may differ from the web server. Confirm the web runtime and extension requirements before any upgrade.', '',
            'App improvement proposals from aggregate observations',
        ];
        $counts = [];
        foreach (['support_needs_review', 'chat_needs_review', 'source_records_needing_review', 'events_upcoming'] as $key) {
            $counts[$key] = isset($snapshot[$key]) && is_numeric($snapshot[$key]) ? (int) $snapshot[$key] : null;
        }
        $lines[] = 'Evidence observed at '.($snapshot['generated_at_utc'] ?? 'unavailable').': '.implode('; ', array_map(fn ($key) => str_replace('_', ' ', $key).'='.($counts[$key] ?? 'unavailable'), array_keys($counts))).'.';
        if (($counts['support_needs_review'] ?? 0) + ($counts['chat_needs_review'] ?? 0) > 0) {
            $lines[] = '- Prioritise a support handoff queue with age and reason filters. Evidence: the pending review counts above. First measure queue age and common topics; use the findings to extend reviewed help guidance.';
        } else {
            $lines[] = '- Candidate experiment: add a helpful/not-helpful control to automated support answers, then measure the result before expanding coverage. Pending review counts alone do not prove answer quality or user demand.';
        }
        if (($counts['source_records_needing_review'] ?? 0) > 0) {
            $lines[] = '- Prioritise an event-source review workflow showing the original announcement and date evidence. Evidence: source records awaiting review above. Track review time and rejected records before adding more sources.';
        } else {
            $lines[] = '- Candidate experiment: measure event discovery to checkout completion before choosing new event filters or recommendations. Existing event counts do not establish conversion or demand.';
        }
        $lines[] = '- Candidate performance experiment: benchmark the event listing, checkout and QR scanner on a mid-range mobile device. Record page load, layout shift and interaction delay; prioritise changes only after collecting these measurements.';
        $lines[] = '';
        $lines[] = 'Official release and browser research';

        foreach (self::SOURCES as $source => $url) {
            $feed = $this->source($source, $url);
            $lines[] = $source.' source checked: '.$feed['checked_at'].'; '.($feed['available'] ? 'available' : 'unavailable').'.';
            $lines[] = 'Source endpoint: '.$url;
            if (! $feed['available']) {
                $lines[] = 'No verified update can be reported from this source for this check. No release or feature claim is inferred.';

                continue;
            }
            $entries = $feed['entries'];
            if ($source === 'Laravel') {
                $major = explode('.', ltrim($dependencies['laravel'], 'v'))[0];
                $matching = array_values(array_filter($entries, fn ($entry) => explode('.', $entry['version'])[0] === $major));
                $entries = array_slice($matching ?: $entries, 0, 1);
            } elseif ($source === 'PHP') {
                $branch = PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION.'.';
                $matching = array_values(array_filter($entries, fn ($entry) => str_starts_with($entry['version'], $branch)));
                $entries = array_slice($matching ?: $entries, 0, 1);
            } else {
                $matching = array_values(array_filter($entries, fn ($entry) => preg_match('/performance|baseline|css|lcp|inp|navigation|cache|web vital|transition/i', $entry['title'])));
                $entries = array_slice($matching ?: $entries, 0, 2);
            }
            $seen = $previous[$source] ?? [];
            foreach ($entries as $entry) {
                $fingerprint = hash('sha256', $entry['url'].'|'.$entry['published']);
                $lines[] = '- '.$entry['title'].' — published '.$entry['published'].'; '.(in_array($fingerprint, $seen, true) ? 'already included in a prior digest' : 'new observation since the last successful digest').'.';
                $lines[] = '  Reference: '.$entry['url'];
                if ($source === 'Laravel') {
                    $sameMajor = explode('.', $entry['version'])[0] === explode('.', ltrim($dependencies['laravel'], 'v'))[0];
                    $lines[] = '  Proposal: '.($sameMajor ? 'compare this release with the installed lockfile and review its release notes; it may already be installed or older' : 'research this different major version separately; compatibility with the current Laravel constraint is not established').'. Validate checkout, queues, authentication and support in staging before deciding on any update.';
                } elseif ($source === 'PHP') {
                    $lines[] = '  Proposal: compare this release with the actual web-server PHP version and the Composer PHP constraint. Read the official release notes, confirm extensions and dependency compatibility, then test in staging. No migration or security conclusion is inferred from a version number.';
                } else {
                    $lines[] = '  Proposal: evaluate the cited browser topic against the mobile performance experiment above. Check cross-browser support and retain a fallback before considering production use.';
                }
            }
            $state[$source] = array_slice(array_unique(array_merge($seen, array_map(fn ($entry) => hash('sha256', $entry['url'].'|'.$entry['published']), $entries))), -40);
        }
        $lines[] = '';
        $lines[] = 'Limits: source polling is bounded and may omit releases. An unavailable feed is not evidence of no updates. Counts contain no customer identities, message contents or payment records. Prioritisation and claimed benefits require measurement and human review.';

        return ['body' => implode("\n", $lines), 'source_state' => $state];
    }

    private function source(string $source, string $url): array
    {
        return Cache::remember('operations:recommendations:source:'.hash('sha256', $url), now()->addHours(6), function () use ($source, $url) {
            $result = ['available' => false, 'checked_at' => now('UTC')->toIso8601String(), 'entries' => []];
            try {
                $response = Http::connectTimeout(3)->timeout(8)->withOptions([
                    'allow_redirects' => false,
                    'progress' => function ($total, $downloaded): void {
                        if ($downloaded > 1048576) {
                            throw new \RuntimeException('Official source exceeds the response size limit.');
                        }
                    },
                ])
                    ->withHeaders(['User-Agent' => '9YT-Trybe-ImprovementDigest/1.0', 'Accept' => 'application/json, application/rss+xml, application/atom+xml, application/xml'])->get($url);
                if (! $response->successful() || strlen($response->body()) > 1048576) {
                    return $result;
                }
                $entries = $source === 'Browser' ? $this->browserEntries($response->body()) : $this->releaseEntries($source, $response->json() ?? []);
                usort($entries, fn ($a, $b) => strcmp($b['published'], $a['published']));
                $result['entries'] = $entries;
                $result['available'] = count($entries) > 0;
            } catch (\Throwable) {
                // Explicit source unavailability; never substitute guessed news.
            }

            return $result;
        });
    }

    private function releaseEntries(string $source, array $data): array
    {
        $entries = [];
        foreach (array_slice($data, 0, 20, true) as $key => $item) {
            if (! is_array($item)) {
                continue;
            }
            $version = ltrim((string) ($source === 'Laravel' ? ($item['tag_name'] ?? '') : $key), 'v');
            if (! preg_match('/^\d+\.\d+\.\d+$/D', $version) || ($item['draft'] ?? false) || ($item['prerelease'] ?? false)) {
                continue;
            }
            $date = $this->date($source === 'Laravel' ? ($item['published_at'] ?? '') : ($item['date'] ?? ''));
            $url = $source === 'Laravel' ? ($item['html_url'] ?? '') : self::SOURCES['PHP'];
            if (! $date || ($source === 'Laravel' && ! preg_match('~^https://github\.com/laravel/framework/releases/tag/v?\d+\.\d+\.\d+$~D', $url))) {
                continue;
            }
            $entries[] = ['title' => $source.' '.$version, 'version' => $version, 'published' => $date, 'url' => $url];
        }

        return $entries;
    }

    private function browserEntries(string $body): array
    {
        if (preg_match('/<!DOCTYPE|<!ENTITY/i', $body)) {
            return [];
        }
        $previousErrors = libxml_use_internal_errors(true);
        try {
            $xml = simplexml_load_string($body, 'SimpleXMLElement', LIBXML_NONET);
            if ($xml === false) {
                return [];
            }
            $entries = [];
            foreach (($xml->channel->item ?? $xml->entry) as $index => $item) {
                $url = (string) ($item->link['href'] ?? $item->link);
                $date = $this->date((string) ($item->pubDate ?? $item->published ?? $item->updated));
                if (! $date || ! preg_match('~^https://developer\.chrome\.com/blog/[a-zA-Z0-9/_-]+$~D', $url)) {
                    continue;
                }
                $title = mb_substr(trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', strip_tags((string) $item->title))), 0, 160);
                if ($title !== '') {
                    $entries[] = ['title' => $title, 'published' => $date, 'url' => $url];
                }
                if (count($entries) >= 20) {
                    break;
                }
            }

            return $entries;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previousErrors);
        }
    }

    private function date(string $value): ?string
    {
        if (! preg_match('/^(?:\d{4}-\d{2}-\d{2}(?:T|\s|$)|\d{1,2}\s+[A-Za-z]{3}\s+\d{4}(?:\s|$)|[A-Za-z]{3},\s+\d{1,2}\s+[A-Za-z]{3}\s+\d{4}\s)/D', $value)) {
            return null;
        }
        $parsed = date_parse($value);
        if ($parsed['warning_count'] > 0 || $parsed['error_count'] > 0) {
            return null;
        }
        try {
            $date = Carbon::parse($value, 'UTC');

            return $date->greaterThan(now('UTC')->endOfDay()) ? null : $date->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }

    private function dependencies(): array
    {
        $read = fn ($file) => is_file(base_path($file)) ? (json_decode(file_get_contents(base_path($file)), true) ?? []) : [];
        $composer = $read('composer.json');
        $lock = $read('composer.lock');
        $npm = $read('package-lock.json');
        $laravel = collect($lock['packages'] ?? [])->firstWhere('name', 'laravel/framework');

        return [
            'laravel' => $laravel['version'] ?? 'unavailable', 'php_constraint' => $composer['require']['php'] ?? 'unavailable',
            'vite' => $npm['packages']['node_modules/vite']['version'] ?? 'unavailable',
            'tailwind' => $npm['packages']['node_modules/tailwindcss']['version'] ?? 'unavailable',
            'alpine' => $npm['packages']['node_modules/alpinejs']['version'] ?? 'unavailable',
        ];
    }
}
