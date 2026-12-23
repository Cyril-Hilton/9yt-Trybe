@extends('layouts.app')
@section('title', 'Event Calendar - '.$date->format('F Y').' - 9YT !TRYBE')
@section('meta_description', 'Plan your next night with the 9YT !TRYBE calendar. Explore concerts, festivals, culture and events by date.')
@push('head')
<link rel="stylesheet" href="{{ asset('css/lunar-events.css') }}?v={{ filemtime(public_path('css/lunar-events.css')) }}">
<link rel="stylesheet" href="{{ asset('css/lunar-calendar.css') }}?v={{ filemtime(public_path('css/lunar-calendar.css')) }}">
@endpush
@php
$previous=$date->copy()->startOfMonth()->subMonth();
$next=$date->copy()->startOfMonth()->addMonth();
$first=$date->copy()->startOfMonth();
$gridStart=$first->copy()->subDays($first->dayOfWeek);
$cells=(int)(ceil(($first->dayOfWeek+$first->daysInMonth)/7)*7);
$eventCount=$events->sum(fn($dayEvents)=>$dayEvents->count());
@endphp
@section('content')
<div class="events-experience calendar-experience" x-data="{ selectedDate: '' }">
<section class="events-hero" aria-labelledby="calendar-title">
<div class="events-hero-layout"><div><p class="events-kicker">01 / MAKE ROOM FOR THE NIGHT</p><h1 id="calendar-title">YOUR MONTH.<br><span>YOUR</span> MOMENTS.</h1><p class="events-intro">Find a date. Make a plan. Live music, culture and everything in between.</p><div class="events-view-switch"><a href="{{ route('events.index') }}">List View <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="display:inline-block;vertical-align:middle;margin-left:6px;flex-shrink:0"><path d="M7 17 17 7M7 7h10v10"/></svg></a><a aria-current="page" href="{{ route('events.calendar', ['year'=>$date->year,'month'=>$date->month]) }}">Calendar View</a></div></div><div class="events-lunar-scene" aria-hidden="true"><div class="events-orbit"></div><img src="{{ asset('ui/lunar/realistic-moon-v2.webp') }}" alt="" width="220" height="220"><span>✦</span><i>09° / THE NIGHT AHEAD</i></div></div>
</section>
<div class="calendar-content">
<section class="calendar-board" aria-labelledby="calendar-month">
<div class="calendar-toolbar"><div><p class="events-kicker">02 / THE NIGHT INDEX</p><h2 id="calendar-month">{{ $date->format('F Y') }}</h2></div><div class="calendar-navigation"><a aria-label="Previous month, {{ $previous->format('F Y') }}" href="{{ route('events.calendar',['year'=>$previous->year,'month'=>$previous->month]) }}">←</a><a class="calendar-today" href="{{ route('events.calendar',['year'=>now()->year,'month'=>now()->month]) }}">This month</a><a aria-label="Next month, {{ $next->format('F Y') }}" href="{{ route('events.calendar',['year'=>$next->year,'month'=>$next->month]) }}">→</a></div></div>
<nav class="calendar-months" aria-label="Months in {{ $date->year }}">@foreach(range(1,12) as $m)<a href="{{ route('events.calendar',['year'=>$date->year,'month'=>$m]) }}" @if($m===$date->month) aria-current="date" @endif>{{ \Carbon\Carbon::create($date->year,$m,1)->format('M') }}</a>@endforeach</nav>
<div class="calendar-key"><span><i></i>Today</span><span><b>•</b> Events scheduled</span><span>{{ $eventCount }} {{ Str::plural('event',$eventCount) }} this month</span></div>
<div class="calendar-weekdays" aria-hidden="true">@foreach(['Sun','Mon','Tue','Wed','Thu','Fri','Sat'] as $weekday)<span>{{ $weekday }}</span>@endforeach</div>
<div class="calendar-grid" aria-label="Dates in {{ $date->format('F Y') }}">
@for($i=0;$i<$cells;$i++)
@php
$cell=$gridStart->copy()->addDays($i);$key=$cell->format('Y-m-d');$inMonth=$cell->month===$date->month;$dayEvents=$events->get($key,collect());
@endphp
@if(!$inMonth)<div class="calendar-day calendar-outside" aria-hidden="true"><span>{{ $cell->day }}</span></div>
@else
<div class="calendar-day {{ $cell->isToday()?'is-today':'' }}" :class="{ 'is-selected': selectedDate === '{{ $key }}' }">
<button type="button" class="calendar-date" @click="selectedDate = selectedDate === '{{ $key }}' ? '' : '{{ $key }}'" :aria-pressed="selectedDate === '{{ $key }}'" aria-label="{{ $cell->format('l, F j, Y') }}, {{ $dayEvents->count() }} {{ Str::plural('event',$dayEvents->count()) }}" @if($cell->isToday()) aria-current="date" @endif><span>{{ $cell->day }}</span>@if($dayEvents->isNotEmpty())<span class="calendar-count">{{ $dayEvents->count() }}</span>@endif</button>
<div class="calendar-cell-events">@foreach($dayEvents->take(2) as $event)<a href="{{ route('events.show',$event->slug) }}" title="{{ $event->title }}"><time>{{ $event->time_to_be_confirmed ? 'Time to be confirmed' : $event->start_date->copy()->setTimezone($event->timezone ?: 'UTC')->format('g:i A') }}</time><span data-user-content>{{ $event->title }}</span></a>@endforeach @if($dayEvents->count()>2)<button type="button" @click="selectedDate='{{ $key }}'">+{{ $dayEvents->count()-2 }} more</button>@endif</div>
</div>
@endif
@endfor
</div>
<p class="calendar-hint">Select a date to focus the agenda below. Select it again to see the whole month.</p>
</section>
<section class="calendar-agenda" aria-labelledby="agenda-title">
<div class="events-results-heading"><div><p class="events-kicker">03 / YOUR AGENDA</p><h2 id="agenda-title">{{ $date->format('F') }}, after dark.</h2></div><button class="calendar-reset" type="button" x-show="selectedDate" x-cloak @click="selectedDate=''">Show full month <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="display:inline-block;vertical-align:middle;margin-left:6px;flex-shrink:0"><path d="M7 17 17 7M7 7h10v10"/></svg></button></div>
@if($events->isEmpty())
<div class="events-empty"><span class="events-empty-phase" aria-hidden="true"></span><p class="events-kicker">THE CITY STILL HAS STORIES</p><h3>No dates yet.<br>Plenty to discover.</h3><p>No events are scheduled for this month. Try another month, catch up on entertainment news or find somewhere new to go.</p><div class="events-discovery-links"><a href="{{ route('news.index') }}"><span>DAILY CULTURE</span><strong>Read the latest.</strong><i>Entertainment news <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="display:inline-block;vertical-align:middle;margin-left:6px;flex-shrink:0"><path d="M7 17 17 7M7 7h10v10"/></svg></i></a><a href="{{ route('places.index') }}"><span>NEARBY DISCOVERY</span><strong>Find your next spot.</strong><i>Explore places <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="display:inline-block;vertical-align:middle;margin-left:6px;flex-shrink:0"><path d="M7 17 17 7M7 7h10v10"/></svg></i></a></div></div>
@else
@foreach($events as $key=>$dayEvents)
<div class="calendar-agenda-day" x-show="!selectedDate || selectedDate === '{{ $key }}'">
<h3><time datetime="{{ $key }}">{{ \Carbon\Carbon::parse($key)->format('D, d M') }}</time><span>{{ $dayEvents->count() }} {{ Str::plural('event',$dayEvents->count()) }}</span></h3>
@foreach($dayEvents as $event)
<a class="calendar-agenda-event" href="{{ route('events.show',$event->slug) }}">@if($event->has_flyer)<img data-media-fallback="calendar" src="{{ $event->banner_url }}" alt="{{ $event->title }}" loading="lazy" width="100" height="120">@else<span class="calendar-flyer-missing" aria-hidden="true">✦</span>@endif<div><time>{{ $event->time_to_be_confirmed ? 'Time to be confirmed' : $event->start_date->copy()->setTimezone($event->timezone ?: 'UTC')->format('g:i A') }}</time><h4 data-user-content>{{ $event->title }}</h4><p>{{ $event->location_type==='venue' ? ($event->venue_name ?? 'Venue TBA') : ($event->location_type==='online' ? 'Online event' : 'Location TBA') }}</p><span>{{ $event->is_external ? 'External event' : ($event->hasFreeTickets() ? 'Free entry' : 'From '.formatPrice($event->cheapest_ticket_price)) }}</span>@if($event->company)<small> / {{ $event->company->name }}</small>@endif</div><b aria-hidden="true"><svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="display:inline-block;vertical-align:middle;margin-left:6px;flex-shrink:0"><path d="M7 17 17 7M7 7h10v10"/></svg></b></a>
@endforeach
</div>
@endforeach
<p class="calendar-date-empty" x-show="selectedDate && !@js($events->keys()->values()).includes(selectedDate)" x-cloak>No events on this date. Select another day or explore <a href="{{ route('places.index') }}">places nearby <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="display:inline-block;vertical-align:middle;margin-left:6px;flex-shrink:0"><path d="M7 17 17 7M7 7h10v10"/></svg></a>.</p>
@endif
</section>
</div>
</div>
@endsection

@section('scripts')
<script src="{{ asset('js/media-fallback.js') }}?v={{ filemtime(public_path('js/media-fallback.js')) }}" defer></script>
@endsection
