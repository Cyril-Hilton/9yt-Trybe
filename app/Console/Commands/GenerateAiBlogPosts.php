<?php

namespace App\Console\Commands;

use App\Models\Article;
use App\Models\Event;
use App\Services\Blog\AiBlogService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class GenerateAiBlogPosts extends Command
{
    protected $signature = 'ai:generate-blog-posts
        {--count=}
        {--auto-publish}
        {--type=}
        {--only-if-new-events : Generate a roundup only when events were approved since the latest roundup}';

    protected $description = 'Generate blog posts using AI (how-to and whats-on).';

    public function handle(AiBlogService $blog): int
    {
        $count = (int) ($this->option('count') ?: config('services.ai.blog.daily_count', 2));
        $autoPublish = (bool) $this->option('auto-publish');
        if (!$autoPublish) {
            $autoPublish = filter_var(config('services.ai.blog.auto_publish', false), FILTER_VALIDATE_BOOLEAN);
        }

        $typeOption = trim((string) $this->option('type'));
        $types = $typeOption !== '' ? [strtolower($typeOption)] : $this->buildTypes($count);
        $onlyIfNewEvents = (bool) $this->option('only-if-new-events');

        $created = 0;
        foreach ($types as $type) {
            $result = $type === 'whats-on'
                ? $this->createWhatsOn($blog, $autoPublish, $onlyIfNewEvents)
                : $this->createHowTo($blog, $autoPublish);

            if ($result) {
                $created++;
                $this->info("Created: {$result}");
            }
        }

        $this->info("AI blog generation complete. New posts: {$created}");

        return Command::SUCCESS;
    }

    private function buildTypes(int $count): array
    {
        $types = [];
        if ($count >= 1) {
            $types[] = 'how-to';
        }
        if ($count >= 2) {
            $types[] = 'whats-on';
        }
        while (count($types) < $count) {
            $types[] = count($types) % 2 === 0 ? 'how-to' : 'whats-on';
        }

        return $types;
    }

    private function createHowTo(AiBlogService $blog, bool $autoPublish): ?string
    {
        $topics = $this->getHowToTopics();
        if (empty($topics)) {
            return null;
        }

        $topicIndex = (int) Cache::get('ai:blog:how_to_index', 0);
        $topic = $topics[$topicIndex % count($topics)];
        // Deployments can clear cache; select an unpublished guide using durable records.
        foreach (array_merge(array_slice($topics, $topicIndex % count($topics)), array_slice($topics, 0, $topicIndex % count($topics))) as $candidate) {
            $guide = app(\App\Services\Blog\EditorialGuideLibrary::class)->generate($candidate);
            if ($guide && !Article::where('type', 'blog')->where(function ($query) use ($guide, $candidate) { $query->where('title', $guide['title'])->orWhere('source_url', config('app.url').'/blog#topic-'.sha1($candidate)); })->exists()) {
                $topic = $candidate;
                break;
            }
        }
        Cache::put('ai:blog:how_to_index', $topicIndex + 1, now()->addDays(30));

        $context = [
            'features' => [
                'Ticket sales with paystack checkout',
                'Bulk SMS campaigns',
                'Polls and voting',
                'Surveys and feedback',
                'Event analytics and attendee management',
            ],
        ];

        $data = $blog->generateHowTo($topic, $context)
            ?: app(\App\Services\Blog\EditorialGuideLibrary::class)->generate($topic);
        if (!$data) {
            return null;
        }

        $data['source_url'] = config('app.url').'/blog#topic-'.sha1($topic);
        return $this->storeArticle($data, $autoPublish, 'blog');
    }

    private function createWhatsOn(AiBlogService $blog, bool $autoPublish, bool $onlyIfNewEvents = false): ?string
    {
        $newestEvent = $onlyIfNewEvents ? $this->newestEventSinceLastRoundup() : null;
        if ($onlyIfNewEvents && !$newestEvent) {
            return null;
        }

        $region = $newestEvent?->region ?: $this->getWhatsOnRegion();
        $events = $this->getUpcomingEventsForRegion($region, $newestEvent);

        // A single event is a listing, not a useful regional guide. Never
        // pad one region's roundup with unrelated events from another place.
        if (count($events) < 3) {
            return null;
        }

        // The calendar roundup is assembled from approved records so its
        // dates, venues and links cannot be invented by a language model.
        $data = $this->buildWhatsOnFallback($region, $events);
        if (!$data) {
            return null;
        }

        return $this->storeArticle($data, $autoPublish, 'blog');
    }

    private function storeArticle(array $data, bool $autoPublish, string $type): ?string
    {
        $title = $data['title'] ?? null;
        if (!$title) {
            return null;
        }

        $slugBase = Str::slug($title);
        if ($slugBase === '') {
            return null;
        }

        $slug = $slugBase;
        $count = Article::where('slug', 'like', $slugBase . '%')->count();
        if ($count > 0) {
            $slug = $slugBase . '-' . ($count + 1);
        }

        $recentExists = Article::where('type', $type)
            ->where('title', $title)
            ->first();

        if ($recentExists) {
            if ($recentExists->content === ($data['content'] ?? '') && $recentExists->description === ($data['summary'] ?? '') && $recentExists->is_published === $autoPublish) {
                return null;
            }
            $recentExists->update([
                'description' => $data['summary'] ?? '',
                'content' => $data['content'] ?? '',
                'meta_title' => $data['meta_title'] ?? null,
                'meta_description' => $data['meta_description'] ?? null,
                'is_published' => $autoPublish || $recentExists->is_published,
                'published_at' => $recentExists->published_at ?: ($autoPublish ? now() : null),
            ]);

            return $recentExists->title . ' (updated)';
        }

        $article = Article::create([
            'title' => $title,
            'slug' => $slug,
            'type' => $type,
            'category' => $data['category'] ?? null,
            'description' => $data['summary'] ?? '',
            'content' => $data['content'] ?? '',
            'image_path' => null,
            'source_name' => '9yt !Trybe Blog',
            'source_url' => $data['source_url'] ?? config('app.url') . '/blog',
            'author' => $data['author'] ?? 'AI',
            'meta_title' => $data['meta_title'] ?? null,
            'meta_description' => $data['meta_description'] ?? null,
            'is_published' => $autoPublish,
            'published_at' => $autoPublish ? now() : null,
        ]);

        return $article->title;
    }

    private function getHowToTopics(): array
    {
        $topics = config('services.ai.blog.how_to_topics', []);

        return array_values(array_filter($topics, fn ($item) => is_string($item) && trim($item) !== ''));
    }

    private function getWhatsOnRegion(): string
    {
        $regions = config('services.ai.blog.whats_on_regions', []);
        $regions = array_values(array_filter($regions, fn ($item) => is_string($item) && trim($item) !== ''));

        if (empty($regions)) {
            return '';
        }

        $index = (int) Cache::get('ai:blog:whats_on_region_index', 0);
        $region = $regions[$index % count($regions)];
        Cache::put('ai:blog:whats_on_region_index', $index + 1, now()->addDays(30));

        return $region;
    }

    private function getUpcomingEventsForRegion(string $region, ?Event $featuredEvent = null): array
    {
        if ($region === '') {
            return [];
        }

        $events = Event::approved()
            ->where('slug', 'not like', 'ui-preview-%')
            ->upcoming()
            ->where('start_date', '>=', now())
            ->where('region', $region)
            ->orderBy('start_date')
            ->limit(6)
            ->get();

        if ($featuredEvent && $featuredEvent->start_date?->gte(now()) && !$events->contains('id', $featuredEvent->id)) {
            $events->prepend($featuredEvent);
            $events = $events->take(6);
        }

        return $events
            ->map(function ($event) {
                return [
                    'title' => $event->title,
                    'date' => $event->start_date?->setTimezone($event->timezone ?: 'UTC')->format('M d, Y'),
                    'time' => $event->time_to_be_confirmed ? null : $event->start_date?->setTimezone($event->timezone ?: 'UTC')->format('g:i A T'),
                    'month' => $event->start_date?->setTimezone($event->timezone ?: 'UTC')->format('F Y'),
                    'venue' => $event->venue_name ?? ($event->location_type === 'online' ? 'Online' : ''),
                    'address' => $event->venue_address,
                    'city' => $event->city,
                    'summary' => Str::limit(trim(strip_tags($event->summary ?: $event->overview ?: '')), 180, ''),
                    'url' => $event->public_url,
                ];
            })
            ->toArray();
    }

    private function newestEventSinceLastRoundup(): ?Event
    {
        $latestRoundup = Article::where('type', 'blog')
            ->where('category', 'whats-on')
            ->where('is_published', true)
            ->latest('published_at')
            ->first();

        $query = Event::approved()
            ->where('slug', 'not like', 'ui-preview-%')
            ->upcoming()
            ->where('start_date', '>=', now())
            ->orderByDesc('approved_at')
            ->orderByDesc('updated_at');

        if ($latestRoundup) {
            $since = $latestRoundup->published_at ?: $latestRoundup->created_at;
            $query->where(function ($builder) use ($since) {
                $builder->where('approved_at', '>', $since)
                    ->orWhere('updated_at', '>', $since);
            });
        }

        // One newly approved event in a sparse region must not block a useful
        // roundup in another region. Bound both the candidate scan and the
        // number of distinct region checks for the hourly job.
        $regions = [];
        foreach ($query->limit(60)->get() as $event) {
            $region = trim((string) $event->region);
            if ($region === '' || isset($regions[$region])) {
                continue;
            }
            $regions[$region] = true;
            if (Event::approved()->where('slug', 'not like', 'ui-preview-%')
                ->upcoming()->where('start_date', '>=', now())
                ->where('region', $region)->limit(3)->count() >= 3) {
                return $event;
            }
            if (count($regions) >= 20) {
                break;
            }
        }

        return null;
    }

    private function buildWhatsOnFallback(string $region, array $events): array
    {
        $months = collect($events)->pluck('month')->filter()->unique()->values();
        $timeframe = $months->count() === 1 ? $months->first() : 'Upcoming Dates';
        $title = "Upcoming Events in {$region}: {$timeframe}";

        $items = collect($events);
        $dates = $items->pluck('date')->filter()->unique()->values();
        $cities = $items->pluck('city')->filter()->unique()->values();
        $venues = $items->pluck('venue')->filter()->unique()->values();
        $dateRange = $dates->count() > 1 ? $dates->first().' to '.$dates->last() : ($dates->first() ?: 'the announced dates');
        $where = $cities->count() === 1 ? ' in '.$cities->first()
            : ($cities->isNotEmpty() ? ' across '.implode(', ', $cities->take(3)->all()) : ' in '.$region);
        $venueLine = $venues->isNotEmpty() ? ' Announced venues include '.implode(', ', $venues->take(3)->all()).'.' : '';
        $lines = $items->values()->map(function ($event, $index) {
            $place = array_filter([$event['venue'] ?? null, $event['address'] ?? null, $event['city'] ?? null]);
            return ($index + 1).'. '.($event['title'] ?? 'Upcoming event').' — '.($event['date'] ?? 'date to be confirmed')
                . (!empty($event['time']) ? ' at '.$event['time'] : '; start time to be confirmed')
                . ($place ? "\nWhere: ".implode(', ', $place) : '')
                . (!empty($event['summary']) ? "\nWhat is announced: ".$event['summary'] : '')
                . (!empty($event['url']) ? "\nEvent details and booking: ".$event['url'] : '');
        })->implode("\n\n");

        $placeSlugs = ['accra'=>'accra', 'north legon'=>'north-legon', 'haatso'=>'haatso',
            'kumasi'=>'kumasi', 'takoradi'=>'takoradi', 'cape coast'=>'cape-coast'];
        $placeLinks = $cities->map(fn ($city) => $placeSlugs[mb_strtolower(trim($city))] ?? null)
            ->filter()->unique()->take(2)->map(fn ($slug) => config('app.url').'/places/'.$slug)->values();
        $placeLine = $placeLinks->isNotEmpty()
            ? "\n\nExplore nearby restaurants, nightlife and stays in the places directory: ".$placeLinks->implode(' ') : '';

        $summary = 'Explore '.count($events)." announced events in {$region} from {$dateRange}, with venue details and links to each event.";

        return [
            'title' => $title,
            'summary' => $summary,
            'content' => count($events)." announced events{$where} run from {$dateRange}.{$venueLine} The entries below use each event’s published date, location and description; open its detail page before travelling because announcements can change.\n\nDates and venues\n\n{$lines}{$placeLine}\n\nFor newer announcements, browse the live events calendar: ".config('app.url').'/events',
            'meta_title' => Str::limit("Upcoming Events in {$region} | 9yt !Trybe", 60, ''),
            'meta_description' => Str::limit($summary, 155, ''),
            'category' => 'whats-on',
        ];
    }
}
