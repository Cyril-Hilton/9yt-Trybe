<?php

namespace App\Services\EventSources;

use App\Models\Event;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

class SocialFlyerIntake
{
    public function __construct(private ConfiguredEventSources $sources, private SourceUrlPolicy $urls,
        private SocialFlyerPage $pages, private SocialFlyerArtwork $artwork, private SocialFlyerVision $vision,
        private AnnouncedEventImporter $importer) {}

    /** Only exact deployment-configured official posts can enter the queue. */
    public function enqueue(string $key, string $postUrl): int
    {
        [$definition, $social, $post] = $this->trusted($key, $postUrl);
        $hash = hash('sha256', $key.'|'.$postUrl);
        DB::table('social_flyer_intakes')->insertOrIgnore([
            'source_key' => $key, 'post_hash' => $hash, 'post_url' => $postUrl,
            'image_url' => $post['image_url'] ?? null, 'status' => 'pending',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return (int) DB::table('social_flyer_intakes')->where('post_hash', $hash)->value('id');
    }

    public function run(int $limit = 2, int $seconds = 35, bool $dryRun = false): array
    {
        $report = ['queued' => 0, 'imported' => 0, 'review' => 0, 'duplicate' => 0, 'failed' => 0, 'vision_calls' => 0, 'knowledge' => 0, 'disabled' => ! config('social_flyers.vision_enabled')];
        if ($dryRun) {
            return $report;
        }
        $lock = Cache::lock('social-flyer:intake-worker', 120);
        if (! $lock->get()) {
            return [...$report, 'locked' => true];
        }
        $deadline = $this->clock() + max(1, min(45, $seconds));
        try {
            if (! $report['disabled']) {
                $ready = $this->vision->readiness();
                if (! $ready['ready']) {
                    return [...$report, 'deferred' => true, 'deferred_reason' => $ready['reason']];
                }
                if ($this->visionBudget($deadline) < 25) {
                    return [...$report, 'deferred' => true, 'deferred_reason' => 'insufficient_time_budget'];
                }
            }
            foreach (array_slice(config('social_flyers.sources', []), 0, 100, true) as $key => $social) {
                foreach (array_slice($social['posts'] ?? [], 0, 20) as $post) {
                    if ($this->clock() >= $deadline) {
                        break 2;
                    }
                    try {
                        $exists = DB::table('social_flyer_intakes')->where('post_hash', hash('sha256', $key.'|'.($post['url'] ?? '')))->exists();
                        $this->enqueue($key, $post['url'] ?? '');
                        if (! $exists) {
                            $report['queued']++;
                        }
                    } catch (Throwable) {
                        $report['review']++;
                    }
                }
            }
            if ($report['disabled']) {
                return $report;
            }
            $jobs = DB::table('social_flyer_intakes')->whereIn('status', ['pending', 'retry'])
                ->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
                ->orderBy('id')->limit(max(1, min(5, (int) config('social_flyers.max_per_run', 2), $limit)))->get();
            foreach ($jobs as $job) {
                $ready = $this->vision->readiness();
                if (! $ready['ready']) {
                    return [...$report, 'deferred' => true, 'deferred_reason' => $ready['reason']];
                }
                if ($this->visionBudget($deadline) < 25) {
                    return [...$report, 'deferred' => true, 'deferred_reason' => 'insufficient_time_budget'];
                }
                if (DB::table('social_flyer_vision_attempts')->where('attempted_at', '>=', now()->utc()->startOfDay())->count()
                    >= max(0, min(20, (int) config('social_flyers.daily_limit', 20)))) {
                    break;
                }
                $attempts = $job->attempts + 1;
                try {
                    [$definition, $social, $post] = $this->trusted($job->source_key, $job->post_url);
                    $image = $post['image_url'] ?? null;
                    $published = $post['published_at'] ?? null;
                    $explicitImage = is_string($image) && $image !== '';
                    if (! $explicitImage) {
                        $page = $this->pages->read($job->post_url, $social['post_hosts'], $social['image_hosts'], min(6, (int) ($deadline - $this->clock())));
                        $image ??= $page['image_url'];
                        $published ??= $page['published_at'];
                    }
                    if (! is_string($image) || ! EventArtwork::isSpecific($image)) {
                        throw new InvalidArgumentException('missing_specific_flyer');
                    }
                    $publishedAt = $this->publishedAt($published);
                    if ($publishedAt === null && ! $explicitImage) {
                        throw new InvalidArgumentException('missing_public_post_timestamp');
                    }
                    if ($deadline - $this->clock() < 3) {
                        break;
                    }
                    $prepared = $this->artwork->prepare($image, $social['image_hosts'], min(8, (int) ($deadline - $this->clock())));
                    $ready = $this->vision->readiness();
                    if (! $ready['ready']) {
                        return [...$report, 'deferred' => true, 'deferred_reason' => $ready['reason']];
                    }
                    if ($this->visionBudget($deadline) < 25) {
                        return [...$report, 'deferred' => true, 'deferred_reason' => 'insufficient_time_budget'];
                    }
                    $changes = ['image_url' => $image, 'post_published_at' => $publishedAt, 'image_sha256' => $prepared['sha'],
                        'optimized_sha256' => $prepared['optimized_sha'], 'artifact_path' => $prepared['path'], 'attempts' => $attempts, 'updated_at' => now()];
                    $duplicate = DB::table('social_flyer_intakes')->where('source_key', $job->source_key)->where('image_sha256', $prepared['sha'])->where('id', '<', $job->id)->exists();
                    if ($duplicate && ! array_key_exists('existing_event_id', $post)) {
                        DB::table('social_flyer_intakes')->where('id', $job->id)->update([...$changes, 'status' => 'duplicate']);
                        $report['duplicate']++;

                        continue;
                    }
                    // Reserve only when a complete25second request plus a
                    // bookkeeping margin still fits. Short manager passes must
                    // leave both intake status and the durable daily quota alone.
                    $visionSeconds = $this->visionBudget($deadline);
                    if ($visionSeconds < 25) {
                        return [...$report, 'deferred' => true, 'deferred_reason' => 'insufficient_time_budget'];
                    }
                    if (! $this->reserveVision($job->id)) {
                        break;
                    }
                    DB::table('social_flyer_intakes')->where('id', $job->id)->update($changes);
                    $report['vision_calls']++;
                    $extraction = $this->vision->extract($prepared['webp'], $visionSeconds);
                    DB::table('social_flyer_intakes')->where('id', $job->id)->update(['extraction' => json_encode($extraction, JSON_THROW_ON_ERROR)]);
                    $row = $this->eventRow($extraction, $job->post_hash, $job->post_url, $image, $social, $post);
                    if (array_key_exists('existing_event_id', $post)) {
                        $this->verifyKnownEvent($job->source_key, $row, $social, $post);
                        DB::table('social_flyer_intakes')->where('id', $job->id)->update(['status' => 'known_event', 'review_code' => null, 'next_attempt_at' => null, 'updated_at' => now()]);
                        $report['knowledge']++;

                        continue;
                    }
                    // Authority/host additions originate ONLY from reviewed server configuration.
                    $original = config('event_sources.sources', []);
                    $augmented = [...$definition, 'allowed_hosts' => array_values(array_unique([...$definition['allowed_hosts'], ...$social['post_hosts']])),
                        'artwork_hosts' => array_values(array_unique([...($definition['artwork_hosts'] ?? []), ...$social['image_hosts']]))];
                    config(['event_sources.sources' => [...$original, $job->source_key => $augmented]]);
                    try {
                        $result = $this->importer->import($job->source_key, [$row]);
                    } finally {
                        config(['event_sources.sources' => $original]);
                    }
                    if ($result['errors'] || $result['review'] || $result['protected']) {
                        throw new InvalidArgumentException('existing_importer_held_event');
                    }
                    if ($result['duplicates']) {
                        DB::table('social_flyer_intakes')->where('id', $job->id)->update(['status' => 'duplicate', 'review_code' => null, 'updated_at' => now()]);
                        $report['duplicate']++;

                        continue;
                    }
                    DB::table('social_flyer_intakes')->where('id', $job->id)->update(['status' => 'imported', 'review_code' => null, 'next_attempt_at' => null, 'updated_at' => now()]);
                    $report['imported']++;
                } catch (InvalidArgumentException) {
                    DB::table('social_flyer_intakes')->where('id', $job->id)->update(['status' => 'needs_review', 'review_code' => 'unverified_or_incomplete_facts', 'attempts' => $attempts, 'updated_at' => now()]);
                    $report['review']++;
                } catch (Throwable) {
                    DB::table('social_flyer_intakes')->where('id', $job->id)->update(['status' => $attempts >= 5 ? 'needs_review' : 'retry', 'review_code' => 'public_source_or_provider_unavailable',
                        'attempts' => $attempts, 'next_attempt_at' => now()->addSeconds(min(86400, 900 * 2 ** min(6, $attempts - 1))), 'updated_at' => now()]);
                    $report['failed']++;
                }
            }
        } finally {
            $lock->release();
        }

        return $report;
    }

    protected function clock(): float
    {
        return hrtime(true) / 1_000_000_000;
    }

    private function visionBudget(float $deadline): int
    {
        return min(25, max(0, (int) floor($deadline - $this->clock() - 1)));
    }

    private function trusted(string $key, string $postUrl): array
    {
        $definition = $this->sources->definition($key);
        if (! $this->sources->model($key, false)->canAutoPublish()) {
            throw new InvalidArgumentException('Source must be verified, enabled and official.');
        }
        $social = config('social_flyers.sources.'.$key);
        if (! is_array($social) || ! in_array($social['timezone'] ?? '', \DateTimeZone::listIdentifiers(), true)) {
            throw new InvalidArgumentException('Reviewed source configuration required.');
        }
        $this->urls->validate($postUrl, $social['post_hosts'] ?? []);
        foreach ($social['posts'] ?? [] as $post) {
            if (($post['url'] ?? null) !== $postUrl) {
                continue;
            }
            if (isset($post['image_url'])) {
                $this->urls->validate($post['image_url'], $social['image_hosts'] ?? []);
            }

            return [$definition, $social, $post];
        }
        throw new InvalidArgumentException('Post is not an explicitly reviewed official target.');
    }

    private function reserveVision(int $id): bool
    {
        return DB::transaction(function () use ($id) {
            $used = DB::table('social_flyer_vision_attempts')->where('attempted_at', '>=', now()->utc()->startOfDay())->count();
            if ($used >= max(0, min(20, (int) config('social_flyers.daily_limit', 20)))) {
                return false;
            }
            DB::table('social_flyer_vision_attempts')->insert(['intake_id' => $id, 'attempted_at' => now()]);

            return true;
        });
    }

    private function publishedAt(mixed $value): ?CarbonImmutable
    {
        if ($value === null) {
            return null;
        }
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-](?:0\d|1[0-3]):[0-5]\d|[+-]14:00)$/D', $value)) {
            throw new InvalidArgumentException('invalid_public_post_timestamp');
        }
        $canonical = str_ends_with($value, 'Z') ? substr($value, 0, -1).'+00:00' : $value;
        try {
            $date = CarbonImmutable::createFromFormat('!Y-m-d\TH:i:sP', $canonical);
        } catch (Throwable) {
            throw new InvalidArgumentException('invalid_public_post_timestamp');
        }
        if (! $date || $date->format('Y-m-d\TH:i:sP') !== $canonical || $date->isFuture()) {
            throw new InvalidArgumentException('invalid_public_post_timestamp');
        }

