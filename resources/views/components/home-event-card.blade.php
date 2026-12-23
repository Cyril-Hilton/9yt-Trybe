<a class="event-card reveal tilt {{ $event->has_flyer ? '' : 'event-without-flyer' }}" data-event-card href="{{ route('events.show', $event->slug) }}">
    <div class="card-image">
        @if($event->has_flyer)
            <img @if($deferImage ?? false) data-event-image-src="{{ $event->banner_url }}" @else src="{{ $event->banner_url }}" @endif alt="{{ $event->title }}" loading="lazy" decoding="async">
        @else
            <div class="no-photo event-no-photo"><span class="mono">Event flyer unavailable</span></div>
        @endif
    </div>
    <div class="card-copy">
        @php($ongoing = $event->start_date->lte(now()) && $event->end_date->gt(now()))
        <span class="event-date-label mono">{{ $ongoing ? 'HAPPENING NOW' : $event->start_date->copy()->setTimezone($event->timezone ?: 'UTC')->format('d M') }} / <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="display:inline-block;vertical-align:middle;margin-left:6px;flex-shrink:0"><path d="M7 17 17 7M7 7h10v10"/></svg></span>
        <p class="mono">{{ $ongoing ? 'Through '.$event->end_date->copy()->setTimezone($event->timezone ?: 'UTC')->format('d M') : ($event->time_to_be_confirmed ? 'Time to be confirmed' : $event->start_date->copy()->setTimezone($event->timezone ?: 'UTC')->format('D / H:i')) }} · {{ $event->city ?: ($event->region ?: ($event->country_code ?: 'Location to be announced')) }}</p>
        <h3 data-user-content>{{ $event->title }}</h3><p>{{ $event->venue_name ?: 'Explore event details' }}</p>
    </div>
</a>
