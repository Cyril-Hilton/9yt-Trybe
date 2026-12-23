@extends('layouts.app')

@section('title', 'Event Gallery - 9yt !Trybe')
@section('meta_title', 'Event Gallery, Photos & Highlights | 9yt !Trybe')
@section('meta_description', 'Explore event photos, community highlights, fashion, nightlife, and memorable experiences from 9yt !Trybe.')

@if(isset($isEmpty) && $isEmpty)
@section('meta_robots', 'noindex, follow')
@endif


@push('head')
<link rel="stylesheet" href="{{ asset('css/lunar-gallery.css') }}?v={{ filemtime(public_path('css/lunar-gallery.css')) }}">
@endpush

@section('content')
<div x-data="{ activeTab: 'new' }" class="lunar-gallery page-collection min-h-screen bg-gradient-to-br from-gray-50 to-gray-100 dark:from-gray-900 dark:via-gray-800 dark:to-gray-900 py-12">
    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
        <!-- Hero Section -->
        <div class="text-center mb-12">
            <x-lunar-page-heading eyebrow="03 / MOMENTS WE KEEP" lead="NIGHTS" outline="WORTH" tail="REMEMBERING." description="Real moments. Real people. Explore the photos and stories from the Trybe." />

        </div>

        <div class="gallery-index-bar"><p>THE VISUAL ARCHIVE / AFTER DARK</p><span x-text="activeTab === 'new' ? '{{ $newEvents->count() }} MOMENTS' : activeTab === 'old' ? '{{ $oldEvents->count() }} MOMENTS' : '{{ $magazineImages->count() }} MOMENTS'"></span></div>
        <nav class="gallery-tabs" aria-label="Gallery collections">
            <button type="button" :aria-pressed="activeTab === 'new'" @click="activeTab = 'new'"><span>01</span> Latest Moments</button>
            <button type="button" :aria-pressed="activeTab === 'old'" @click="activeTab = 'old'"><span>02</span> Past Events</button>
            <button type="button" :aria-pressed="activeTab === 'magazine'" @click="activeTab = 'magazine'"><span>03</span> Photo Magazine</button>
        </nav>

        <!-- Latest Moments Tab -->
        <div x-show="activeTab === 'new'" class="gallery-grid">
            @forelse($newEvents as $image)
            <div class="gallery-moment group">
                <img src="{{ $image->image_url }}" alt="{{ $image->title }}" loading="lazy" decoding="async" class="gallery-photo">
                <div class="gallery-caption">
                    <p class="gallery-photo-title">{{ $image->title }}</p>
                </div>
            </div>
            @empty
            <div class="gallery-empty"><span class="gallery-empty-orbit" aria-hidden="true"></span><p class="gallery-microcopy">THE ARCHIVE IS STILL OPEN</p><h2>More nights.<br>More memories.</h2><p>Photos will appear here when new moments are published.</p><a href="{{ route('events.index') }}">Find your next night <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="display:inline-block;vertical-align:middle;margin-left:6px;flex-shrink:0"><path d="M7 17 17 7M7 7h10v10"/></svg></a></div>
            @endforelse
        </div>

        <!-- Past Events Tab -->
        <div x-show="activeTab === 'old'" x-cloak class="gallery-grid">
            @forelse($oldEvents as $image)
            <div class="gallery-moment group">
                <img src="{{ $image->image_url }}" alt="{{ $image->title }}" loading="lazy" decoding="async" class="gallery-photo">
                <div class="gallery-caption">
                    <p class="gallery-photo-title">{{ $image->title }}</p>
                </div>
            </div>
            @empty
            <div class="gallery-empty"><span class="gallery-empty-orbit" aria-hidden="true"></span><p class="gallery-microcopy">THE ARCHIVE IS STILL OPEN</p><h2>More nights.<br>More memories.</h2><p>Photos will appear here when new moments are published.</p><a href="{{ route('events.index') }}">Find your next night <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="display:inline-block;vertical-align:middle;margin-left:6px;flex-shrink:0"><path d="M7 17 17 7M7 7h10v10"/></svg></a></div>
            @endforelse
        </div>

        <!-- Magazine Tab -->
        <div x-show="activeTab === 'magazine'" x-cloak class="gallery-grid">
            @forelse($magazineImages as $image)
            <div class="gallery-moment group">
                <img src="{{ $image->image_url }}" alt="{{ $image->title }}" loading="lazy" decoding="async" class="gallery-photo">
                <div class="gallery-caption">
                    <p class="gallery-photo-title">{{ $image->title }}</p>
                </div>
            </div>
            @empty
            <div class="gallery-empty"><span class="gallery-empty-orbit" aria-hidden="true"></span><p class="gallery-microcopy">THE ARCHIVE IS STILL OPEN</p><h2>More nights.<br>More memories.</h2><p>Photos will appear here when new moments are published.</p><a href="{{ route('events.index') }}">Find your next night <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="display:inline-block;vertical-align:middle;margin-left:6px;flex-shrink:0"><path d="M7 17 17 7M7 7h10v10"/></svg></a></div>
            @endforelse
        </div>
    </div>
</div>
@endsection