        return $date;
    }

    private function verifyKnownEvent(string $sourceKey, array $row, array $social, array $post): void
    {
        $id = $post['existing_event_id'];
        $keywords = $post['expected_title_keywords'] ?? null;
        if (! is_int($id) || $id < 1 || ! is_array($keywords) || ! array_is_list($keywords) || count($keywords) < 1 || count($keywords) > 5) {
            throw new InvalidArgumentException('Known event requires explicit identity evidence.');
        }
        $event = Event::query()->with('sourceRecord.source')->find($id);
        $record = $event?->sourceRecord;
        if (! $event || $event->status !== 'approved' || ! $event->is_external || ! $record || $record->review_status !== 'imported'
            || (int) $record->event_id !== (int) $event->id || $record->source?->key !== $sourceKey || ! $record->source->canAutoPublish()) {
            throw new InvalidArgumentException('Known event does not belong to the reviewed approved source.');
        }
        $same = static fn ($left, $right) => is_string($left) && is_string($right) && mb_strtolower(trim($left)) === mb_strtolower(trim($right));
        $location = $post['location'] ?? $social['location'] ?? [];
        if (! $same($event->country_code, $row['country_code']) || ! $same($event->city, $row['city'])
            || ! count(array_filter($location['venue_names'] ?? [], fn ($name) => self::sameVenue($name, $event->venue_name)))
            || CarbonImmutable::parse($event->start_date)->setTimezone($social['timezone'])->toDateString() !== substr($row['start_date'], 0, 10)) {
            throw new InvalidArgumentException('Known event date or venue context conflicts.');
        }
        $plain = static fn (string $value): string => preg_replace('/[^\pL\pN]+/u', '', mb_strtolower($value));
        foreach ($keywords as $keyword) {
            if (! is_string($keyword) || mb_strlen($keyword) > 60) {
                throw new InvalidArgumentException('Known event title evidence is invalid.');
            }
            $needle = $plain($keyword);
            if (mb_strlen($needle) < 3 || ! preg_match('/\pL/u', $needle) || in_array($needle, ['the', 'and', 'live', 'event', 'show', 'concert', 'festival'], true)
                || ! str_contains($plain($row['title']), $needle) || ! str_contains($plain($event->title), $needle)) {
                throw new InvalidArgumentException('Known event title evidence does not match.');
            }
        }
    }

    public function eventRow(array $facts, string $postHash, string $postUrl, string $imageUrl, array $social, array $post): array
    {
        $keys = ['title', 'date', 'start_time', 'venue_name', 'city', 'country_code', 'ticket_url', 'ussd_code'];
        if (array_diff(array_keys($facts), $keys) || array_diff($keys, array_keys($facts))) {
            throw new InvalidArgumentException('Unexpected extraction fields.');
        }
        foreach ($facts as $value) {
            if ($value !== null && (! is_string($value) || strlen($value) > 500 || preg_match('/[\x00-\x1F]/', $value))) {
                throw new InvalidArgumentException('Invalid extracted value.');
            }
        }
        foreach (['title', 'date'] as $key) {
            if (! is_string($facts[$key]) || trim($facts[$key]) === '') {
                throw new InvalidArgumentException('Literal title and full year/date are required.');
            }
        }
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $facts['date']) || ($facts['start_time'] !== null && ! preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $facts['start_time']))) {
            throw new InvalidArgumentException('Ambiguous event date/time.');
        }
        $location = $post['location'] ?? $social['location'] ?? [];
        $same = static fn ($left, $right) => is_string($left) && is_string($right) && mb_strtolower(trim($left)) === mb_strtolower(trim($right));
        // A venue's own reviewed post may omit its name from the artwork.
        // Only an explicit post-level assertion may inherit the verified
        // official source's venue; a logo or arbitrary social repost cannot.
        if (! is_string($facts['venue_name']) || trim($facts['venue_name']) === '') {
            if (($post['hosted_at_source_venue'] ?? false) !== true
                || ! is_string($location['venue_names'][0] ?? null)
                || trim($location['venue_names'][0]) === '') {
                throw new InvalidArgumentException('Missing printed venue needs a reviewed official host-venue assertion.');
            }
            $facts['venue_name'] = $location['venue_names'][0];
        }
        if (! preg_match('/^[A-Z]{2}$/D', $location['country_code'] ?? '') || ! is_string($location['city'] ?? null) || trim($location['city']) === ''
            || ! count(array_filter($location['venue_names'] ?? [], fn ($name) => self::sameVenue($name, $facts['venue_name'])))) {
            throw new InvalidArgumentException('Venue requires a reviewed official identity match.');
        }
        // Store the reviewed display name, not spacing or punctuation copied
        // from stylized logo lettering.
        $facts['venue_name'] = $location['venue_names'][0];
        if ($facts['country_code'] !== null && ! $same($facts['country_code'], $location['country_code'])) {
            throw new InvalidArgumentException('Printed country conflicts with reviewed venue context.');
        }
        $aliases = $location['city_aliases'] ?? [];
        if (! is_array($aliases) || ! array_is_list($aliases) || count($aliases) > 8) {
            throw new InvalidArgumentException('Reviewed city aliases must be a bounded list.');
        }
        foreach ($aliases as $alias) {
            if (! is_string($alias) || trim($alias) === '' || mb_strlen($alias) > 80
                || preg_match('/[\x00-\x1F]/', $alias)) {
                throw new InvalidArgumentException('Reviewed city alias is invalid.');
            }
        }
        if ($facts['city'] !== null && ! $same($facts['city'], $location['city'])
            && ! count(array_filter($aliases, fn ($alias) => $same($facts['city'], $alias)))) {
            throw new InvalidArgumentException('Printed city conflicts with reviewed venue context.');
        }
        $facts['country_code'] = $location['country_code'];
        $facts['city'] = $location['city'];
        try {
            $day = CarbonImmutable::createFromFormat('!Y-m-d', $facts['date'], $social['timezone']);
        } catch (Throwable) {
            throw new InvalidArgumentException('Impossible event date.');
        }
        if (! $day || $day->format('Y-m-d') !== $facts['date'] || $day->lt(CarbonImmutable::now($social['timezone'])->startOfDay())) {
            throw new InvalidArgumentException('Past or impossible flyer date requires review.');
        }
        $start = null;
        if ($facts['start_time'] !== null) {
            try {
                $start = CarbonImmutable::createFromFormat('!Y-m-d H:i', $facts['date'].' '.$facts['start_time'], $social['timezone']);
            } catch (Throwable) {
                throw new InvalidArgumentException('Impossible event time.');
            }
            if (! $start || $start->format('Y-m-d H:i') !== $facts['date'].' '.$facts['start_time']) {
                throw new InvalidArgumentException('Impossible event time.');
            }
            foreach ([-3600, 3600] as $shift) {
                if ($start->addSeconds($shift)->format('Y-m-d H:i') === $start->format('Y-m-d H:i')) {
                    throw new InvalidArgumentException('Ambiguous daylight-saving time.');
                }
            }
        }
        // Booking destinations originate only from exact reviewed post metadata.
        $ticket = $facts['ticket_url'] !== null && $facts['ticket_url'] === ($post['ticket_url'] ?? null) ? $facts['ticket_url'] : null;
        $ussd = $facts['ussd_code'] !== null && $facts['ussd_code'] === ($post['ussd_code'] ?? null) ? $facts['ussd_code'] : null;

        return ['id' => 'social-flyer-'.$postHash, 'title' => trim($facts['title']), 'source_url' => $postUrl, 'artwork_url' => $imageUrl,
            'start_date' => $start?->toIso8601String() ?? $facts['date'], 'end_date' => $facts['date'], 'time_to_be_confirmed' => $start === null, 'end_time_to_be_confirmed' => true,
            'timezone' => $social['timezone'], 'location_type' => 'venue', 'venue_name' => $facts['venue_name'], 'city' => $facts['city'],
            'country_code' => $facts['country_code'], 'external_ticket_url' => $ticket, 'external_ussd_code' => $ussd];
    }

    private static function sameVenue(mixed $left, mixed $right): bool
    {
        if (! is_string($left) || ! is_string($right)) {
            return false;
        }
        $left = mb_strtolower(trim($left));
        $right = mb_strtolower(trim($right));
        if ($left === $right && $left !== '') {
            return true;
        }
        // A logo can style a verified name with punctuation or spaces.
        // Require the complete normalized name, never a substring or fuzzy match.
        $plain = static fn (string $name): string => preg_replace('/[^\\pL\\pN]+/u', '', $name) ?? '';
        $left = $plain($left);
        $right = $plain($right);

        return mb_strlen($left) >= 3 && $left === $right;
    }
}
