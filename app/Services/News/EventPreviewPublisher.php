<?php

namespace App\Services\News;

use App\Models\Article;
use App\Models\Event;
use App\Services\Discovery\WorldLocationCatalog;
use App\Services\EventSources\AnnouncedEventImporter;
use App\Services\EventSources\ConfiguredEventSources;
use App\Services\EventSources\EventArtwork;
use App\Services\EventSources\SourceUrlPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/** Original fact summaries only: no model calls, copied promotional prose, or invented line-ups. */
class EventPreviewPublisher
{
    public const HEALTH_KEY = 'news:event-previews:last-run';

    private const RENDER_FIELDS = ['title', 'slug', 'type', 'category', 'description', 'content', 'image_path', 'source_name', 'source_url', 'author', 'meta_title', 'meta_description', 'country_code', 'city'];

    public function __construct(private ConfiguredEventSources $sources, private SourceUrlPolicy $urls, private AnnouncedEventImporter $imports) {}

    public function run(int $limit = 3, int $seconds = 20, bool $dryRun = false): array
    {
        if (! Schema::hasColumn('news_articles', 'source_event_id')) throw new RuntimeException('The event preview migration must be installed.');
        if (! Schema::hasTable('event_preview_publications')) throw new RuntimeException('The durable event preview publication ledger must be installed.');
        $report = ['at' => now()->toIso8601String(), 'created' => 0, 'updated' => 0, 'held' => 0, 'protected' => 0, 'unchanged' => 0, 'skipped' => 0, 'scanned' => 0, 'dry_run' => $dryRun, 'paid_api_requests' => 0, 'previews' => []];
        if (! config('event_previews.enabled', true)) return [...$report, 'status' => 'disabled'];
        $deadline = microtime(true) + min(45, max(1, $seconds));
        $scanLimit = min(500, max(10, (int) config('event_previews.scan_limit', 200)));
        $cursor = (int) Cache::get('news:event-previews:existing-cursor', 0);
        $existing = Article::whereNotNull('event_preview_status')->where('id', '>', $cursor)->with('sourceEvent.sourceRecord.source')->orderBy('id')->limit($scanLimit)->get();
        if ($existing->isEmpty() && $cursor > 0) $existing = Article::whereNotNull('event_preview_status')->with('sourceEvent.sourceRecord.source')->orderBy('id')->limit($scanLimit)->get();
        foreach ($existing as $article) {
            if (microtime(true) >= $deadline - .1) break;
            $report['scanned']++;
            $result = DB::transaction(function () use ($article, $dryRun) {
                $locked = Article::whereKey($article->id)->lockForUpdate()->with('sourceEvent.sourceRecord.source')->first();

                return $locked ? $this->refresh($locked, $dryRun) : 'unchanged';
            });
            $report[$result]++;
            $cursor = $article->id;
        }
        if (! $dryRun) Cache::forever('news:event-previews:existing-cursor', $cursor);
        $daily = DB::table('event_preview_publications')->whereBetween('created_at', [now()->utc()->startOfDay(), now()->utc()->endOfDay()])->count();
        $remaining = max(0, min($limit, (int) config('event_previews.max_per_run', 3), max(0, (int) config('event_previews.daily_limit', 24) - $daily)));
        $query = Event::where('status', 'approved')->where('is_external', true)->whereNotNull('event_source_record_id')
            ->where('end_date', '>=', now())->where('start_date', '<=', now()->addDays(min(1095, max(1, (int) config('event_previews.lookahead_days', 180)))))
            ->whereNotIn('id', DB::table('event_preview_publications')->select('event_id'))
            ->whereNotIn('id', Article::whereNotNull('source_event_id')->select('source_event_id'));
        $cursors = (array) Cache::get('news:event-previews:country-cursors', []);
        $simulated = [];
        foreach ($this->candidates($query, $scanLimit, $cursors, $remaining, $deadline, $simulated, $report) as $event) {
            $article = DB::transaction(function () use ($event, $dryRun) {
                if (Article::where('source_event_id', $event->id)->lockForUpdate()->exists()) return null;
                $event = Event::whereKey($event->id)->lockForUpdate()->with('sourceRecord.source')->first();
                $facts = $event ? $this->facts($event) : null;
                if (! $facts || $this->alreadyCovered($event, [])) return null;
                if ($dryRun) {
                    if (DB::table('event_preview_publications')->where('event_id', $event->id)->exists()) return null;
                } elseif (! DB::table('event_preview_publications')->insertOrIgnore(['event_id' => $event->id, 'created_at' => now()])) {
                    return null;
                }
                $article = new Article($this->render($facts));
                $article->source_event_id = $event->id;
                $article->source_event_facts = $facts;
                $article->source_facts_hash = $this->hash($facts);
                $article->event_preview_status = 'published';
                $article->is_published = true;
                $article->published_at = now();
                $article->source_render_hash = $this->renderHash($article);
                if (! $dryRun) {
                    $article->save();
                    DB::table('event_preview_publications')->where('event_id', $event->id)->update(['article_id' => $article->id]);
                }

                return $article;
            });
            if ($article) {
                if ($dryRun) $simulated[] = $event;
                $report['created']++; $remaining--;
                $report['previews'][] = ['event_id' => $event->id, 'title' => $article->title, 'slug' => $article->slug];
            }
        }
        if (! $dryRun) {
            Cache::forever('news:event-previews:country-cursors', $cursors);
            Cache::put(self::HEALTH_KEY, $report, now()->addDays(7));
        }

        return $report;
    }

