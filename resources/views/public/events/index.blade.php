@extends('layouts.app')

@php
    $pageTitle = $categoryMeta['meta_title'] ?? (isset($category) ? $category->name . ' Events - 9yt !Trybe' : 'Browse Events - 9yt !Trybe');
    $pageDescription = $categoryMeta['meta_description'] ?? (isset($category) ? 'Browse ' . $category->name . ' events and book tickets on 9yt !Trybe.' : 'Browse events and book tickets on 9yt !Trybe.');
@endphp

@section('title', $pageTitle)
@section('meta_title', $pageTitle)
@section('meta_description', $pageDescription)

@push('head')
<link rel="stylesheet" href="{{ asset('css/lunar-events.css') }}?v={{ filemtime(public_path('css/lunar-events.css')) }}">
@endpush
@section('content')
<div class="events-experience">
<section class="events-hero" aria-labelledby="events-title">
    <div class="events-hero-layout">
        <div>
            <p class="events-kicker">01 / THE CITY AFTER DARK</p>
            <h1 id="events-title">FIND YOUR<br><span>NEXT</span> NIGHT.</h1>
            <p class="events-intro">{{ $categoryIntro ?? 'Live music. Culture. New connections. Find the events worth stepping out for.' }}</p>
            @if(isset($category))<p class="events-category">NOW EXPLORING / {{ $category->name }}</p>@endif
        </div>
        <div class="events-lunar-scene" aria-hidden="true"><div class="events-orbit"></div><img src="{{ asset('ui/lunar/realistic-moon-v2.webp') }}" alt="" width="220" height="220"><span>✦</span><i>09° / NIGHT INDEX</i></div>
    </div>
    <div class="events-search-panel">
        <!-- Search Bar -->
        <form action="{{ route('events.index') }}" method="GET" class="events-search flex flex-col md:flex-row gap-4">
            @foreach(['date','location_type','price_filter','sort','country','city','lat','lon','radius'] as $filterName)
            @if(request()->filled($filterName))<input type="hidden" name="{{ $filterName }}" value="{{ request($filterName) }}">@endif
            @endforeach
            <div class="flex-1" x-data="{ query: @js(request('search', '')), suggestions: [], open: false, loading: false, error: '' }" @click.away="open = false">
                <div class="relative">
                    <input type="text"
                           name="search" aria-label="Search events"
                           x-model="query"
                           @focus="open = true"
                           @click="open = true"
                           @keydown.escape="open = false"
                           @input.debounce.300ms="
                                error = '';
                                if (!query || query.length < 2) { suggestions = []; return; }
                                loading = true;
                                const controller = new AbortController();
                                const timeoutId = setTimeout(() => controller.abort(), 5000);
                                fetch('/search/quick?q=' + encodeURIComponent(query), { signal: controller.signal })
                                    .then(r => r.json())
                                    .then(data => { suggestions = data.suggestions || []; })
                                    .catch((err) => {
                                        suggestions = [];
                                        error = err && err.name === 'AbortError'
                                            ? 'Search timed out. Please try again.'
                                            : 'Search is temporarily unavailable.';
                                    })
                                    .finally(() => { clearTimeout(timeoutId); loading = false; });
                           "
                           placeholder="Search for events..."
                           class="lunar-panel w-full px-6 py-4 rounded-2xl text-gray-900 dark:text-white glass-effect focus:ring-2 focus:ring-cyan-500 focus:outline-none transition-all">
                    <div x-show="open && suggestions.length" x-cloak
                         class="lunar-panel absolute z-20 mt-2 w-full rounded-2xl glass-card shadow-xl max-h-80 overflow-auto">
                        <template x-for="suggestion in suggestions" :key="suggestion.type + '-' + suggestion.id">
                            <a :href="suggestion.url"
                               class="flex items-center gap-3 px-4 py-3 hover:bg-cyan-50 dark:hover:bg-cyan-900/30 transition">
                                <div class="flex-1">
                                    <div class="text-sm font-semibold text-gray-900 dark:text-white" x-text="suggestion.title"></div>
                                    <div class="text-xs text-gray-500 dark:text-gray-400" x-text="suggestion.subtitle"></div>
                                </div>
                            </a>
                        </template>
                        <div x-show="loading" class="px-4 py-3 text-sm text-gray-500">Loading...</div>
                    </div>
                    <div x-show="open && error" x-cloak class="lunar-panel absolute z-20 mt-2 w-full rounded-2xl glass-card shadow-xl">
                        <div class="px-4 py-3 text-sm text-red-600" x-text="error"></div>
                    </div>
                </div>
            </div>
            <div class="w-full md:w-64">
                <input type="text"
                       name="location" aria-label="Event location"
                       value="{{ request('location') }}"
                       placeholder="Location"
                       class="w-full px-6 py-4 rounded-2xl text-gray-900 dark:text-white glass-effect focus:ring-2 focus:ring-cyan-500 focus:outline-none transition-all">
            </div>
            <button type="submit" class="px-8 py-4 glass-effect text-cyan-700 dark:text-cyan-300 rounded-2xl font-bold hover-lift transition-all flex items-center justify-center gap-2">
                <svg stroke-width="1.5" class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/>
                </svg>
                Search
            </button>
        </form>

        <div class="flex flex-wrap gap-3 items-center py-4">
            <button type="button" class="lunar-panel px-5 py-3 rounded-xl" data-event-nearby>Find events near me</button>
            <a href="{{ route('events.index', ['scope' => 'world']) }}" class="px-5 py-3">Explore worldwide</a>
            <span role="status" data-event-nearby-status class="text-sm">Allow location to see your city first, or search any city or venue.</span>
        </div>
        <script id="event-discovery-context" type="application/json">{!! json_encode(array_intersect_key($eventLocation, array_flip(['selected'])), JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) !!}</script>
        <script src="{{ asset('js/event-nearby.js') }}?v={{ filemtime(public_path('js/event-nearby.js')) }}" defer></script>
        <!-- View Switcher -->
        <div class="events-view-switch">
            <a href="{{ route('events.index', request()->query()) }}" aria-current="page"
               class="px-6 py-3 rounded-2xl font-semibold transition-all flex items-center gap-2 glass-effect text-cyan-700 dark:text-cyan-300 hover-lift">
                <svg stroke-width="1.5" class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M4 6h16M4 10h16M4 14h16M4 18h16"/>
                </svg>
                List View
            </a>
            <a href="{{ route('events.calendar', request()->query()) }}"
               class="px-6 py-3 rounded-2xl font-semibold transition-all flex items-center gap-2 glass-card text-white hover-lift">
                <svg stroke-width="1.5" class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/>
                </svg>
                Calendar View
            </a>
        </div>
    </div>
