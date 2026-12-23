@extends('layouts.app')
@section('title', $previews ? '9YT !TRYBE event previews' : 'Entertainment & Fashion News - 9YT !TRYBE')
@section('meta_description','Daily music, film, television, fashion and entertainment stories from credited local and international sources.')
@if(request()->filled('q'))@section('meta_robots','noindex, follow')@endif
@if($previews)@section('canonical', $previews->url($previews->currentPage()))@endif
@push('head')
@if($previews)
<style>
    .news-search-form > .preview-search-fields {
        grid-template-columns: minmax(0, 1.4fr) minmax(0, 1fr) auto;
        align-items: end;
    }
    .preview-search-fields label { min-width: 0; font-size: 13px; }
    .preview-search-fields input { display: block; margin-top: 8px; }
    @media (max-width: 700px) {
        .news-search-form > .preview-search-fields { grid-template-columns: minmax(0, 1fr); }
    }
</style>
@endif
@php
$schema=['@context'=>'https://schema.org','@type'=>'CollectionPage','name'=>$previews ? '9YT !TRYBE event previews' : 'Entertainment News','url'=>$previews ? $previews->url($previews->currentPage()) : route('news.index'),'mainEntity'=>['@type'=>'ItemList','itemListElement'=>array_map(fn($a,$i)=>['@type'=>'ListItem','position'=>$i+1,'name'=>$a['title'],'url'=>$a['url']],$articles,array_keys($articles))]];

@endphp
<script type="application/ld+json">{!! json_encode($schema,JSON_UNESCAPED_SLASHES|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) !!}</script>
@endpush
@section('content')
<div class="news-edition page-collection">
@if($previews)
<x-lunar-page-heading eyebrow="9YT !TRYBE" lead="EVENT" tail="PREVIEWS." />
@else
<x-lunar-page-heading eyebrow="01 / DAILY CULTURE" lead="CULTURE" outline="IN" tail="MOTION." description="Music, film, television, fashion and the people shaping it. Your daily entertainment feed, from Ghana and around the world." />
@endif
@if($previews)
<form action="{{ route('news.index') }}" method="get" class="news-search-form lunar-panel" role="search" aria-label="Event previews">
    <input type="hidden" name="scope" value="event-previews">
    <div class="preview-search-fields">
        <label for="edition-search">Event or artist
            <input id="edition-search" name="q" type="search" value="{{ $query }}" maxlength="80" placeholder="Search event previews">
        </label>
        <label for="news-region">City or country
            <input id="news-region" name="location" type="search" value="{{ $location }}" maxlength="80" placeholder="Worldwide">
        </label>
        <button type="submit" class="glass-btn-primary glass-btn-md">Search</button>
    </div>
</form>
@else
<form action="{{ route('news.index') }}" method="get" class="news-search-form lunar-panel">
    <label for="news-search-query">Find entertainment & fashion stories</label>
    <div><input id="news-search-query" name="q" value="{{ $query }}" maxlength="80" placeholder="Artist, film, fashion or topic…" type="search"><button type="submit" class="glass-btn-primary glass-btn-md">Search worldwide <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="display:inline-block;vertical-align:middle;margin-left:6px;flex-shrink:0"><path d="M7 17 17 7M7 7h10v10"/></svg></button></div>
    <input type="hidden" name="expand" value="1">
    <p>English-language headlines with publisher links. Recent coverage depends on the available feed.</p>
</form>
@endif
@if(!empty($searchMessage))<p class="news-search-status" role="status">{{ $searchMessage }}</p>@endif
@if($query !== '')
    <a class="inline-flex min-h-11 items-center text-sm underline mb-5"
       href="{{ route('news.index', $previews ? array_filter(['scope' => 'event-previews', 'location' => $location], fn ($v) => $v !== '') : []) }}">
        {{ $previews ? 'Clear search' : 'Clear search and browse the latest feed' }}
    </a>