    /** Visit Ghana and the least recently covered markets before taking a second story from one market. */
    private function candidates(Builder $query, int $scanLimit, array &$cursors, int &$remaining, float $deadline, array &$simulated, array &$report): \Generator
    {
        if ($remaining <= 0) return;
        $countries = (clone $query)->whereNotNull('country_code')->distinct()->pluck('country_code');
        $history = DB::table('event_preview_publications as p')->join('events as e', 'e.id', '=', 'p.event_id')
            ->groupBy('e.country_code')->selectRaw('e.country_code, MAX(p.created_at) AS last_seen')->pluck('last_seen', 'country_code');
        $countries = $countries->sortBy(fn ($code) => [$code !== 'GH', $history[$code] ?? '', $code])->values();
        if ($countries->isEmpty()) return;
        $batch = max(1, (int) ceil($scanLimit / $countries->count()));
        $priority = (clone $query)->whereHas('sourceRecord.source', fn ($source) => $source->whereIn('key', config('event_previews.priority_sources', [])))
            ->with('sourceRecord.source')->orderBy('start_date')->orderBy('id')->limit($scanLimit)->get()->groupBy('country_code');
        $queues = [];
        $scanned = 0;
        $indexes = [];
        do {
            $found = false;
            foreach ($countries as $country) {
                if ($remaining <= 0 || microtime(true) >= $deadline - .1) return;
                if (! isset($queues[$country])) {
                    $local = (clone $query)->where('country_code', $country)->with('sourceRecord.source')->orderBy('id')->limit($batch);
                    $cursor = $cursors[$country] ?? 0;
                    $rows = (clone $local)->where('id', '>', $cursor)->get();
                    if ($rows->isEmpty() && $cursor) $rows = $local->get();
                    $queues[$country] = ($priority[$country] ?? collect())->concat($rows)->unique('id')->values();
                }
                $indexes[$country] ??= 0;
                while ($event = $queues[$country]->get($indexes[$country]++)) {
                    if ($scanned >= $scanLimit || microtime(true) >= $deadline - .1) return;
                    $scanned++;
                    $report['scanned']++;
                    if (! ($priority[$country] ?? collect())->contains('id', $event->id)) $cursors[$country] = $event->id;
                    if (! $this->facts($event) || $this->alreadyCovered($event, $simulated)) {
                        $report['skipped']++;
                        continue;
                    }
                    $found = true;
                    yield $event;
                    break;
                }
            }
        } while ($found && $remaining > 0);
    }

