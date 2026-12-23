@extends('layouts.app')
@php
$title=($article->meta_title ?: $article->title).' | 9yt !Trybe';
$description=\Illuminate\Support\Str::limit(strip_tags($article->meta_description ?: $article->description ?: $article->content),155);
$sourceHost=parse_url($article->source_url??'',PHP_URL_HOST);
$owned=!$sourceHost || in_array(strtolower($sourceHost),['9yttrybe.com','www.9yttrybe.com',strtolower(request()->getHost())],true);
$indexable=$owned && app(\App\Services\SEO\NewsIndexability::class)->indexable($article);
@endphp
@section('title',$title)
@section('meta_description',$description)
@section('og_title',$title)
@section('og_description',$description)
@section('og_type','article')
@section('og_image',$article->image_url ?: asset('ui/logo/wordmark-512.png'))
@section('twitter_title',$title)
@section('twitter_description',$description)
@section('twitter_image',$article->image_url ?: asset('ui/logo/wordmark-512.png'))
@section('canonical',$owned?url()->current():$article->source_url)
@if(!$indexable)@section('meta_robots','noindex, follow')@endif
@push('head')
@php
$schema=['@context'=>'https://schema.org','@type'=>'NewsArticle','headline'=>$article->title,'description'=>$description,'mainEntityOfPage'=>$owned?url()->current():$article->source_url,'datePublished'=>$article->published_at?->toIso8601String(),'dateModified'=>$article->updated_at?->toIso8601String(),'publisher'=>['@type'=>'Organization','name'=>'9yt !Trybe','url'=>route('home')]];
if($article->author)$schema['author']=['@type'=>($article->event_preview_status || $article->author === '9YT !TRYBE')?'Organization':'Person','name'=>$article->author];
if($article->image_url)$schema['image']=[$article->image_url];
@endphp
@if($indexable)<script type="application/ld+json">{!! json_encode(array_filter($schema),JSON_UNESCAPED_SLASHES|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) !!}</script>@endif
@endpush
@section('content')
<article class="max-w-3xl mx-auto px-5 py-12">
<nav aria-label="Breadcrumb" class="text-sm mb-8"><a href="{{ route('home') }}">Home</a> / <a href="{{ route('news.index') }}">Entertainment news</a></nav>
<x-lunar-detail-heading>{{ $article->title }}</x-lunar-detail-heading>
<p class="text-sm text-gray-500 mt-5">{{ $article->author ?: $article->source_name ?: '9yt !Trybe' }}@if($article->published_at) · <time datetime="{{ $article->published_at->toIso8601String() }}">{{ $article->published_at->format('j F Y') }}</time>@endif</p>
@if($article->image_url)<img class="w-full rounded-xl mt-8" src="{{ $article->image_url }}" alt="{{ $article->title }}" width="1200" height="800">@endif
<p class="text-lg mt-8 leading-relaxed">{{ strip_tags($article->description??'') }}</p>
@if($owned)
@php
$safeText=e(strip_tags($article->content??''));
$linkedText=preg_replace_callback('~https?://[^\s<>]+~u', function ($match) {
    $url=rtrim(html_entity_decode($match[0], ENT_QUOTES | ENT_HTML5, 'UTF-8'), '.,;)');
    return '<a class="underline" href="'.e($url).'" rel="noopener noreferrer">'.e($url).'</a>';
}, $safeText);
@endphp
<div class="mt-8 whitespace-pre-line leading-relaxed">{!! $linkedText !!}</div>
@else<p class="mt-8"><a class="underline" href="{{ $article->source_url }}" target="_blank" rel="noopener noreferrer">Read the original reporting at {{ $article->source_name ?: 'the publisher' }} <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="display:inline-block;vertical-align:middle;margin-left:6px;flex-shrink:0"><path d="M7 17 17 7M7 7h10v10"/></svg></a></p>@endif
@if($owned && $article->event_preview_status && is_array($article->source_event_facts))
@php($eventFacts=$article->source_event_facts)
<aside class="mt-8 border-t pt-6" aria-label="Verified event links">
<p class="text-sm text-gray-500">Event details checked against the official announcement from {{ $eventFacts['source_name'] ?? 'the organiser' }}.</p>
<div class="mt-4 flex flex-wrap gap-5">
<a class="underline" href="{{ $eventFacts['event_url'] }}">View event details</a>
<a class="underline" href="{{ route('news.index', ['scope' => 'event-previews']) }}">{{ __('View All') }} · 9YT !TRYBE event previews</a>
<a class="underline" href="{{ $eventFacts['source_url'] }}" target="_blank" rel="noopener noreferrer">Official event announcement</a>
@if(!empty($eventFacts['ticket_url']))<a class="underline" href="{{ $eventFacts['ticket_url'] }}" target="_blank" rel="noopener noreferrer">Official tickets</a>@endif
</div>
</aside>
@endif
<div class="mt-12 pt-7 border-t flex flex-wrap gap-5"><a class="underline" href="{{ route('events.index') }}">Discover events</a><a class="underline" href="{{ route('places.index') }}">Explore places</a><a class="underline" href="{{ route('news.index') }}">More entertainment news</a></div>
</article>
@endsection
