<?php

namespace App\Services\Growth;

use Illuminate\Support\Facades\Http;

/** Read-only, bounded aggregate of sent posts on owned Buffer channels. */
final class BufferOutcomes
{
    public const CACHE_KEY = 'growth:buffer:last-outcomes';

    public function collect(): array
    {
        $key = trim((string) config('buffer_social.api_key', ''));
        $organization = trim((string) config('buffer_social.organization_id', ''));
        $channels = array_filter([
            'instagram' => trim((string) config('buffer_social.instagram_channel_id', '')),
            'tiktok' => trim((string) config('buffer_social.tiktok_channel_id', '')),
            'x' => trim((string) config('buffer_social.twitter_channel_id', '')),
        ]);
        if (! config('buffer_social.enabled') || $key === '' || $organization === '' || $channels === []) {
            return ['status' => 'not_configured', 'checked_at' => now()->toIso8601String()];
        }

        // Compare the seven completed UTC days. Never query more than three channels.
        $end = now('UTC')->subDay()->endOfDay();
        $start = $end->copy()->subDays(6)->startOfDay();
        $window = [$start->toDateString(), $end->toDateString()];
        $outcomes = [];
        foreach ($channels as $name => $channelId) {
            try {
                $query = 'query BufferOutcomes { aggregatedPostMetrics(input: {'
                    .' organizationId: '.json_encode($organization, JSON_THROW_ON_ERROR)
                    .' startDateTime: '.json_encode($start->format('Y-m-d\TH:i:s\Z'), JSON_THROW_ON_ERROR)
                    .' endDateTime: '.json_encode($end->format('Y-m-d\TH:i:s\Z'), JSON_THROW_ON_ERROR)
                    .' channelIds: ['.json_encode($channelId, JSON_THROW_ON_ERROR).']'
                    .' }) { metrics { type value unit } metricsUpdatedAt } }';
                $response = Http::withToken($key)->acceptJson()->timeout(8)
                    ->post('https://api.buffer.com', ['query' => $query]);
                $data = $response->successful() ? $response->json() : null;
                $aggregate = is_array($data) && empty($data['errors'])
                    ? ($data['data']['aggregatedPostMetrics'] ?? null) : null;
                if (! is_array($aggregate) || ! is_array($aggregate['metrics'] ?? null)) {
                    $outcomes[$name] = ['status' => 'unavailable'];
                    continue;
                }
                $counts = ['postCount' => null, 'views' => null, 'reach' => null, 'impressions' => null];
                foreach ($aggregate['metrics'] as $metric) {
                    if (! is_array($metric) || ! array_key_exists((string) ($metric['type'] ?? ''), $counts)
                        || ($metric['unit'] ?? null) !== 'count') continue;
                    $value = $metric['value'] ?? null;
                    if (is_numeric($value) && (float) $value >= 0 && (float) $value <= 1000000000) {
                        $counts[$metric['type']] = (int) $value;
                    }
                }
                $outcomes[$name] = $counts['postCount'] === null
                    ? ['status' => 'unavailable']
                    : ['status' => 'measured', 'sent_posts' => $counts['postCount'],
                        'views' => $counts['views'], 'reach' => $counts['reach'],
                        'impressions' => $counts['impressions']];
            } catch (\Throwable) {
                $outcomes[$name] = ['status' => 'unavailable'];
            }
        }

        return ['status' => 'checked', 'checked_at' => now()->toIso8601String(),
            'window' => $window, 'channels' => $outcomes];
    }
}