    private function alreadyCovered(Event $event, array $simulated): bool
    {
        $day = CarbonImmutable::instance($event->start_date)->setTimezone($event->timezone);
        $peers = Event::where('country_code', $event->country_code)
            ->whereBetween('start_date', [$day->startOfDay()->utc(), $day->endOfDay()->utc()])
            ->where(function ($query) {
                $query->whereIn('id', DB::table('event_preview_publications')->select('event_id'))
                    ->orWhereIn('id', Article::whereNotNull('source_event_id')->select('source_event_id'));
            })->get();
        return $peers->concat($simulated)->contains(fn ($peer) => $this->samePerformance($event, $peer));
    }

    private function samePerformance(Event $event, Event $peer): bool
    {
        $normalize = static fn ($value) => trim(preg_replace('/[^\pL\pN]+/u', ' ', mb_strtolower($value ?? '')));
        if ($event->country_code !== $peer->country_code || $normalize($event->city) !== $normalize($peer->city)
            || $event->start_date->format('Y-m-d H:i') !== $peer->start_date->format('Y-m-d H:i')) return false;
        if ($event->time_to_be_confirmed || $peer->time_to_be_confirmed) {
            $sameTicket = $event->external_ticket_url && $event->external_ticket_url === $peer->external_ticket_url;
            $sameFlyer = $event->banner_image && $event->banner_image === $peer->banner_image;
            if (! $sameTicket && ! $sameFlyer) return false;
        }
        // Ticket partners often append the calendar year and artist billing to an official festival name.
        $year = $event->start_date->format('Y');
        $title = static fn ($text) => preg_split('/\s+(?:with|featuring|feat)\s+/u', trim(preg_replace('/\b'.$year.'\b/u', '', $normalize($text))), 2);
        [$left, $right] = [$title($event->title), $title($peer->title)];
        if ($left[0] === '' || trim($left[0]) !== trim($right[0]) || (isset($left[1], $right[1]) && $left[1] !== $right[1])) return false;
        $venue = static fn ($text) => array_map(fn ($part) => str_replace('sports stadium', 'stadium', $normalize($part)), explode(',', $text, 2));
        [$left, $right] = [$venue($event->venue_name), $venue($peer->venue_name)];
        return $left[0] !== '' && $left[0] === $right[0] && (! isset($left[1], $right[1]) || $left[1] === $right[1]);
    }

    private function refresh(Article $article, bool $dryRun): string
    {
        if ($article->event_preview_status === 'editorial_hold' || ! $article->source_render_hash
            || ! hash_equals($article->source_render_hash, $this->renderHash($article))
            || ! $article->published_at || $article->published_at->isFuture()
            || (! $article->is_published && $article->event_preview_status === 'published')) {
            if (! $dryRun && $article->event_preview_status !== 'editorial_hold') {
                $article->timestamps = false; $article->event_preview_status = 'editorial_hold'; $article->saveQuietly();
            }

            return 'protected';
        }
        $event = $article->sourceEvent;
        // Past previews remain dated archives; source revocations and corrections
        // still apply, without changing their original publication dates.
        $facts = $event ? $this->facts($event) : null;
        if (! $facts) {
            if (! $article->is_published && $article->event_preview_status === 'source_hold') return 'unchanged';
            if (! $dryRun) $article->fill(['is_published' => false, 'event_preview_status' => 'source_hold'])->save();

            return 'held';
        }
        if ($article->source_facts_hash === $this->hash($facts) && $article->is_published && $article->event_preview_status === 'published') return 'unchanged';
        $attributes = $this->render($facts);
        unset($attributes['slug']); // Public article URLs remain stable when an event changes its title/date.
        if (! $dryRun) {
            $article->fill($attributes);
            $article->source_event_facts = $facts; $article->source_facts_hash = $this->hash($facts);
            $article->event_preview_status = 'published'; $article->is_published = true;
            $article->source_render_hash = $this->renderHash($article);
            $article->save();
        }

        return 'updated';
    }

