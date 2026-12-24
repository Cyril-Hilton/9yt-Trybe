@extends('layouts.app')
@php
$title = $area ? "Places in {$label}: Restaurants, Nightlife & Hotels | 9yt !Trybe" : 'Explore Places in Ghana: Restaurants, Nightlife & Hotels | 9yt !Trybe';
$description = $area ? "Discover restaurants, bars, clubs, hotels and things to do around {$label}. Browse live place information, then find events and entertainment news on 9yt !Trybe." : 'Explore Ghana by city and neighbourhood. Find restaurants, nightlife, hotels and experiences, with live venue data and connections to events and entertainment news.';
@endphp
@section('title', $title)
@section('meta_description', $description)
@section('og_title', $title)
@section('og_description', $description)
@section('twitter_title', $title)
@section('twitter_description', $description)
@push('head')
@php
$directoryEntries=$places ? array_map(fn($p,$i)=>['@type'=>'ListItem','position'=>$i+1,'name'=>$p['name'],'url'=>$p['maps_url']],$places,array_keys($places)) : array_map(fn($slug,$i)=>['@type'=>'ListItem','position'=>$i+1,'name'=>$areas[$slug],'url'=>route('places.area',$slug)],array_keys($areas),array_keys(array_keys($areas)));
$directorySchema = ['@context'=>'https://schema.org','@type'=>'CollectionPage','name'=>$title,'description'=>$description,'url'=>url()->current(),'mainEntity'=>['@type'=>'ItemList','itemListElement'=>$directoryEntries]];
$breadcrumbs=['@context'=>'https://schema.org','@type'=>'BreadcrumbList','itemListElement'=>[['@type'=>'ListItem','position'=>1,'name'=>'Home','item'=>route('home')],['@type'=>'ListItem','position'=>2,'name'=>'Places','item'=>route('places.index')]]];
if($area)$breadcrumbs['itemListElement'][]=['@type'=>'ListItem','position'=>3,'name'=>$label,'item'=>url()->current()];
@endphp
<script type="application/ld+json">{!! json_encode($directorySchema, JSON_UNESCAPED_SLASHES|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) !!}</script>
<script type="application/ld+json">{!! json_encode($breadcrumbs, JSON_UNESCAPED_SLASHES|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) !!}</script>
@endpush
@section('content')
<section class="page-collection max-w-6xl mx-auto px-5 py-12">
<nav aria-label="Breadcrumb" class="text-sm mb-6"><a href="{{ route('home') }}">Home</a> / <a href="{{ route('places.index') }}">Places</a>@if($area) / {{ $label }}@endif</nav>
<x-lunar-page-heading eyebrow="02 / PLACES & PEOPLE" :lead="$area ? strtoupper($label) : 'GO'" outline="SOMEWHERE" tail="NEW." :description="$description" />
@if($area)
<div class="flex flex-wrap gap-3 mb-8">@foreach($areas as $slug=>$name)<a class="border rounded-full px-4 py-2" href="{{ route('places.area',$slug) }}" @if($slug===$area) aria-current="page" @endif>{{ $name }}</a>@endforeach</div>
@endif
@if($area)
<p class="mb-6 text-sm text-gray-500">@if($provider==='geoapify')<a href="https://www.geoapify.com/" rel="noopener">© Geoapify</a> · <a href="https://www.openstreetmap.org/copyright">OpenStreetMap contributors</a>@else{{ $provider==='google'?'Google Maps':'© OpenStreetMap contributors' }}@endif · Nearby recommendations within 5 km, ranked by proximity, photos and available reviews. These are area results, not your GPS location. Opening hours and availability can change.</p>
@if($unavailable)<p role="status" class="border rounded-xl p-6">Live venue information is temporarily unavailable. Please try again shortly.</p>
@elseif(empty($places))<p class="border rounded-xl p-6">No places were returned for this area. Try another neighbourhood or use the location controls on the home page.</p>
@else
<div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6">@foreach($places as $place)
<article class="page-card border rounded-xl overflow-hidden">
@if(!empty($place['photo_url']) && empty($place['photo_is_placeholder']))<img class="w-full h-48 object-cover" src="{{ $place['photo_url'] }}" alt="{{ $place['name'] }}" loading="lazy" width="800" height="480">@endif
@if((empty($place['photo_url']) || !empty($place['photo_is_placeholder'])) && !empty($place['map_preview_url']))
<div class="relative min-h-48 bg-neutral-900 flex items-center justify-center" data-place-map-frame>
<img class="w-full h-48 object-cover" data-src="{{ $place['map_preview_url'] }}" alt="Street map near {{ $place['name'] }}" width="600" height="360" data-place-map hidden>
<p class="p-5 text-center text-sm text-gray-300" data-place-map-placeholder>Open the venue map below for its location.</p>
<span class="absolute top-3 left-3 bg-black/80 text-white text-xs px-2 py-1" data-place-map-label>Map preview</span>
</div>
<p class="text-[10px] px-5 pt-2 text-gray-500"><a href="https://www.geoapify.com/" rel="noopener noreferrer">Powered by Geoapify</a> · <a href="https://www.openstreetmap.org/copyright" rel="noopener noreferrer">© OpenStreetMap contributors</a></p>
@endif
<div class="p-5"><p class="text-xs uppercase text-gray-500">{{ $place['category']==='lodging'?'Short stay':$place['category'] }} · {{ $place['distance_km'] }} km</p><h2 class="text-xl font-semibold mt-2">{{ $place['name'] }}</h2><p class="mt-2 text-sm text-gray-500">{{ $place['address'] }}</p>@if($place['rating']!==null)<p class="mt-3 text-sm">★ {{ $place['rating'] }} · {{ $place['user_ratings_total']??0 }} reviews</p>@endif<a class="inline-block mt-4 underline" href="{{ $place['maps_url'] }}" target="_blank" rel="noopener noreferrer">View on map <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="display:inline-block;vertical-align:middle;margin-left:6px"><path d="M7 17 17 7M7 7h10v10"/></svg></a>
@foreach($place['photo_attributions']??[] as $credit)<p class="text-xs mt-3 text-gray-500">@if(is_array($credit))Photo: <a href="{{ $credit['uri']??$place['maps_url'] }}" target="_blank" rel="noopener noreferrer">{{ $credit['displayName']??'Google Maps contributor' }}</a>@else{{ strip_tags($credit) }}@endif</p>@endforeach
</div></article>@endforeach</div>
@endif
@else
<div class="places-area-index">@foreach($areas as $slug=>$name)<a href="{{ route('places.area',$slug) }}">{{ $name }} <span>EXPLORE <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="display:inline-block;vertical-align:middle;margin-left:6px"><path d="M7 17 17 7M7 7h10v10"/></svg></span></a>@endforeach</div>
@if(!empty($cityGuides))
<h2 class="text-2xl font-semibold mt-10 mb-4">Event calendars around the world</h2>
<p class="max-w-3xl mb-6">Explore cities with at least three approved upcoming events. The calendar changes as new announcements are approved.</p>
<div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
@foreach($cityGuides as $guide)
<a class="page-card border rounded-xl px-5 py-4" href="{{ route('places.city', [$guide['country_code'], $guide['slug']]) }}">
<span class="font-semibold">{{ $guide['city'] }}, {{ $guide['country_name'] }}</span>
<span class="block text-sm mt-1">{{ $guide['events'] }} upcoming events</span>
</a>
@endforeach
</div>
@endif
<h2 class="text-2xl font-semibold mt-10 mb-4">Build your day or night around a place</h2><p class="max-w-3xl text-gray-500">Start with a city or neighbourhood, compare nearby venues, and check current details with the venue before visiting. Hotels and short stays are discovery listings; this directory does not show room inventory or Airbnb booking availability.</p>
@endif
<div class="mt-12 border-t pt-8"><h2 class="text-2xl font-semibold mb-4">Keep exploring the Trybe</h2><div class="flex flex-wrap gap-5"><a class="underline" href="{{ route('events.index') }}">Find events in Ghana</a><a class="underline" href="{{ route('news.index') }}">Read entertainment news</a><a class="underline" href="{{ route('home') }}#places">Explore with your location</a></div></div>
</section>
@endsection
@section('scripts')
<script src="{{ asset('js/places-map-fallback.js') }}?v={{ filemtime(public_path('js/places-map-fallback.js')) }}" defer></script>
@endsection
