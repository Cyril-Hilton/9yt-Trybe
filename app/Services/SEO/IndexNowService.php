<?php

namespace App\Services\SEO;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class IndexNowService
{
    private const QUEUE_KEY = 'seo:indexnow:pending_urls';

    private const VERSIONS_KEY = 'seo:indexnow:pending_versions';

    private const LOCK_KEY = 'seo:indexnow:queue-lock';

    public function queueUrls(array $urls): void
    {
        $urls = array_values(array_filter(array_unique($urls), fn ($url) => is_string($url) && $url !== ''));
        if ($urls === []) {
            return;
        }
        Cache::lock(self::LOCK_KEY, 10)->block(5, function () use ($urls): void {
            $pending = Cache::get(self::QUEUE_KEY, []);
            $versions = (array) Cache::get(self::VERSIONS_KEY, []);
            foreach ($urls as $url) {
                $versions[$url] = (string) Str::uuid();
            }
            Cache::forever(self::QUEUE_KEY, array_values(array_unique(array_merge(is_array($pending) ? $pending : [], $urls))));
            Cache::forever(self::VERSIONS_KEY, $versions);
        });
    }

    public function flushQueued(): int
    {
        [$urls, $versions] = Cache::lock(self::LOCK_KEY, 10)->block(5, function (): array {
            $pending = Cache::get(self::QUEUE_KEY, []);

            return [is_array($pending) ? array_slice($pending, 0, 1000) : [], (array) Cache::get(self::VERSIONS_KEY, [])];
        });
        if ($urls === [] || ! $this->submitUrls($urls)) {
            return 0;
        }
        // A publication can add or update a URL while the network submission is in progress.
        Cache::lock(self::LOCK_KEY, 10)->block(5, function () use ($urls, $versions): void {
            $current = (array) Cache::get(self::QUEUE_KEY, []);
            $currentVersions = (array) Cache::get(self::VERSIONS_KEY, []);
            $submitted = array_fill_keys($urls, true);
            $remaining = array_values(array_filter($current, function ($url) use ($submitted, $versions, &$currentVersions): bool {
                if (isset($submitted[$url]) && ($currentVersions[$url] ?? null) === ($versions[$url] ?? null)) {
                    unset($currentVersions[$url]);

                    return false;
                }

                return true;
            }));
            Cache::forever(self::QUEUE_KEY, $remaining);
            Cache::forever(self::VERSIONS_KEY, $currentVersions);
        });

        return count($urls);
    }

    public function submitUrls(array $urls): bool
    {
        $key = trim((string) config('services.indexnow.key'));
        if ($key === '') {
            return false;
        }

        $host = trim((string) config('services.indexnow.host'));
        if ($host === '') {
            $host = parse_url(config('app.url'), PHP_URL_HOST) ?: '';
        }

        if ($host === '') {
            return false;
        }

        $payload = [
            'host' => $host,
            'key' => $key,
            'urlList' => array_values(array_unique($urls)),
        ];

        $keyLocation = trim((string) config('services.indexnow.key_location'));
        if ($keyLocation !== '') {
            $payload['keyLocation'] = $keyLocation;
        }

        try {
            $response = Http::timeout(8)
                ->when(app()->environment('local'), fn ($h) => $h->withoutVerifying())
                ->retry(1, 200)
                ->acceptJson()
                ->post('https://api.indexnow.org/indexnow', $payload);

            if ($response->successful()) {
                return true;
            }

            \Log::warning('IndexNow submission failed.', [
                'status' => $response->status(),
                'body' => $response->body(),
            ]);
        } catch (\Throwable $e) {
            \Log::warning('IndexNow submission error.', [
                'error' => $e->getMessage(),
            ]);
        }

        return false;
    }
}