    private function facts(Event $event): ?array
    {
        try {
            $record = $event->sourceRecord; $source = $record?->source;
            if ($event->status !== 'approved' || ! $record || ! $source || $record->review_status !== 'imported' || ! empty($record->payload['cancelled']) || ! $source->canAutoPublish()
                || (int) $record->event_id !== (int) $event->id
                || ! $event->approved_at || $event->approved_at->isFuture() || ! $record->imported_at || $record->imported_at->isFuture()
                || ! $this->imports->isManaged($event, $record) || $event->recurrence_parent_id || $event->event_type === 'recurring'
                || ! empty($event->recurrence_config) || str_starts_with($record->external_id, 'mood-weekly/')
                || in_array($source->key, config('event_previews.excluded_sources', []), true)) return null;
            $definition = $this->sources->definition($source->key);
            if (empty($definition['enabled']) || empty($definition['official']) || empty($definition['auto_publish']) || empty($definition['verified_at'])
                || ($definition['programme_adapter'] ?? '') !== '' || CarbonImmutable::parse($definition['verified_at'])->isFuture()) return null;
            $announced = $record->payload;
            foreach (['title', 'venue_name', 'city', 'country_code', 'timezone', 'external_ticket_url', 'external_ussd_code'] as $field) {
                if (($announced[$field] ?? null) !== $event->getAttribute($field)) return null;
            }
            foreach (['start_date', 'end_date'] as $field) {
                if (! isset($announced[$field]) || ! CarbonImmutable::parse($announced[$field])->equalTo($event->getAttribute($field))) return null;
            }
            foreach (['time_to_be_confirmed', 'end_time_to_be_confirmed'] as $field) {
                if ((bool) ($announced[$field] ?? false) !== (bool) $event->getAttribute($field)) return null;
            }
            $category = $this->category($event, $source->key);
            if (! $category || ! $event->slug || ! $event->venue_name || ! $event->city || ! preg_match('/^[A-Z]{2}$/D', $event->country_code ?? '')
                || ! $event->start_date || ! $event->end_date || $event->end_date->lte($event->start_date)
                || ! EventArtwork::isSpecific($event->banner_image) || ($record->payload['artwork_url'] ?? null) !== $event->banner_image) return null;
            $image = $this->urls->validate($event->banner_image, $definition['artwork_hosts'] ?? []);
            $official = $this->urls->validate($record->source_url, $definition['allowed_hosts'] ?? []);
            $ticket = $event->external_ticket_url ? $this->urls->validate($event->external_ticket_url, $definition['ticket_hosts'] ?? []) : null;
            $country = collect(app(WorldLocationCatalog::class)->countries())->firstWhere('code', $event->country_code)['name'] ?? null;
            if (! $country) return null;

            return ['event_id' => $event->id, 'title' => $event->title, 'category' => $category, 'event_url' => $event->public_url,
                'source_key' => $source->key, 'source_name' => $source->name, 'source_url' => $official,
                'start_date' => CarbonImmutable::instance($event->start_date)->utc()->toIso8601String(), 'end_date' => CarbonImmutable::instance($event->end_date)->utc()->toIso8601String(),
                'timezone' => $event->timezone, 'time_to_be_confirmed' => (bool) $event->time_to_be_confirmed, 'end_time_to_be_confirmed' => (bool) $event->end_time_to_be_confirmed,
                'venue_name' => $event->venue_name, 'city' => $event->city, 'country_code' => $event->country_code, 'country_name' => $country,
                'ticket_url' => $ticket, 'ussd' => $event->external_ussd_code, 'artwork_url' => $image];
        } catch (Throwable) {
            return null; // Quietly skip incomplete or no-longer-verified announcements.
        }
    }

