@extends('layouts.admin')
@section('title','Operations Agent')
@section('content')
<div class="max-w-7xl mx-auto space-y-6">
<x-lunar-detail-heading>Trybe Operations</x-lunar-detail-heading>
<p>Always-on calendar, support and growth supervision. Weekly reports go to {{ config('operations.report_email') }}.</p>
<div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
@foreach(['events_upcoming'=>'Upcoming events','events_added_7_days'=>'Events added this week','events_external'=>'External listings','support_replies_7_days'=>'Email replies this week','chat_needs_review'=>'Chats needing the team','outreach_contacted_7_days'=>'Outreach messages this week'] as $key=>$label)
<div class="lunar-panel p-6 rounded-xl"><p>{{ $label }}</p><strong class="text-3xl">{{ $snapshot[$key] ?? '—' }}</strong></div>
@endforeach
</div>
@php
    $traffic = $snapshot['traffic'] ?? [];
    $visitorSections = ['home' => 'Home', 'events' => 'Events', 'news' => 'News', 'blog' => 'Guides', 'places' => 'Places', 'search' => 'Search', 'signup' => 'Sign up'];
    $entryCounts = array_filter($traffic['today_first_visits_by_section'] ?? [], 'is_numeric');
    $measuredEntries = array_sum($entryCounts);
    $entryBreakdown = collect($visitorSections)
        ->map(fn ($label, $section) => ['label' => $label, 'count' => (int) ($entryCounts[$section] ?? 0)])
        ->sortByDesc('count')
        ->values();
@endphp
<section class="lunar-panel p-6 rounded-xl space-y-4" aria-labelledby="visitor-interests-heading">
    <div>
        <h2 id="visitor-interests-heading" class="text-xl">What visitors explored</h2>
        <p class="text-sm">Estimated visits today: <strong>{{ number_format($traffic['today_visits'] ?? 0) }}</strong>. These counts show pages people opened, not a confirmed reason for visiting.</p>
    </div>
    <div class="rounded-xl border border-current/20 p-4 space-y-2">
        <h3 class="font-semibold">Where measured visits began</h3>
        <p class="text-sm">{{ number_format($measuredEntries) }} first entry pages recorded since this measurement started today. Percentages use this measured group only.</p>
        @if($measuredEntries > 0)
            <div class="grid grid-cols-2 sm:grid-cols-3 gap-2 text-sm">
                @foreach($entryBreakdown as $entry)
                    <p>{{ $entry['label'] }}: <strong>{{ number_format($entry['count']) }}</strong> ({{ number_format(100 * $entry['count'] / $measuredEntries, 1) }}%)</p>
                @endforeach
            </div>
        @endif
    </div>
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
        @foreach($visitorSections as $section => $label)
            <div class="rounded-xl border border-current/20 p-4">
                <h3 class="font-semibold">{{ $label }}</h3>
                <p><strong>{{ number_format($traffic['today_page_views_by_section'][$section] ?? 0) }}</strong> page loads today</p>
                <p class="text-sm">{{ number_format($traffic['today_first_visits_by_section'][$section] ?? 0) }} first visits landed here</p>
                <p class="text-sm">{{ number_format($traffic['today_section_visits'][$section] ?? 0) }} sessions opened this section</p>
            </div>
        @endforeach
    </div>
    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
        <div class="rounded-xl border border-current/20 p-4"><h3 class="font-semibold">How visits arrived today</h3>
            @foreach(($traffic['today_visit_sources'] ?? []) as $channel => $count)
                @if($count)<p>{{ str_replace('_', ' ', ucfirst($channel)) }}: <strong>{{ number_format($count) }}</strong></p>@endif
            @endforeach
            <p class="text-sm">Tagged channels come from campaign links. Direct or unknown includes browsers that hide the referring site.</p>
        </div>
        <div class="rounded-xl border border-current/20 p-4"><h3 class="font-semibold">Navigation and booking actions today</h3>
            @foreach(($traffic['today_interest_clicks'] ?? []) as $interest => $count)
                @if($count)<p>{{ str_replace('_', ' ', ucfirst($interest)) }}: <strong>{{ number_format($count) }}</strong></p>@endif
            @endforeach
            <p class="text-sm">Navigation clicks require analytics consent. Booking actions are counted when used. Each action counts once per browser session per day; neither action proves a ticket was purchased.</p>
        </div>
    </div>
    <p class="text-sm">Attendee accounts created: <strong>{{ number_format($traffic['registrations_today'] ?? 0) }}</strong> today, <strong>{{ number_format($traffic['registrations_yesterday'] ?? 0) }}</strong> yesterday, and <strong>{{ number_format($traffic['registrations_seven_days'] ?? 0) }}</strong> across seven days. Booking starts and seller departures are aggregate steps, not matched people or sales.</p>
    <p class="text-sm">Entry and section tracking started during the day, so those counts cover only visits measured since deployment. One session can open several sections. Search referrers and owner tests are not verified new customers.</p>
</section>
<div class="lunar-panel p-6 rounded-xl space-y-3 break-words">
<h2 class="text-xl">Coverage and growth gaps</h2>
@foreach(app(\App\Services\Operations\CoverageMetrics::class)->reportLines($snapshot) as $line)<p>{{ $line }}</p>@endforeach
<details><summary class="cursor-pointer">Events by city</summary><div class="grid grid-cols-1 sm:grid-cols-2 gap-2 mt-3">@forelse($snapshot['coverage']['cities'] as $city=>$count)<p>{{ $city }}: {{ $count }}</p>@empty<p>No city coverage recorded.</p>@endforelse</div></details>
</div>
<div class="lunar-panel p-6 rounded-xl break-words"><h2 class="text-xl mb-3">Runtime</h2><p>Server scheduler: {{ $snapshot['scheduler_heartbeat'] ?? 'No heartbeat recorded' }}</p><p>Operations supervisor: {{ $snapshot['agent_heartbeat'] ?? 'Not started' }}</p><p>Runs on the hosting server, independently of your laptop.</p></div>
<div class="lunar-panel p-6 rounded-xl"><h2 class="text-xl mb-3">Open incidents</h2>@forelse($snapshot['open_incidents'] as $incident)<article class="py-3 border-b border-current/20 break-words"><strong>#{{ $incident->id }} {{ $incident->category }}</strong><p>{{ $incident->summary }}</p><small>{{ $incident->last_seen_at }} · {{ $incident->occurrences }} observations</small></article>@empty<p>No recorded open incidents. This is monitoring evidence, not a security certification.</p>@endforelse</div>
<div class="lunar-panel p-6 rounded-xl">@if(!empty($snapshot['hosting_case']))<h2 class="text-xl mb-3">Hosting support</h2><p class="mb-4">{{ \App\Services\Operations\HostingCase::reportLine($snapshot['hosting_case']) }}</p>@endif<h2 class="text-xl mb-3">Recent jobs</h2>@forelse($snapshot['recent_runs'] as $run)<p class="break-words">{{ $run['job'] }} · {{ $run['status'] }} · {{ $run['finished_at'] ?? 'In progress' }}</p>@empty<p>No operational runs recorded yet.</p>@endforelse</div>
<p class="text-sm">Listings are published only from configured, verified sources. Provider outages and missing announcements can delay coverage. Code fixes require a tested deployment pipeline; the agent does not change payments, credentials or permissions.</p>
</div>
@endsection
