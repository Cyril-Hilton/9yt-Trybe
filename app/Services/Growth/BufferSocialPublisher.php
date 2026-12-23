<?php

namespace App\Services\Growth;

use App\Models\Event;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Throwable;

class BufferSocialPublisher
{
    private const API = 'https://api.buffer.com';
    private const UPLOAD = 'https://uploads.buffer.com/uploads/url';

    public function run(bool $dryRun = false): array
    {
        if (! Schema::hasTable('operations_runs')) {
            return ['status' => 'error', 'reason' => 'operations_migration_missing'];
        }

        $event = $this->candidate();
        $channels = $this->configuredChannels();
        if ($dryRun) {
            return ['status' => 'dry_run', 'event_id' => $event?->id,
                'artwork_ready' => $event && $this->artworkUrl($event) !== null,
                'configured_channels' => array_keys($channels),
                'enabled' => (bool) config('buffer_social.enabled')];
        }

        if (! config('buffer_social.enabled') || ! $this->key() || ! config('buffer_social.organization_id') || $channels === []) {
            return ['status' => 'inactive', 'reason' => 'connection_not_configured'];
        }
        if (! $event || ! ($artwork = $this->artworkUrl($event))) {
            return ['status' => 'inactive', 'reason' => 'no_verified_event_with_owned_artwork'];
        }

        $day = now('Africa/Accra')->toDateString();
        $pending = array_filter($channels, fn ($id, $service) => ! DB::table('operations_runs')
            ->where('job', 'buffer-social')->where('period', "$day:$service")->exists(), ARRAY_FILTER_USE_BOTH);
        if ($pending === []) {
            return ['status' => 'already_queued', 'event_id' => $event->id];
        }

        try {
            $this->verifyChannels($pending);
            // Uploading may be repeated after a network failure; this creates no public post.
            $assetId = $this->upload($artwork);
        } catch (Throwable $e) {
            return ['status' => 'error', 'reason' => 'buffer_preflight_failed', 'type' => class_basename($e)];
        }

        $queued = [];
        foreach ($pending as $service => $channelId) {
            $period = "$day:$service";
            $claimed = DB::table('operations_runs')->insertOrIgnore([
                'job' => 'buffer-social', 'period' => $period, 'status' => 'sending',
                'result' => json_encode(['event_id' => $event->id, 'service' => $service]),
                'started_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            if (! $claimed) {
                continue;
            }

            try {
                $post = $this->createPost($event, $service, $channelId, $assetId);
                DB::table('operations_runs')->where('job', 'buffer-social')->where('period', $period)
                    ->update(['status' => 'completed', 'result' => json_encode(['event_id' => $event->id,
                        'service' => $service, 'post_id' => $post['id'], 'due_at' => $post['dueAt'] ?? null]),
                        'finished_at' => now(), 'updated_at' => now()]);
                $queued[] = $service;
            } catch (Throwable $e) {
                // A timeout could mean Buffer accepted the post. Never retry blindly.
                DB::table('operations_runs')->where('job', 'buffer-social')->where('period', $period)
                    ->update(['status' => 'review_required', 'result' => json_encode(['event_id' => $event->id,
                        'service' => $service, 'error_type' => class_basename($e),
                        'error_detail' => mb_substr($e->getMessage(), 0, 240)]),
                        'finished_at' => now(), 'updated_at' => now()]);
            }
        }

        return ['status' => count($queued) === count($pending) ? 'queued' : 'review_required',
            'event_id' => $event->id, 'queued_channels' => $queued];
    }

    private function candidate(): ?Event
    {
        $used = DB::table('operations_runs')->where('job', 'buffer-social')
            ->where('started_at', '>=', now()->subDays(30))->get(['result'])
            ->map(fn ($row) => (int) (json_decode($row->result ?? '{}', true)['event_id'] ?? 0))
            ->filter()->all();

        $limit = min(60, max(1, (int) config('buffer_social.lookahead_days', 45)));
        // Queue slots can be hours away. Give every promotion at least two
        // days of lead time so Buffer cannot publish after the event starts.
        return Event::approved()->where('start_date', '>=', now()->addHours(48))
            ->where('start_date', '<=', now()->addDays($limit))
            ->where('slug', 'not like', 'ui-preview-%')
            ->whereNotNull('banner_image')->where('banner_image', '!=', '')
            ->whereNotIn('id', $used)
            ->where(function ($query) {
                $query->where(function ($internal) {
                    $internal->where('is_external', false)->whereNotNull('approved_at');
                })
                    ->orWhereHas('sourceRecord.source', function ($source) {
                        $source->where('enabled', true)->where('is_official', true)
                            ->where('auto_publish', true)->whereNotNull('verified_at')
                            ->where('verified_at', '<=', now());
                    });
            })
            ->orderBy('start_date')->limit(40)->get()
            ->first(fn (Event $event) => $this->artworkUrl($event) !== null);
    }

    private function artworkUrl(Event $event): ?string
    {
        $path = trim((string) $event->banner_image);
        if ($path === '' || preg_match('/placeholder|default|dummy|preview/i', $path)) {
            return null;
        }
        // Imported flyers keep their official source URL in the database. The
        // public accessor resolves an already cached, optimized local copy.
        $url = $event->banner_url;
        $baseHost = parse_url((string) config('app.url'), PHP_URL_HOST);
        if (! $url || parse_url($url, PHP_URL_SCHEME) !== 'https'
            || parse_url($url, PHP_URL_HOST) !== $baseHost
            || ! preg_match('/\.(?:jpe?g|png|webp)(?:\?.*)?$/i', $url)) {
            return null;
        }
        return $url;
    }

    private function configuredChannels(): array
    {
        $channels = [];
        foreach (['instagram', 'tiktok', 'twitter'] as $service) {
            if ($service === 'tiktok' && ! config('buffer_social.tiktok_photo_enabled')) {
                continue;
            }
            $id = trim((string) config("buffer_social.{$service}_channel_id"));
            if ($id !== '') {
                $channels[$service] = $id;
            }
        }
        return $channels;
    }

    private function key(): string
    {
        return trim((string) config('buffer_social.api_key'));
    }

    private function graphql(string $query, array $variables = []): array
    {
        $response = Http::withToken($this->key())->acceptJson()->timeout(12)
            ->post(self::API, ['query' => $query, 'variables' => $variables]);
        if (! $response->successful() || $response->json('errors')) {
            throw new \RuntimeException('Buffer API request failed.');
        }
        return (array) $response->json('data', []);
    }

    private function verifyChannels(array $configured): void
    {
        $data = $this->graphql('query($input: ChannelsInput!) { channels(input: $input) { id name service isQueuePaused isDisconnected isLocked } }',
            ['input' => ['organizationId' => (string) config('buffer_social.organization_id')]]);
        $found = collect($data['channels'] ?? [])->keyBy('id');
        foreach ($configured as $service => $id) {
            $channel = $found->get($id);
            $name = strtolower(ltrim((string) ($channel['name'] ?? ''), '@'));
            $expected = strtolower(ltrim((string) config(
                $service === 'twitter' ? 'buffer_social.twitter_account_name' : 'buffer_social.account_name'
            ), '@'));
            if (! $channel || $channel['service'] !== $service || $name !== $expected
                || ($channel['isQueuePaused'] ?? false) || ($channel['isDisconnected'] ?? false)
                || ($channel['isLocked'] ?? false)) {
                throw new \RuntimeException('The expected social channel is not connected and active.');
            }
        }
    }

    private function upload(string $url): string
    {
        $filename = basename((string) parse_url($url, PHP_URL_PATH));
        $response = Http::withToken($this->key())->acceptJson()->timeout(35)
            ->withHeaders(['Prefer' => 'wait=30'])->post(self::UPLOAD, [
                'url' => $url, 'metadata' => ['filename' => $filename,
                    'organizationId' => (string) config('buffer_social.organization_id')],
            ]);
        if (! $response->successful() || $response->json('status') !== 'ready' || ! $response->json('id')) {
            throw new \RuntimeException('Buffer artwork upload did not finish.');
        }
        return (string) $response->json('id');
    }

    private function createPost(Event $event, string $service, string $channelId, string $assetId): array
    {
        $source = $service === 'twitter' ? 'x' : $service;
        $url = rtrim((string) config('app.url'), '/').'/events/'.rawurlencode($event->slug)
            .'?utm_source='.$source.'&utm_medium=social&utm_campaign=daily_event';
        $venue = trim((string) $event->venue_name);
        $city = trim((string) $event->city);
        $date = $event->start_date?->format('j M Y') ?? '';
        $details = implode(' · ', array_filter([$date, $venue, $city]));
        $title = trim($event->title);
        $xPrefix = "$title · $details";
        $xSuffix = "\nEvent details: $url";
        $xBudget = max(0, 280 - mb_strlen($xSuffix));
        if (mb_strlen($xPrefix) > $xBudget) {
            $xPrefix = rtrim(mb_substr($xPrefix, 0, max(0, $xBudget - 1))).'…';
        }
        $text = match ($service) {
            'instagram' => "$title\n$details\n\nSave this for your plans. Find event details and the official ticket link on 9yttrybe.com.\n\n#9YTTrybe #Events",
            'tiktok' => "$title | $details\nYour next plan? Search this event on 9yttrybe.com.\n#9YTTrybe #Events",
            'twitter' => $xPrefix.$xSuffix,
            default => "$title\n$details\n$url",
        };
        // Buffer queue slots may be days away on a newly connected account.
        // Use an explicit near-term slot so an event is never advertised late.
        $input = ['text' => $text, 'channelId' => $channelId,
            'schedulingType' => 'automatic', 'mode' => 'customScheduled',
            'dueAt' => now()->addHour()->utc()->format('Y-m-d\TH:i:s\Z'),
            'assets' => [['image' => ['id' => $assetId]]]];
        if ($service === 'instagram') {
            $input['metadata'] = ['instagram' => ['type' => 'post', 'shouldShareToFeed' => true]];
        }
        $data = $this->graphql('mutation($input: CreatePostInput!) { createPost(input: $input) { ... on PostActionSuccess { post { id dueAt } } ... on MutationError { message } } }',
            ['input' => $input]);
        $post = $data['createPost']['post'] ?? null;
        if (! is_array($post) || empty($post['id'])) {
            $message = (string) ($data['createPost']['message'] ?? 'Buffer did not confirm the queued post.');
            throw new \RuntimeException($message);
        }
        return $post;
    }
}
