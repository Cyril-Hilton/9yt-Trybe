<?php

namespace App\Http\Controllers\Public;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Event;
use App\Models\EventAttendee;
use App\Models\EventLike;
use App\Models\EventOrder;
use App\Models\EventView;
use App\Models\OrganizationFollower;
use App\Services\Discovery\EventLocationFilter;
use App\Services\Discovery\WorldLocationCatalog;
use App\Services\News\NewsService;
use App\Services\SEO\AiLandingService;
use App\Services\SEO\AiTranslationService;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class EventController extends Controller
{
    public function home(Request $request, NewsService $newsService)
    {
        $eventLocation = app(EventLocationFilter::class)->resolve($request);
        $cacheKey = 'home:events:v5:'.md5(json_encode([
            'region' => $request->input('region'),
            'filter' => $request->input('filter'),
            'price_filter' => $request->input('price_filter'),
            'location_context' => $eventLocation['cache_key'],
            'revision' => Cache::get('public:events:revision', '0'),
        ]));

        $eventData = Cache::remember($cacheKey, now()->addMinutes(5), function () use ($request) {
            $query = Event::approved()->with(['company', 'tickets', 'categories']);
            app(EventLocationFilter::class)->apply($query, $request);

            $this->applyDiscoveryDateFilter($query, $request);
            $this->applyPriceFilter($query, $request);

            // Get upcoming events ordered by date - with eager loading
            $query->upcoming();

            // Future starts lead discovery. A multi-day event that began last
            // week may still be active, but its old start date must not push
            // today's announcements off the first page.
            return ['total' => (clone $query)->count(), 'events' => $query
                ->orderByRaw('CASE WHEN start_date >= ? THEN 0 ELSE 1 END', [now()->toDateTimeString()])
                ->orderBy('start_date', 'asc')->limit(30)->get()];
        });
        $events = $eventData['events'];
        $eventTotal = (int) $eventData['total'];
        $fallbackEvents = collect();
        if ($eventTotal === 0 && ! empty($eventLocation['city']) && ! empty($eventLocation['country'])) {
            $fallbackKey = 'home:country-fallback:v1:'.md5(json_encode([
                $eventLocation['country'], $request->input('filter'), $request->input('price_filter'),
                Cache::get('public:events:revision', '0'),
            ]));
            $fallbackEvents = Cache::remember($fallbackKey, now()->addMinutes(5), function () use ($eventLocation, $request) {
                $query = Event::approved()->with(['company', 'tickets', 'categories'])
                    ->where('country_code', $eventLocation['country']);
                $this->applyDiscoveryDateFilter($query, $request);
                $this->applyPriceFilter($query, $request);
                return $query->upcoming()
                    ->orderByRaw('CASE WHEN start_date >= ? THEN 0 ELSE 1 END', [now()->toDateTimeString()])
                    ->orderBy('start_date', 'asc')->limit(6)->get();
            });
        }
        $browseSelection = match ($eventLocation['scope']) {
            'world' => ['scope' => 'world'],
            'gps' => ['scope' => 'gps', 'lat' => $eventLocation['lat'], 'lon' => $eventLocation['lon'], 'radius' => $eventLocation['radius'], 'location_source' => $eventLocation['coordinate_source']],
            default => array_intersect_key($eventLocation, array_flip(['country', 'region', 'city', 'location'])),
        };
        if ($request->filled('filter')) {
            $browseSelection['filter'] = $request->input('filter');
        }
        if (in_array($request->input('price_filter'), ['free', 'paid'], true)) {
            $browseSelection['price_filter'] = $request->input('price_filter');
        }
        $eventsBrowseUrl = route('events.index', array_filter($browseSelection, fn ($value) => $value !== null && $value !== ''));

        $eventAreas = $this->areaOptions($eventLocation['country'], $eventLocation['region']);
        $regions = $eventAreas['regions'];

        // Never block the homepage on third-party news or AI providers.
        // The scheduler refreshes these caches in the background.
        $newsLocation = $eventLocation['scope'] === 'world' ? '' : ($eventLocation['city'] ?: ($eventLocation['country'] ?? ''));
        $newsArticles = $newsService->getLandingArticles('for-you', $newsLocation);
        $newsDigest = null;

        return view('welcome', compact('events', 'eventTotal', 'fallbackEvents', 'eventsBrowseUrl', 'regions', 'newsArticles', 'newsDigest', 'eventLocation', 'eventAreas'));
    }

    public function index(Request $request)
    {
        $query = Event::approved()->with('company');
        app(EventLocationFilter::class)->apply($query, $request);
        $this->applyDiscoveryDateFilter($query, $request);
        $category = null;
        $invalidCategory = false;

        // Search by keyword
        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('title', 'like', "%{$search}%")
                    ->orWhere('summary', 'like', "%{$search}%")
                    ->orWhere('venue_name', 'like', "%{$search}%")
                    ->orWhere('venue_address', 'like', "%{$search}%")
                    ->orWhere('city', 'like', "%{$search}%")
                    ->orWhere('region', 'like', "%{$search}%");
            });
        }

        // Filter by location
        if ($request->filled('location')) {
            $location = $request->input('location');
            $query->where(function ($q) use ($location) {
                $q->where('venue_address', 'like', "%{$location}%")
                    ->orWhere('venue_name', 'like', "%{$location}%")
                    ->orWhere('city', 'like', "%{$location}%")
                    ->orWhere('region', 'like', "%{$location}%");
            });
        }

        // Filter by date
        if ($request->filled('date')) {
            $date = $request->input('date');
            $query->whereDate('start_date', $date);
        }

        // Filter by location type
        if ($request->filled('location_type')) {
            $query->where('location_type', $request->input('location_type'));
        }

        $this->applyPriceFilter($query, $request);

        // Filter by category (Eventbrite-style)
        if ($request->filled('category')) {
            $categorySlug = $request->input('category');
            $category = Category::active()->where('slug', $categorySlug)->first();

            if ($category) {
                $query->inCategory($category->slug);
            } else {
                abort(404);
            }
        }

        // Sorting
        $sort = $request->input('sort', 'date');
        switch ($sort) {
            case 'popular':
                $query->trending();
                break;
            case 'date':
            default:
                $query->upcoming()
                    ->orderByRaw('CASE WHEN start_date >= ? THEN 0 ELSE 1 END', [now()->toDateTimeString()])
                    ->orderBy('start_date', 'asc');
                break;
        }

        $events = $invalidCategory ? collect() : $query->paginate(12);

        // Get trending events for sidebar
        $trendingQuery = Event::approved()
            ->with('company')
            ->trending();
        app(EventLocationFilter::class)->apply($trendingQuery, $request);
        $trendingEvents = $trendingQuery->limit(5)->get();

        // Get upcoming events grouped by month for calendar
        $datesQuery = Event::approved()->upcoming()->whereDate('start_date', '>=', now()->toDateString());
        app(EventLocationFilter::class)->apply($datesQuery, $request);
        $upcomingEventDates = $datesQuery
            ->get(['start_date', 'timezone'])
            ->groupBy(fn ($event) => $event->start_date->copy()->setTimezone($event->timezone ?: 'UTC')->format('Y-m-d'))
            ->map(fn ($events) => $events->count());

        // Get all event categories for filter
        $categories = Category::active()->get();

        $categoryIntro = null;
        $categoryMeta = null;
        if ($category && ! $invalidCategory) {
            $landing = app(AiLandingService::class)
                ->generateCategoryLanding($category->name, $events->pluck('title')->take(8)->all());

            $fallbackTitle = $category->meta_title ?: ($category->name.' Events | 9yt !Trybe');
            $fallbackDescription = $category->meta_description
                ?: 'Browse upcoming '.$category->name.' events, tickets, and experiences on 9yt !Trybe.';

            $categoryMeta = [
                'headline' => $landing['headline'] ?? ($category->name.' Events'),
                'intro' => $landing['intro'] ?? '',
                'meta_title' => $landing['meta_title'] ?? $fallbackTitle,
                'meta_description' => $landing['meta_description'] ?? $fallbackDescription,
            ];

            $translator = app(AiTranslationService::class);
            $lang = $translator->resolveLanguage($request->query('lang'));
            if ($lang !== 'en') {
                $translated = $translator->translateMeta(
                    $categoryMeta['meta_title'],
                    $categoryMeta['meta_description'],
                    $lang
                );
                $categoryMeta['meta_title'] = $translated['meta_title'];
                $categoryMeta['meta_description'] = $translated['meta_description'];
                $categoryMeta['intro'] = $translator->translateText($categoryMeta['intro'], $lang);
                $categoryMeta['headline'] = $translator->translateText($categoryMeta['headline'], $lang);
            }

            $categoryIntro = $categoryMeta['intro'];
        }

        $eventLocation = app(EventLocationFilter::class)->resolve($request);

        return view('public.events.index', compact(
            'events',
            'eventLocation',
            'trendingEvents',
            'upcomingEventDates',
            'categories',
            'category',
            'invalidCategory',
            'categoryIntro',
            'categoryMeta'
        ));
    }

    public function category(Request $request, string $slug)
    {
        $request->merge(['category' => $slug]);

        return $this->index($request);
    }

    public function show(Request $request, string $slug)
    {
        $event = Event::where('slug', $slug)
            ->approved()
            ->with(['company', 'tickets.section', 'images', 'videos', 'faqs'])
            ->firstOrFail();

        // Track view
        $this->trackView($event);

        // Check if user has liked this event
        $userLiked = false;
        if (Auth::check()) {
            $userLiked = EventLike::where('event_id', $event->id)
                ->where('user_id', Auth::id())
                ->exists();
        }

        // Check if user follows this organization
        $userFollowing = false;
        if (Auth::check()) {
            $userFollowing = OrganizationFollower::where('company_id', $event->company_id)
                ->where('user_id', Auth::id())
                ->exists();
        }

        // SOCIAL PROOF DATA (Conversion Booster - increases conversions by 15-30%)

        // Total attendees/tickets sold
        $totalAttendees = EventAttendee::where('event_id', $event->id)
            ->where('status', '!=', 'cancelled')
            ->count();

        // Calculate total tickets remaining across all ticket types
        $ticketsRemaining = 0;
        $lowestRemainingTicket = null;
        foreach ($event->tickets as $ticket) {
            if ($ticket->quantity !== null) {
                $remaining = $ticket->quantity - $ticket->sold;
                $ticketsRemaining += $remaining;

                // Track lowest remaining for scarcity messaging
                if ($remaining > 0 && ($lowestRemainingTicket === null || $remaining < $lowestRemainingTicket)) {
                    $lowestRemainingTicket = $remaining;
                }
            }
        }

        // Recent purchase activity (last 24 hours)
        $recentPurchases = EventOrder::where('event_id', $event->id)
            ->where('payment_status', 'completed')
            ->where('created_at', '>=', now()->subHours(24))
            ->count();

        // Popularity indicators
        $isPopular = $totalAttendees > 50 || $recentPurchases > 10;
        $isTrending = $recentPurchases > 5;
        $isAlmostSoldOut = $lowestRemainingTicket !== null && $lowestRemainingTicket <= 10;

        // Get related events from same organizer
        $relatedQuery = Event::approved()
            ->where('company_id', $event->company_id)
            ->where('id', '!=', $event->id)
            ->upcoming();
        app(EventLocationFilter::class)->applyContext($relatedQuery, app(EventLocationFilter::class)->forEvent($event));
        $relatedEvents = $relatedQuery->limit(3)->get();

        $metaOverrides = null;
        $translator = app(AiTranslationService::class);
        $lang = $translator->resolveLanguage($request->query('lang'));
        if ($lang !== 'en') {
            $baseTitle = $event->meta_title ?: ($event->title.' - Book Tickets');
            $baseDescription = $event->meta_description ?: Str::limit(strip_tags($event->summary ?? $event->overview ?? ('Book tickets for '.$event->title)), 155);
            $metaOverrides = $translator->translateMeta($baseTitle, $baseDescription, $lang);
        }

        return view('public.events.show', compact(
            'event',
            'userLiked',
            'userFollowing',
            'relatedEvents',
            'totalAttendees',
            'ticketsRemaining',
            'lowestRemainingTicket',
            'recentPurchases',
            'isPopular',
            'isTrending',
            'isAlmostSoldOut',
            'metaOverrides'
        ));
    }

    public function like(Request $request, string $slug)
    {
        $event = Event::where('slug', $slug)->approved()->firstOrFail();

        $userId = Auth::id();
        $sessionId = session()->getId();

        $existingLike = EventLike::where('event_id', $event->id)
            ->where(function ($q) use ($userId, $sessionId) {
                if ($userId) {
                    $q->where('user_id', $userId);
                } else {
                    $q->where('session_id', $sessionId);
                }
            })
            ->first();

        if ($existingLike) {
            // Unlike
            $existingLike->delete();
            $event->decrementLikes();
            $liked = false;
        } else {
            // Like
            EventLike::create([
                'event_id' => $event->id,
                'user_id' => $userId,
                'session_id' => $userId ? null : $sessionId,
            ]);
            $event->incrementLikes();
            $liked = true;
        }

        if ($request->wantsJson()) {
            return response()->json([
                'liked' => $liked,
                'likes_count' => $event->fresh()->likes_count,
            ]);
        }

        return back();
    }

    public function followOrganization(Request $request, Event $event)
    {
        if (! Auth::check()) {
            return redirect()->route('organization.login')
                ->with('error', 'Please login to follow organizations.');
        }

        $userId = Auth::id();
        $email = Auth::user()->email;

        $existing = OrganizationFollower::where('company_id', $event->company_id)
            ->where('user_id', $userId)
            ->first();

        if ($existing) {
            // Unfollow
            $existing->delete();
            $following = false;
            $message = 'Unfollowed '.$event->company->name;
        } else {
            // Follow
            OrganizationFollower::create([
                'company_id' => $event->company_id,
                'user_id' => $userId,
                'email' => $email,
                'email_notifications' => true,
            ]);
            $following = true;
            $message = 'Now following '.$event->company->name;
        }

        if ($request->wantsJson()) {
            return response()->json([
                'following' => $following,
                'message' => $message,
            ]);
        }

        return back()->with('success', $message);
    }

    protected function trackView(Event $event)
    {
        $userId = Auth::id();
        $sessionId = session()->getId();
        $ipAddress = request()->ip();
        $userAgent = request()->userAgent();

        // Don't track multiple views from same user/session within 1 hour
        $recentView = EventView::where('event_id', $event->id)
            ->where(function ($q) use ($userId, $sessionId) {
                if ($userId) {
                    $q->where('user_id', $userId);
                } else {
                    $q->where('session_id', $sessionId);
                }
            })
            ->where('created_at', '>', now()->subHour())
            ->exists();

        if (! $recentView) {
            EventView::create([
                'event_id' => $event->id,
                'user_id' => $userId,
                'session_id' => $sessionId,
                'ip_address' => $ipAddress,
                'user_agent' => $userAgent,
            ]);

            $event->incrementViews();
        }
    }

    public function calendar(Request $request)
    {
        $request->validate(['year' => 'nullable|integer|min:1970|max:2100', 'month' => 'nullable|integer|min:1|max:12']);

        // Get year and month from request or default to current
        $year = (int) $request->input('year', now()->year);
        $month = (int) $request->input('month', now()->month);

        // Create date object for the selected month
        $date = now()->startOfMonth()->setYear($year)->setMonth($month);

        // Get all approved events for the selected month
        $calendarQuery = Event::approved();
        app(EventLocationFilter::class)->apply($calendarQuery, $request);
        $events = $calendarQuery
            ->with('company')
            ->whereBetween('start_date', [
                $date->copy()->startOfMonth()->subDay(),
                $date->copy()->endOfMonth()->addDay(),
            ])
            ->orderBy('start_date')
            ->get()
            ->filter(fn ($event) => $event->start_date->copy()->setTimezone($event->timezone ?: 'UTC')->format('Y-m') === $date->format('Y-m')
                && ($date->format('Y-m') < now()->format('Y-m') || $event->start_date->copy()->setTimezone($event->timezone ?: 'UTC')->toDateString() >= now($event->timezone ?: 'UTC')->toDateString()))
            ->groupBy(function ($event) {
                return $event->start_date->copy()->setTimezone($event->timezone ?: 'UTC')->format('Y-m-d');
            });

        // Get trending events for sidebar
        $trendingQuery = Event::approved()->trending()->with('company');
        app(EventLocationFilter::class)->apply($trendingQuery, $request);
        $trendingEvents = $trendingQuery->limit(4)->get();

        return view('public.events.calendar', compact('events', 'trendingEvents', 'date'));
    }

    public function areas(Request $request)
    {
        $validated = $request->validate(['country' => 'nullable|string|alpha|size:2', 'region' => 'nullable|string|max:120', 'q' => 'nullable|string|max:80']);

        return response()->json($this->areaOptions(isset($validated['country']) ? strtoupper($validated['country']) : null, $validated['region'] ?? null, $validated['q'] ?? ''));
    }

    private function applyDiscoveryDateFilter(Builder $query, Request $request): void
    {
        $now = now();
        if ($request->input('filter') === 'today') {
            $query->whereBetween('start_date', [$now->copy()->startOfDay(), $now->copy()->endOfDay()]);
        } elseif ($request->input('filter') === 'this_week') {
            $query->whereBetween('start_date', [$now->copy()->startOfWeek(), $now->copy()->endOfWeek()]);
        } elseif ($request->input('filter') === 'this_month') {
            $query->whereBetween('start_date', [$now->copy()->startOfMonth(), $now->copy()->endOfMonth()]);
        } elseif ($request->input('filter') === 'this_weekend') {
            $start = $now->isWeekend() ? $now->copy()->startOfWeek(CarbonInterface::SATURDAY)->startOfDay()
                : $now->copy()->next(CarbonInterface::SATURDAY)->startOfDay();
            $query->whereBetween('start_date', [$start, $start->copy()->addDay()->endOfDay()]);
        }
    }

    private function applyPriceFilter(Builder $query, Request $request): void
    {
        $type = $request->input('price_filter');
        if (in_array($type, ['free', 'paid'], true)) {
            $query->where(fn (Builder $events) => $events
                ->where('admission_type', $type)
                ->orWhereHas('tickets', fn ($tickets) => $tickets
                    ->where('type', $type)->where('is_active', true)));
        }
    }

    private function areaOptions(?string $country, ?string $region, string $search = ''): array
    {
        $catalog = class_exists(WorldLocationCatalog::class) ? app(WorldLocationCatalog::class) : null;
        $countryLabels = array_column($catalog?->countries() ?? [], 'name', 'code');
        if ($country && $countryLabels !== [] && ! isset($countryLabels[$country])) {
            throw ValidationException::withMessages(['country' => 'Choose an available country.']);
        }
        $base = Event::approved()->upcoming();
        $countries = array_values(array_unique(array_merge(array_keys($countryLabels), (clone $base)->whereNotNull('country_code')->distinct()->orderBy('country_code')->pluck('country_code')->all())));
        if ($countryLabels !== []) {
            $countries = array_values(array_filter($countries, fn ($code) => isset($countryLabels[$code])));
        }
        if ($country && ! in_array($country, $countries, true)) {
            $countries[] = $country;
            sort($countries);
        }
        $areas = (clone $base)->when($country, fn ($query) => $query->where('country_code', $country));
        $catalogRegions = $country && $catalog ? $catalog->regions($country) : [];
        $regions = array_column($catalogRegions, 'name');
        foreach ((clone $areas)->whereNotNull('region')->where('region', '!=', '')->distinct()->pluck('region') as $sourceRegion) {
            $canonical = collect($catalogRegions)->first(fn ($entry) => mb_strtolower($entry['code']) === mb_strtolower($sourceRegion) || mb_strtolower($entry['name']) === mb_strtolower($sourceRegion));
            $regions[] = $canonical['name'] ?? $sourceRegion;
        }
        $regions = array_values(array_unique($regions));
        natcasesort($regions);
        $regions = array_values($regions);
        $aliases = $country && $region && $catalog ? $catalog->regionAliases($country, $region) : ($region ? [$region] : []);
        $sourceCities = (clone $areas)->when($aliases, fn ($query) => $query->where(fn ($match) => $match->whereIn('region', $aliases)->orWhereIn(DB::raw('LOWER(region)'), array_map('mb_strtolower', $aliases))))
            ->whereNotNull('city')->where('city', '!=', '')->distinct()->pluck('city')->all();
        $cities = array_values(array_unique(array_merge($country && $region && $catalog ? $catalog->cities($country, $region, $search) : [], $sourceCities)));
        if ($search !== '') {
            $cities = array_values(array_filter($cities, fn ($city) => mb_stripos($city, $search) !== false));
        }
        natcasesort($cities);
        $cities = array_values($cities);
        sort($countries);

        return compact('countries', 'countryLabels', 'regions', 'cities');
    }
}
