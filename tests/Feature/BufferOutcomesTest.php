<?php

namespace Tests\Feature;

use App\Services\Growth\BufferOutcomes;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class BufferOutcomesTest extends TestCase
{
    public function test_three_read_only_channel_queries_save_bounded_aggregate_counts(): void
    {
        config(['buffer_social.enabled' => true, 'buffer_social.api_key' => 'private-test-key',
            'buffer_social.organization_id' => 'org-test',
            'buffer_social.instagram_channel_id' => 'ig-test',
            'buffer_social.tiktok_channel_id' => 'tt-test',
            'buffer_social.twitter_channel_id' => 'x-test']);
        Http::preventStrayRequests();
        Http::fake(function ($request) {
            $query = (string) $request['query'];
            $this->assertStringContainsString('startDateTime: "'
                .now('UTC')->subDays(7)->startOfDay()->format('Y-m-d\TH:i:s\Z').'"', $query);
            $this->assertStringContainsString('endDateTime: "'
                .now('UTC')->subDay()->endOfDay()->format('Y-m-d\TH:i:s\Z').'"', $query);
            $channel = str_contains($query, 'ig-test') ? 'instagram'
                : (str_contains($query, 'tt-test') ? 'tiktok' : 'x');
            $values = ['instagram' => [7, 6, 5], 'tiktok' => [6, 1585, 1207], 'x' => [7, 0, null]][$channel];
            $metrics = [['type' => 'postCount', 'value' => $values[0], 'unit' => 'count']];
            if ($channel !== 'x') {
                $metrics[] = ['type' => 'views', 'value' => $values[1], 'unit' => 'count'];
                $metrics[] = ['type' => 'reach', 'value' => $values[2], 'unit' => 'count'];
            } else {
                $metrics[] = ['type' => 'impressions', 'value' => 0, 'unit' => 'count'];
            }
            return Http::response(['data' => ['aggregatedPostMetrics' => ['metrics' => $metrics,
                'metricsUpdatedAt' => now()->toIso8601String()]]]);
        });

        $this->artisan('growth:check-social-outcomes')->assertSuccessful();
        $result = Cache::get(BufferOutcomes::CACHE_KEY);
        $this->assertSame('checked', $result['status']);
        $this->assertSame(['status' => 'measured', 'sent_posts' => 7, 'views' => 6,
            'reach' => 5, 'impressions' => null], $result['channels']['instagram']);
        $this->assertSame(1585, $result['channels']['tiktok']['views']);
        $this->assertSame(1207, $result['channels']['tiktok']['reach']);
        $this->assertSame(0, $result['channels']['x']['impressions']);
        $this->assertNull($result['channels']['x']['reach']);
        $this->assertStringNotContainsString('private-test-key', json_encode($result));
        $this->assertStringNotContainsString('org-test', json_encode($result));
        $this->assertStringNotContainsString('ig-test', json_encode($result));
        $this->assertSame([now('UTC')->subDays(7)->toDateString(), now('UTC')->subDay()->toDateString()],
            $result['window']);
        $expectedStart = now('UTC')->subDays(7)->startOfDay()->format('Y-m-d\TH:i:s\Z');
        $expectedEnd = now('UTC')->subDay()->endOfDay()->format('Y-m-d\TH:i:s\Z');
        Http::assertSentCount(3);
        Http::assertSent(fn ($request) => $request->url() === 'https://api.buffer.com'
            && str_contains((string) $request['query'], 'aggregatedPostMetrics')
            && str_contains((string) $request['query'], 'startDateTime: "'.$expectedStart.'"')
            && str_contains((string) $request['query'], 'endDateTime: "'.$expectedEnd.'"')
            && $request->hasHeader('Authorization', 'Bearer private-test-key'));
    }

    public function test_failed_channel_is_unavailable_not_zero_and_never_retried_as_a_post(): void
    {
        config(['buffer_social.enabled' => true, 'buffer_social.api_key' => 'private-test-key',
            'buffer_social.organization_id' => 'org-test',
            'buffer_social.instagram_channel_id' => 'ig-test',
            'buffer_social.tiktok_channel_id' => '', 'buffer_social.twitter_channel_id' => '']);
        Http::preventStrayRequests();
        Http::fake(['https://api.buffer.com' => Http::response(['errors' => [['message' => 'quota']]], 429)]);
        $result = app(BufferOutcomes::class)->collect();
        $this->assertSame(['status' => 'unavailable'], $result['channels']['instagram']);
        Http::assertSentCount(1);
    }
}