@endif
<div class="page-toolbar">
    <nav aria-label="News editions" class="flex gap-2 flex-wrap">
        @foreach(['for-you'=>'For You','local'=>'Local','international'=>'International','event-previews'=>'9YT !TRYBE event previews'] as $value=>$label)
            @php
                $editionLocation = $value === 'event-previews' && !$previews ? '' : $location;
                $params = array_filter(['scope' => $value, 'q' => $query, 'location' => $editionLocation], fn ($v) => $v !== '');
            @endphp
            <a href="{{ route('news.index', $params) }}" @if($scope===$value) aria-current="page" @endif>{{ $label }}</a>
        @endforeach
    </nav>
    @if(! $previews)
        <form method="get" action="{{ route('news.index') }}"><input type="hidden" name="scope" value="{{ $scope }}"><input type="hidden" name="location" value="{{ $location }}"><label for="edition-search" class="sr-only">Search entertainment news</label><input id="edition-search" name="q" value="{{ $query }}" placeholder="Search entertainment…"><button>Search <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="display:inline-block;vertical-align:middle;margin-left:6px;flex-shrink:0"><path d="M7 17 17 7M7 7h10v10"/></svg></button></form>
    @endif
</div>
@if($scope==='local')<form class="page-toolbar" method="get" action="{{ route('news.index') }}"><input type="hidden" name="scope" value="{{ $scope }}"><input type="hidden" name="q" value="{{ $query }}"><label for="news-region">Your news focus</label><input id="news-region" name="location" value="{{ $location }}" maxlength="80" placeholder="City or country"><button>Update <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="display:inline-block;vertical-align:middle;margin-left:6px;flex-shrink:0"><path d="M7 17 17 7M7 7h10v10"/></svg></button></form>@endif
<p class="mt-5 text-xs text-gray-500">Entertainment only · Credited publishers · Stories link to their original source.</p>
@if(empty($articles))<section class="events-empty mt-8"><p class="events-kicker">THE FEED IS TAKING SHAPE</p><h2 class="text-4xl">No stories in this selection.</h2><p class="mt-4">Try another edition or search. There’s more to discover across the city.</p><div class="page-toolbar"><a href="{{ route('news.index') }}">All entertainment <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="display:inline-block;vertical-align:middle;margin-left:6px;flex-shrink:0"><path d="M7 17 17 7M7 7h10v10"/></svg></a><a href="{{ route('places.index') }}">Explore places <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="display:inline-block;vertical-align:middle;margin-left:6px;flex-shrink:0"><path d="M7 17 17 7M7 7h10v10"/></svg></a></div></section>
@else<div class="news-edition-grid">@foreach($articles as $article)<article class="news-edition-card"><a href="{{ $article['url'] }}" target="_blank" rel="noopener noreferrer">@if(!empty($article['image']))<img data-media-fallback="news" src="{{ $article['image'] }}" alt="{{ $article['title'] }}" loading="{{ $loop->first?'eager':'lazy' }}">@else<div class="news-photo-missing">PUBLISHER PHOTO UNAVAILABLE</div>@endif</a><div><p class="news-source">{{ $article['source']??'Publisher' }} / ENTERTAINMENT</p><a href="{{ $article['url'] }}" target="_blank" rel="noopener noreferrer"><h2>{{ $article['title'] }}</h2></a><p>{{ Str::limit($article['description']??'',220) }}</p>@if(!empty($article['published_at']))<time datetime="{{ \Carbon\Carbon::parse($article['published_at'])->toIso8601String() }}">{{ \Carbon\Carbon::parse($article['published_at'])->format('d M Y') }}</time>@endif</div></article>@endforeach</div>@endif
@if($previews && $previews->hasPages())<div class="mt-8">{{ $previews->links() }}</div>@endif
<div class="page-toolbar mt-10"><a href="{{ route('events.index') }}">Find your next event <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="display:inline-block;vertical-align:middle;margin-left:6px;flex-shrink:0"><path d="M7 17 17 7M7 7h10v10"/></svg></a><a href="{{ route('places.index') }}">Go somewhere new <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="display:inline-block;vertical-align:middle;margin-left:6px;flex-shrink:0"><path d="M7 17 17 7M7 7h10v10"/></svg></a></div>
</div>
@endsection

@section('scripts')
<script src="{{ asset('js/media-fallback.js') }}?v={{ filemtime(public_path('js/media-fallback.js')) }}" defer></script>
@endsection
