<?php

namespace App\Services\News;

use App\Http\Controllers\Public\PlacesDirectoryController;
use App\Models\Article;
use App\Services\SEO\NewsIndexability;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/** A small original newsroom digest of newly verified announcements, never copied source prose. */
final class OriginalEventGuidePublisher
{
    public function run(): array
    {
        $lock = Cache::lock('news:original-event-guide', 60);
        if (! $lock->get()) return ['status' => 'busy'];
        try {
            $today = now('Africa/Accra')->startOfDay()->setTimezone('UTC');
            $tomorrow = $today->copy()->addDay();
            if (Article::where('type', 'news')->where('category', 'event-guide')
                ->where('published_at', '>=', $today)->where('published_at', '<', $tomorrow)->count() >= 2) {
                return ['status' => 'daily-limit'];
            }

            $previews = Article::where('type', 'news')->where('event_preview_status', 'published')
                ->whereNotNull('source_event_id')->where('is_published', true)
                ->where('published_at', '>=', $today)->where('published_at', '<=', now())
                ->with('sourceEvent.sourceRecord.source')->orderBy('published_at')->limit(250)->get()
                ->filter(fn (Article $preview) => $this->currentVerified($preview));
            $groups = $previews->groupBy(fn (Article $p) => strtoupper((string) $p->country_code).'|'.mb_strtolower(trim((string) $p->city)))
                ->filter(fn ($items) => $items->unique('source_event_id')->count() >= 3)
                ->sortBy(fn ($items, $key) => [! str_starts_with($key, 'GH|'), -$items->count(), $key]);

            foreach ($groups as $items) {
                $items = $items->unique('source_event_id')->sortBy(fn ($p) => $p->sourceEvent->start_date)->take(5)->values();
                $first = $items->first();
                $city = trim((string) $first->city);
                $country = strtoupper((string) $first->country_code);
                $fingerprint = hash('sha256', json_encode($items->map(fn ($p) => [$p->source_event_id, $p->source_facts_hash])->all(), JSON_THROW_ON_ERROR));
                $latest = Article::where('type', 'news')->where('category', 'event-guide')->where('country_code', $country)
                    ->where('city', $city)->orderByDesc('published_at')->first();
                if ($latest && $latest->source_facts_hash === $fingerprint) continue;

                $date = now('Africa/Accra')->format('j F Y');
                $title = "New entertainment event dates in {$city} — {$date}";
                $slug = Str::slug($title);
                if (Article::where('slug', $slug)->exists()) continue;
                $content = $this->content($items, $city, $date);
                $article = new Article([
                    'title' => $title, 'slug' => $slug, 'type' => 'news', 'category' => 'event-guide',
                    'description' => $items->count()." newly verified entertainment announcements in {$city}: compare dates, venues and official booking links.",
                    'content' => $content, 'image_path' => null, 'source_name' => '9YT !TRYBE event desk',
                    'source_url' => config('app.url').'/news/'.$slug, 'author' => '9YT !TRYBE',
                    'meta_title' => Str::limit("New {$city} entertainment events | 9YT !TRYBE", 65, ''),
                    'meta_description' => Str::limit($items->count()." verified new event announcements in {$city}, with dates, venues and official links.", 155, ''),
                    'country_code' => $country, 'city' => $city, 'source_facts_hash' => $fingerprint,
                ]);
                if (! app(NewsIndexability::class)->indexable($article)) continue;
                $article->is_published = true;
                $article->published_at = now();
                $article->save();

                return ['status' => 'created', 'slug' => $slug, 'events' => $items->count(), 'city' => $city];
            }

            return ['status' => 'no-new-qualified-guide'];
        } finally {
            $lock->release();
        }
    }

    private function currentVerified(Article $preview): bool
    {
        $event = $preview->sourceEvent;
        $record = $event?->sourceRecord;
        $facts = $preview->source_event_facts;
        if (! $event || ! $record || ! $record->source?->canAutoPublish() || $record->review_status !== 'imported'
            || $event->status !== 'approved' || ! $event->start_date || $event->start_date->lt(now())
            || ! is_array($facts) || $preview->source_facts_hash === null) return false;

        return (int) ($facts['event_id'] ?? 0) === (int) $event->id
            && ($facts['title'] ?? null) === $event->title
            && ($facts['city'] ?? null) === $event->city
            && ($facts['country_code'] ?? null) === $event->country_code
            && ($facts['event_url'] ?? null) === $event->public_url
            && CarbonImmutable::parse($facts['start_date'] ?? '1970-01-01')->equalTo($event->start_date);
    }

    private function content($items, string $city, string $published): string
    {
        $dates = $items->map(fn ($p) => CarbonImmutable::parse($p->source_event_facts['start_date'])->setTimezone($p->source_event_facts['timezone'])->format('j F Y'));
        $venues = $items->pluck('source_event_facts.venue_name')->filter()->unique()->values();
        $first = $dates->first(); $last = $dates->last();
        $range = $first === $last ? $first : $first.' to '.$last;
        $intro = "As of {$published}, {$items->count()} newly added official entertainment announcements in {$city} cover event dates from {$range}. The selected listings name {$venues->count()} distinct venues. This guide compares their announced dates and locations so you can plan a night out without confusing an event announcement with a confirmed ticket purchase. Dates, times and booking availability can change; check the linked official announcement before travelling.";
        $entries = $items->values()->map(function (Article $preview, int $index) {
            $facts = $preview->source_event_facts;
            $start = CarbonImmutable::parse($facts['start_date'])->setTimezone($facts['timezone']);
            $when = $start->format('l, j F Y').($facts['time_to_be_confirmed'] ? '; time to be confirmed' : ' at '.$start->format('g:i A T'));
            return ($index + 1).'. '.$facts['title']."\nWhen: {$when}\nWhere: ".$facts['venue_name'].', '.$facts['city']
                ."\nOfficial announcement: ".$facts['source_url']
                ."\n9YT !TRYBE event details: ".$facts['event_url']
                .(! empty($facts['ticket_url']) ? "\nOfficial ticket link: ".$facts['ticket_url'] : '');
        })->implode("\n\n");
        $places = collect(PlacesDirectoryController::AREAS)->search(fn ($label) => mb_strtolower($label) === mb_strtolower($city));
        $placeLine = $places !== false ? "\n\nFor restaurants, nightlife and stays near {$city}, explore ".config('app.url').'/places/'.$places.'.' : '';

        return "{$intro}\n\nNewly announced events\n\n{$entries}{$placeLine}\n\nThe earliest event in this selection is dated {$first}; the latest is dated {$last}. These are announcements from official event sources, not reviews of the performances. Open each event page for the current entry details and use its official link to confirm pricing, availability and any changes. Browse the live calendar at ".config('app.url').'/events for further dates.';
    }
}
