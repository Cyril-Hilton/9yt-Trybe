@extends('layouts.app')
@php
$city = $entry['city'];
$country = $entry['country_name'];
$title = "Upcoming events in {$city}, {$country} | 9YT !TRYBE";
$description = "Browse {$entry['events']} approved upcoming events in {$city}, {$country}. Check dates, venues and official ticket details on 9YT !TRYBE.";
$canonical = route('places.city', [$entry['country_code'], $entry['slug']]);
@endphp
@section('title', $title)
@section('meta_description', $description)
@section('og_title', $title)
@section('og_description', $description)
@section('twitter_title', $title)
@section('twitter_description', $description)
@section('canonical', $canonical)
@push('head')
<script type="application/ld+json">{!! json_encode(['@context'=>'https://schema.org','@type'=>'CollectionPage','name'=>$title,'description'=>$description,'url'=>$canonical,'mainEntity'=>['@type'=>'ItemList','itemListElement'=>$events->values()->map(fn($event,$i)=>['@type'=>'ListItem','position'=>$i+1,'name'=>$event->title,'url'=>route('events.show',$event->slug)])->all()]], JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) !!}</script>
@endpush
@section('content')
<section class="page-collection max-w-6xl mx-auto px-5 py-12">
    <nav aria-label="Breadcrumb" class="text-sm mb-6"><a href="{{ route('home') }}">Home</a> / <a href="{{ route('places.index') }}">Places</a> / {{ $city }}, {{ $country }}</nav>
    <x-lunar-page-heading eyebrow="YOUR CITY / YOUR NIGHT" :lead="strtoupper($city)" outline="AFTER" tail="DARK." :description="$description" />
    <p class="max-w-3xl mb-8">These listings have published dates and locations. New events can appear as organizers announce them; check each event for the latest details before you go.</p>
    <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6">
        @foreach($events as $event)
        <article class="page-card border rounded-xl overflow-hidden">
            @if($event->banner_image)<a href="{{ route('events.show', $event->slug) }}"><img class="w-full h-48 object-cover" src="{{ $event->banner_url }}" alt="Artwork for {{ $event->title }}" loading="lazy" width="800" height="480"></a>@endif
            <div class="p-5">
                <p class="text-xs uppercase">{{ $event->start_date?->format('j M Y') }} · {{ $city }}</p>
                <h2 class="text-xl font-semibold mt-2"><a href="{{ route('events.show', $event->slug) }}">{{ $event->title }}</a></h2>
                @if($event->venue_name)<p class="mt-2 text-sm">{{ $event->venue_name }}</p>@endif
                <a class="inline-block mt-4 underline" href="{{ route('events.show', $event->slug) }}">View event details <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="display:inline-block;vertical-align:middle;margin-left:6px"><path d="M7 17 17 7M7 7h10v10"/></svg></a>
            </div>
        </article>
        @endforeach
    </div>
    <a class="inline-block mt-10 underline" href="{{ route('events.index', ['country'=>$entry['country_code'], 'city'=>$city]) }}">Browse all {{ $entry['events'] }} events in {{ $city }}</a>
</section>
@endsection