    private function category(Event $event, string $sourceKey): ?string
    {
        $title = mb_strtolower($event->title);
        if (preg_match('/\b(politic\w*|election\w*|parliament|president|government|banking|corporate|summit|business conference|finance|investment|property expo|trade expo|medical|health seminar)\b/u', $title)) return null;
        if (preg_match('/\b(fashion|runway|couture|fashion week)\b/u', $title)) return 'fashion';
        if (in_array($sourceKey, config('event_previews.priority_sources', []), true)) return 'music';
        $classified = config('event_previews.classified_sources.'.$sourceKey);
        if (in_array($classified, ['music', 'fashion', 'entertainment'], true)) return $classified;
        if (Schema::hasTable('event_category') && Schema::hasTable('categories')) {
            $slugs = $event->categories()->pluck('slug')->all();
            if (array_intersect($slugs, ['fashion', 'runway'])) return 'fashion';
            if (array_intersect($slugs, ['music', 'concerts', 'live-music', 'jazz'])) return 'music';
            if (array_intersect($slugs, ['comedy', 'film', 'theatre'])) return 'entertainment';
        }
        if (preg_match('/\b(concert|music|jazz|orchestra|symphony|album launch|listening party|hip.hop|afrobeats|amapiano|dancehall|rapperholic|bhim festival)\b/u', $title)) return 'music';
        if (preg_match('/\b(comedy show|stand.up comedy|film screening|cinema|theatre|theater)\b/u', $title)) return 'entertainment';

        return null;
    }

    private function render(array $facts): array
    {
        $start = CarbonImmutable::parse($facts['start_date'])->setTimezone($facts['timezone']);
        $end = CarbonImmutable::parse($facts['end_date'])->setTimezone($facts['timezone']);
        $date = $start->format('l, j F Y');
        if ($facts['time_to_be_confirmed'] && $end->toDateString() !== $start->toDateString()) $date .= ' to '.$end->format('l, j F Y');
        $place = $facts['venue_name'];
        if (! str_ends_with(mb_strtolower(trim($place)), mb_strtolower($facts['city']))) $place .= ', '.$facts['city'];
        $topic = $facts['category'] === 'music' ? 'Music event preview' : ($facts['category'] === 'fashion' ? 'Fashion event preview' : 'Entertainment event preview');
        $title = Str::limit($facts['title'].': date, venue and event details', 250, '');
        $description = $topic.': '.$facts['title'].' is scheduled for '.$date.' at '.$place.'.';
        $paragraphs = [$facts['title'].' is listed in the official announcement for '.$date.' at '.$place.', '.$facts['country_name'].'.'];
        $paragraphs[] = $facts['time_to_be_confirmed'] ? 'The start time is still to be confirmed. Check the official announcement before travelling.'
            : 'The announced start time is '.$start->format('H:i').' ('.$facts['timezone'].').';
        if (! $facts['end_time_to_be_confirmed']) $paragraphs[] = 'The announced finish is '.$end->format('l, j F Y').' at '.$end->format('H:i').' ('.$facts['timezone'].').';
        $paragraphs[] = $facts['ticket_url'] ? 'An official ticket link is provided below. Check that page for current availability, prices and booking conditions before making plans.'
            : 'For booking information and any ticketing updates, check the official event announcement linked below.';
        if ($facts['ussd']) $paragraphs[] = 'The published USSD booking code is '.$facts['ussd'].'.';
        $paragraphs[] = 'This preview brings together the verified date, venue and booking information. Our event listing links back to the announcement and shows the confirmed details in one place. Check the organiser’s latest information for changes.';

        return ['title' => $title, 'slug' => 'event-preview-'.$facts['event_id'].'-'.Str::limit(Str::slug($facts['title']), 130, ''),
            'type' => 'news', 'category' => $facts['category'], 'description' => $description, 'content' => implode("\n\n", $paragraphs),
            'image_path' => $facts['artwork_url'], 'source_name' => '9YT !TRYBE event previews', 'source_url' => $facts['event_url'], 'author' => '9YT !TRYBE',
            'meta_title' => Str::limit($facts['title'].' preview | '.$facts['city'], 65, ''), 'meta_description' => Str::limit($description, 155, ''),
            'country_code' => $facts['country_code'], 'city' => $facts['city']];
    }

    private function renderHash(Article $article): string
    {
        return $this->hash(array_map(fn ($field) => $article->getAttribute($field), array_combine(self::RENDER_FIELDS, self::RENDER_FIELDS)));
    }

    private function hash(array $facts): string
    {
        return hash('sha256', json_encode($facts, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }
}