</section>
<div class="events-ticker" aria-hidden="true"><div>LIVE MUSIC ✦ CULTURE IN MOTION ✦ YOUR NEXT NIGHT ✦ LIVE MUSIC ✦ CULTURE IN MOTION ✦ YOUR NEXT NIGHT ✦</div></div>
<div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-12">
    <div class="grid grid-cols-1 lg:grid-cols-4 gap-8">
        <!-- Sidebar Filters -->
        <aside class="events-filters lg:col-span-1" aria-label="Event filters">
            <details class="events-filter-disclosure" open><summary>Refine your night <span>+</span></summary>
            <div class="lunar-panel glass-card rounded-2xl p-6 sticky top-24 transition-all hover-lift">
                <h3 class="text-xl font-bold gradient-text mb-6 flex items-center gap-2">
                    <svg stroke-width="1.5" class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M3 4a1 1 0 011-1h16a1 1 0 011 1v2.586a1 1 0 01-.293.707l-6.414 6.414a1 1 0 00-.293.707V17l-4 4v-6.586a1 1 0 00-.293-.707L3.293 7.293A1 1 0 013 6.586V4z"/>
                    </svg>
                    Filters
                </h3>

                <form action="{{ route('events.index') }}" method="GET">
                    @foreach(['search','location'] as $filterName)
                    @if(request()->filled($filterName))<input type="hidden" name="{{ $filterName }}" value="{{ request($filterName) }}">@endif
                    @endforeach
                    <!-- Date Filter -->
                    <div class="mb-6">
                        <label for="event-date" class="block text-sm font-semibold text-gray-700 dark:text-gray-300 mb-2">Date</label>
                        <input type="date"
                               name="date" id="event-date"
                               value="{{ request('date') }}"
                               class="w-full px-4 py-3 border-2 border-cyan-300 dark:border-cyan-700 rounded-lg bg-white dark:bg-gray-700 text-gray-900 dark:text-white focus:ring-2 focus:ring-cyan-500 focus:border-cyan-500 focus:outline-none transition-all">
                    </div>

                    <!-- Location Type -->
                    <div class="mb-6">
                        <label for="event-location_type" class="block text-sm font-semibold text-gray-700 dark:text-gray-300 mb-2">Format</label>
                        <select id="event-location_type" name="location_type" class="w-full px-4 py-3 border-2 border-cyan-300 dark:border-cyan-700 rounded-lg bg-white dark:bg-gray-700 text-gray-900 dark:text-white focus:ring-2 focus:ring-cyan-500 focus:border-cyan-500 focus:outline-none transition-all">
                            <option value="">All Formats</option>
                            <option value="venue" {{ request('location_type') === 'venue' ? 'selected' : '' }}>In-Person</option>
                            <option value="online" {{ request('location_type') === 'online' ? 'selected' : '' }}>Online</option>
                            <option value="tba" {{ request('location_type') === 'tba' ? 'selected' : '' }}>TBA</option>
                        </select>
                    </div>

                    <!-- Price Filter -->
                    <div class="mb-6">
                        <label for="event-price_filter" class="block text-sm font-semibold text-gray-700 dark:text-gray-300 mb-2">Price</label>
                        <select id="event-price_filter" name="price_filter" class="w-full px-4 py-3 border-2 border-cyan-300 dark:border-cyan-700 rounded-lg bg-white dark:bg-gray-700 text-gray-900 dark:text-white focus:ring-2 focus:ring-cyan-500 focus:border-cyan-500 focus:outline-none transition-all">
                            <option value="">All Prices</option>
                            <option value="free" {{ request('price_filter') === 'free' ? 'selected' : '' }}>Free</option>
                            <option value="paid" {{ request('price_filter') === 'paid' ? 'selected' : '' }}>Paid</option>
                        </select>
                    </div>

                    <!-- Sort -->
                    <div class="mb-6">
                        <label for="event-sort" class="block text-sm font-semibold text-gray-700 dark:text-gray-300 mb-2">Sort By</label>
                        <select id="event-sort" name="sort" class="w-full px-4 py-3 border-2 border-cyan-300 dark:border-cyan-700 rounded-lg bg-white dark:bg-gray-700 text-gray-900 dark:text-white focus:ring-2 focus:ring-cyan-500 focus:border-cyan-500 focus:outline-none transition-all">
                            <option value="date" {{ request('sort') === 'date' ? 'selected' : '' }}>Date</option>
                            <option value="popular" {{ request('sort') === 'popular' ? 'selected' : '' }}>Most Popular</option>
                        </select>
                    </div>

                    <button type="submit" class="w-full px-4 py-3 bg-gradient-to-r from-cyan-600 via-cyan-500 to-blue-600 hover:from-cyan-700 hover:via-cyan-600 hover:to-indigo-700 text-white rounded-xl font-bold transition-all shadow-lg hover-lift pulse-button">
                        Apply Filters
                    </button>

                    @if(request()->hasAny(['search', 'location', 'date', 'location_type', 'price_filter', 'sort']))
                    <a href="{{ route('events.index') }}" class="block w-full text-center px-4 py-2 mt-3 text-gray-600 dark:text-gray-400 hover:text-cyan-600 dark:hover:text-cyan-400 font-medium transition">
                        Clear All
                    </a>
                    @endif
                </form>

                <!-- Mini Calendar -->
                <section class="events-mini-calendar" x-data="miniCalendar()" aria-label="Quick date filter">
                    <p class="events-kicker">CHOOSE YOUR NIGHT</p>
                    <div class="mini-calendar-month">
                        <button type="button" aria-label="Previous month" @click="previousMonth()"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor"><path d="m14 6-6 6 6 6"/></svg></button>
                        <h3 x-text="monthYear" aria-live="polite"></h3>
                        <button type="button" aria-label="Next month" @click="nextMonth()"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor"><path d="m10 6 6 6-6 6"/></svg></button>
                    </div>
                    <div class="mini-calendar-week" aria-hidden="true"><span>S</span><span>M</span><span>T</span><span>W</span><span>T</span><span>F</span><span>S</span></div>
                    <div class="mini-calendar-days">
                        <template x-for="(day,index) in calendarDays" :key="index">
                            <a class="mini-calendar-day" :href="day.date ? `{{ route('events.index') }}?date=${day.date}` : null"
                               :class="{'is-outside':day.isOtherMonth,'is-today':day.isToday,'has-events':day.hasEvents,'is-selected':day.date === selectedDate}"
                               :aria-current="day.date === selectedDate ? 'date' : null" :aria-disabled="day.isOtherMonth ? 'true' : null"
                               :aria-label="day.date ? day.date + (day.hasEvents ? ', events available' : '') : 'Outside this month'"
                               :tabindex="day.isOtherMonth ? -1 : 0"><span x-text="day.day"></span><i x-show="day.hasEvents" aria-hidden="true"></i></a>
                        </template>
                    </div>
                    <p class="mini-calendar-hint"><span></span> Events available · select a date</p>
                </section>

                <!-- Trending Events -->
                @if($trendingEvents->count() > 0)
                <section class="events-trending" aria-labelledby="events-trending-title">
                    <p class="events-kicker">ON THE RADAR</p><h3 id="events-trending-title">Trending now.</h3>
                    @foreach($trendingEvents as $trending)
                    <a href="{{ route('events.show',$trending->slug) }}" class="events-trending-link">
                        <span class="trending-rank">{{ str_pad($loop->iteration,2,'0',STR_PAD_LEFT) }}</span>
                        <span class="trending-copy"><strong>{{ $trending->title }}</strong><time datetime="{{ $trending->start_date->copy()->setTimezone($trending->timezone ?: 'UTC')->toDateString() }}">{{ $trending->start_date->lte(now()) && $trending->end_date->gt(now()) ? 'Happening now · through '.$trending->end_date->copy()->setTimezone($trending->timezone ?: 'UTC')->format('M j') : ($trending->time_to_be_confirmed ? $trending->start_date->copy()->setTimezone($trending->timezone ?: 'UTC')->format('d M Y').' · Time to be confirmed' : $trending->start_date->copy()->setTimezone($trending->timezone ?: 'UTC')->format('D, M j · g:i A')) }}</time></span><span class="trending-arrow" aria-hidden="true"><svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="display:inline-block;vertical-align:middle;margin-left:6px;flex-shrink:0"><path d="M7 17 17 7M7 7h10v10"/></svg></span>
                    </a>
                    @endforeach
                </section>
                @endif
            </div>
            </details>
        </aside>

        <!-- Event Grid -->
        <div class="events-results lg:col-span-3">
            <div class="events-results-heading"><div><p class="events-kicker">02 / WHAT’S ON</p><h2>Happening next.</h2></div><span>{{ $events->total() }} {{ Str::plural('event', $events->total()) }} found</span></div>
            @if($events->count() > 0)
            <div class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-6">
                @foreach($events as $event)
                <a href="{{ route('events.show', $event->slug) }}" class="event-editorial-card group">
                    <div class="lunar-panel glass-card rounded-2xl overflow-hidden hover-lift transition-all duration-300">
                        <!-- Event Image -->
                        <div class="event-flyer relative overflow-hidden">
                            @if($event->has_flyer)
                            <img src="{{ $event->banner_url }}"
                                 alt="{{ $event->title }}"
                                 class="w-full h-auto" loading="lazy">
                            @else
                            <div class="event-no-flyer flex items-center justify-center"><span class="events-kicker">FLYER COMING SOON</span>
                                <svg stroke-width="1.5" class="w-16 h-16 text-white opacity-50" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/>
                                </svg>
                            </div>
                            @endif
                            

                            <!-- External Event Badge (Top Left) -->
                            @if($event->is_external)
                            <span class="absolute top-3 left-3 px-3 py-1 bg-gradient-to-r from-blue-600 to-indigo-600 text-white text-xs font-bold rounded-full shadow-lg flex items-center gap-1">
                                <svg stroke-width="1.5" class="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14"/>
                                </svg>
                                External
                            </span>
                            @endif

                            <!-- Price Badge -->
                            @if(!$event->is_external)
                                @if($event->hasFreeTickets())
                                <span class="absolute top-3 right-3 px-3 py-1 bg-gradient-to-r from-green-500 to-emerald-600 text-white text-xs font-bold rounded-full shadow-lg pulse-button">
                                    FREE
                                </span>
                                @elseif($event->cheapest_ticket_price > 0)
                                <span class="absolute top-3 right-3 px-3 py-1 bg-white text-cyan-600 text-xs font-bold rounded-full shadow-lg neon-border">
                                    From {{ formatPrice($event->cheapest_ticket_price) }}
                                </span>
                                @endif
                            @endif
                        </div>

                        <!-- Event Details -->
                        <div class="p-5">
                            <h3 class="text-lg font-bold text-gray-900 dark:text-white mb-2      transition line-clamp-2" data-user-content>
                                {{ $event->title }}
                            </h3>

                            <!-- Date & Time -->
                            <div class="flex items-center text-sm text-gray-600 dark:text-gray-400 mb-2">
                                <svg stroke-width="1.5" class="w-4 h-4 mr-2 text-cyan-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/>
                                </svg>
                                {{ $event->start_date->lte(now()) && $event->end_date->gt(now()) ? 'Happening now · through '.$event->end_date->copy()->setTimezone($event->timezone ?: 'UTC')->format('M j, Y') : ($event->time_to_be_confirmed ? $event->start_date->copy()->setTimezone($event->timezone ?: 'UTC')->format('d M Y').' · Time to be confirmed' : $event->start_date->copy()->setTimezone($event->timezone ?: 'UTC')->format('M j, Y • g:i A')) }}
                            </div>

                            <!-- Location -->
                            <div class="flex items-center text-sm text-gray-600 dark:text-gray-400 mb-3">
                                @if($event->location_type === 'venue')
                                <svg stroke-width="1.5" class="w-4 h-4 mr-2 text-cyan-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M17.657 16.657L13.414 20.9a1.998 1.998 0 01-2.827 0l-4.244-4.243a8 8 0 1111.314 0z"/>
                                </svg>
                                <span class="line-clamp-1">{{ $event->venue_name ?? 'Venue TBA' }}</span>
                                @elseif($event->location_type === 'online')
                                <svg stroke-width="1.5" class="w-4 h-4 mr-2 text-cyan-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M21 12a9 9 0 01-9 9m9-9a9 9 0 00-9-9m9 9H3m9 9a9 9 0 01-9-9m9 9c1.657 0 3-4.03 3-9s-1.343-9-3-9m0 18c-1.657 0-3-4.03-3-9s1.343-9 3-9m-9 9a9 9 0 019-9"/>
                                </svg>
                                Online Event
                                @else
                                <svg stroke-width="1.5" class="w-4 h-4 mr-2 text-cyan-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/>
                                </svg>
                                To Be Announced
                                @endif
                            </div>

                            <!-- Organizer -->
                            @if($event->company)
                            <div class="flex items-center text-sm text-gray-500 dark:text-gray-400 border-t-2 border-cyan-100 dark:border-cyan-900 pt-3">
                                @if($event->company->logo)
                                <img src="{{ $event->company->logo_url }}"
                                     alt="{{ $event->company->name }}"
                                     class="w-6 h-6 rounded-full mr-2 ring-2 ring-cyan-300 dark:ring-cyan-700">
                                @endif
                                <span class="line-clamp-1">{{ $event->company->name }}</span>
                            </div>
                            @endif
                        </div>
                    </div>
                </a>
                @endforeach
            </div>

            <!-- Pagination -->
            <div class="mt-8">
                {{ $events->links() }}
            </div>

            @else
            <section class="events-empty">
                <span class="events-empty-phase" aria-hidden="true"></span>
                <p class="events-kicker">THE NIGHT IS STILL TAKING SHAPE</p>
                <h3>{{ request()->hasAny(['search','location','date','location_type','price_filter']) ? 'No matches. New possibilities.' : 'A quiet calendar. An alive city.' }}</h3>
                <p>{{ request()->hasAny(['search','location','date','location_type','price_filter']) ? 'Try another date or loosen your filters. There’s always something else to discover.' : 'There are no upcoming events in this selection yet. Keep exploring the people, stories and places that make your city move.' }}</p>
                @if(request()->hasAny(['search','location','date','location_type','price_filter']))<a class="events-clear" href="{{ route('events.index') }}">Clear filters <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="display:inline-block;vertical-align:middle;margin-left:6px;flex-shrink:0"><path d="M7 17 17 7M7 7h10v10"/></svg></a>@endif
                <div class="events-discovery-links">
                    <a href="{{ route('news.index') }}"><span>01 / DAILY CULTURE</span><strong>Catch up on the stories.</strong><i>Entertainment news <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="display:inline-block;vertical-align:middle;margin-left:6px;flex-shrink:0"><path d="M7 17 17 7M7 7h10v10"/></svg></i></a>
                    <a href="{{ route('places.index') }}"><span>02 / GO SOMEWHERE</span><strong>Find your next spot.</strong><i>Explore places <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="display:inline-block;vertical-align:middle;margin-left:6px;flex-shrink:0"><path d="M7 17 17 7M7 7h10v10"/></svg></i></a>
                </div>
            </section>
            @endif
        </div>
    </div>
