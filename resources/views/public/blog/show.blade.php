@extends('layouts.app')
@php
$description = Str::limit(strip_tags($article->meta_description ?: $article->description ?: $article->content), 155);
$pageTitle = $article->meta_title ?: $article->title . ' | 9YT !TRYBE°';
$sourceHost = strtolower(parse_url($article->source_url ?? '', PHP_URL_HOST) ?: '');
$owned = !$sourceHost || in_array($sourceHost, [strtolower(request()->getHost()), strtolower(parse_url(config('app.url'), PHP_URL_HOST) ?: ''), '9yttrybe.com', 'www.9yttrybe.com'], true);
$canonical = $owned ? route('blog.show', $article->slug) : $article->source_url;
$indexable = $owned && app(\App\Services\SEO\BlogIndexability::class)->indexable($article);
@endphp
@section('title', $pageTitle)
@section('meta_description', $description)
@section('canonical', $canonical)
@section('og_type', 'article')
@section('og_title', $pageTitle)
@section('og_description', $description)
@section('og_image', $article->image_url ?: asset('ui/logo/wordmark-share.png'))
@if(!$indexable) @section('meta_robots', 'noindex, follow') @endif
@push('head')
@php
$schema = ['@context'=>'https://schema.org','@type'=>'BlogPosting','headline'=>$article->title,'description'=>$description,'mainEntityOfPage'=>$canonical,'datePublished'=>$article->published_at?->toIso8601String(),'dateModified'=>$article->updated_at?->toIso8601String(),'publisher'=>['@type'=>'Organization','name'=>'9YT !TRYBE°','url'=>route('home')]];
if ($article->author && $article->author !== 'AI') $schema['author'] = ['@type'=>$article->author === '9YT !TRYBE°' ? 'Organization' : 'Person','name'=>$article->author];
if ($article->image_url) $schema['image'] = [$article->image_url];
$breadcrumbs = ['@context'=>'https://schema.org','@type'=>'BreadcrumbList','itemListElement'=>[['@type'=>'ListItem','position'=>1,'name'=>'Home','item'=>route('home')],['@type'=>'ListItem','position'=>2,'name'=>'Stories & guides','item'=>route('blog.index')],['@type'=>'ListItem','position'=>3,'name'=>$article->title,'item'=>$canonical]]];
@endphp
@if($owned)<script type="application/ld+json">{!! json_encode(array_filter($schema), JSON_UNESCAPED_SLASHES|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) !!}</script>@endif
<script type="application/ld+json">{!! json_encode($breadcrumbs, JSON_UNESCAPED_SLASHES|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) !!}</script>
@endpush
@section('content')
<article class="trybe-story max-w-4xl mx-auto px-5 py-10">
    <nav aria-label="Breadcrumb" class="text-sm mb-8"><a href="{{ route('home') }}">Home</a> / <a href="{{ route('blog.index') }}">Stories & guides</a></nav>
    <header class="mb-8"><p class="ticket-micro">{{ strtoupper($article->category ?: 'THE TRYBE JOURNAL') }}</p><x-lunar-detail-heading>{{ $article->title }}</x-lunar-detail-heading>
    <p class="text-sm text-gray-500 mt-5">{{ $article->author === 'AI' ? '9YT !TRYBE° · AI-assisted' : ($article->author ?: '9YT !TRYBE°') }}@if($article->published_at) · <time datetime="{{ $article->published_at->toIso8601String() }}">{{ $article->published_at->format('j F Y') }}</time>@endif</p></header>
    @if($article->image_url)<img src="{{ $article->image_url }}" alt="{{ $article->title }}" class="w-full h-auto mb-8" loading="lazy">@endif
    <div class="story-reading-stage">
        <div class="story-glass-sky" aria-hidden="true"><span class="story-glass-moon"></span><span class="story-glass-crescent"></span><span class="story-glass-orbit"></span><i class="story-glass-star">✦</i><i class="story-glass-star story-glass-star-small">✦</i></div>
    <div class="lunar-panel story-reading-panel">
        @if($article->description)<p class="story-summary">{{ strip_tags($article->description) }}</p>@endif
        @if($owned)
            @foreach(preg_split('/\R\s*\R/u', strip_tags($article->content ?? '')) as $paragraph)
                @if(trim($paragraph) !== '')
                    @if($article->category === 'organizer-guides' && mb_strlen(trim($paragraph)) < 100 && !preg_match('/[.!?]$/u', trim($paragraph)) && !str_contains($paragraph, 'http'))
                        <h2 class="story-section-title">{{ trim($paragraph) }}</h2>
                    @else
                    @php
                    $safeText = e(trim($paragraph));
                    $linkedText = preg_replace_callback('~https?://[^\s<>]+~u', function ($match) {
                        $url = html_entity_decode($match[0], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                        $url = rtrim($url, '.,;)');
                        return '<a href="'.e($url).'" rel="noopener noreferrer">'.e($url).'</a>';
                    }, $safeText);
                    @endphp
                    <p class="story-paragraph">{!! nl2br($linkedText) !!}</p>
                    @endif
                @endif
            @endforeach
        @else
            <p class="story-paragraph"><a href="{{ $article->source_url }}" target="_blank" rel="noopener noreferrer">Read the original story at {{ $article->source_name ?: 'the publisher' }} <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="display:inline-block;vertical-align:middle;margin-left:6px;flex-shrink:0"><path d="M7 17 17 7M7 7h10v10"/></svg></a></p>
        @endif
    </div>
    </div>
    <nav aria-label="Keep exploring" class="story-discovery"><a href="{{ route('events.index') }}">Find events <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="display:inline-block;vertical-align:middle;margin-left:6px;flex-shrink:0"><path d="M7 17 17 7M7 7h10v10"/></svg></a><a href="{{ route('places.index') }}">Explore places <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="display:inline-block;vertical-align:middle;margin-left:6px;flex-shrink:0"><path d="M7 17 17 7M7 7h10v10"/></svg></a><a href="{{ route('news.index') }}">Entertainment & fashion news <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="display:inline-block;vertical-align:middle;margin-left:6px;flex-shrink:0"><path d="M7 17 17 7M7 7h10v10"/></svg></a></nav>
    @if($related->isNotEmpty())<section class="mt-12"><h2 class="text-2xl font-semibold mb-5">Keep reading</h2><div class="grid sm:grid-cols-3 gap-5">@foreach($related as $story)<a class="lunar-panel p-5 border" href="{{ route('blog.show', $story->slug) }}"><p class="ticket-micro">{{ $story->category ?: 'JOURNAL' }}</p><h3 class="text-xl mt-3">{{ $story->title }}</h3></a>@endforeach</div></section>@endif
</article>
@endsection