</div>
</div>
@endsection

@section('scripts')
<script>
function miniCalendar() {
    return {
        currentDate: new Date(),
        selectedDate: @js(request('date', '')),
        eventDates: @json($upcomingEventDates ?? []),

        get monthYear() {
            return this.currentDate.toLocaleDateString('en-US', { month: 'long', year: 'numeric' });
        },

        get calendarDays() {
            const year = this.currentDate.getFullYear();
            const month = this.currentDate.getMonth();

            const firstDay = new Date(year, month, 1);
            const lastDay = new Date(year, month + 1, 0);
            const prevLastDay = new Date(year, month, 0);

            const firstDayOfWeek = firstDay.getDay();
            const lastDate = lastDay.getDate();
            const prevLastDate = prevLastDay.getDate();

            const days = [];

            // Previous month days
            for (let i = firstDayOfWeek - 1; i >= 0; i--) {
                days.push({
                    day: prevLastDate - i,
                    date: null,
                    isOtherMonth: true,
                    isToday: false,
                    hasEvents: false
                });
            }

            // Current month days
            const today = new Date();
            for (let i = 1; i <= lastDate; i++) {
                const date = new Date(year, month, i);
                const dateStr = `${year}-${String(month + 1).padStart(2, '0')}-${String(i).padStart(2, '0')}`;
                const isToday = date.toDateString() === today.toDateString();
                const hasEvents = this.eventDates.hasOwnProperty(dateStr);

                days.push({
                    day: i,
                    date: dateStr,
                    isOtherMonth: false,
                    isToday: isToday,
                    hasEvents: hasEvents
                });
            }

            // Next month days to fill the grid
            const remainingDays = 42 - days.length; // 6 rows x 7 days
            for (let i = 1; i <= remainingDays; i++) {
                days.push({
                    day: i,
                    date: null,
                    isOtherMonth: true,
                    isToday: false,
                    hasEvents: false
                });
            }

            return days;
        },

        previousMonth() {
            this.currentDate = new Date(this.currentDate.getFullYear(), this.currentDate.getMonth() - 1, 1);
        },

        nextMonth() {
            this.currentDate = new Date(this.currentDate.getFullYear(), this.currentDate.getMonth() + 1, 1);
        }
    };
}
</script>
@endsection
