@extends('layouts.app')

@section('title', 'Shop - 9yt !Trybe Merch')
@section('meta_title', 'Shop 9yt !Trybe Merchandise & Event Essentials')
@section('meta_description', 'Shop official 9yt !Trybe merchandise and event essentials from trusted sellers.')

@if(isset($isEmpty) && $isEmpty)
@section('meta_robots', 'noindex, follow')
@endif


@push('head')
<link rel="stylesheet" href="{{ asset('css/lunar-shop.css') }}?v={{ filemtime(public_path('css/lunar-shop.css')) }}">
@endpush

@section('content')
<div class="lunar-shop-flow lunar-storefront min-h-screen py-12">
    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
        <x-lunar-page-heading eyebrow="02 / THE TRYBE STORE" lead="WEAR" outline="THE" tail="NIGHT." description="Official merchandise and event essentials. Make the vibe your own." />
        <div class="store-index"><span>THE AFTER DARK COLLECTION</span><span>{{ $products->total() }} ITEMS</span></div>
        <div class="store-grid">
            @forelse($products as $product)
            <a href="{{ route('shop.show', $product) }}" class="store-product">
                <div class="store-product-image">
                    @if($product->image_url)
                    <img src="{{ $product->image_url }}" alt="{{ $product->name }}" loading="lazy" decoding="async">
                    @else
                    <span class="store-image-placeholder">IMAGE COMING SOON</span>
                    @endif
                    @if($product->stock < 5 && $product->stock > 0)
                    <span class="store-stock">Only {{ $product->stock }} left</span>
                    @elseif($product->stock == 0)
                    <span class="store-stock">Sold out</span>
                    @endif
                </div>
                <div class="store-product-copy">
                    <h2 data-user-content>{{ $product->name }}</h2>
                    <p>{{ Str::limit($product->description, 110) }}</p>
                    <div><strong>{{ formatPrice($product->price) }}</strong><span class="store-view">View item <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="display:inline-block;vertical-align:middle;margin-left:6px;flex-shrink:0"><path d="M7 17 17 7M7 7h10v10"/></svg></span></div>
                </div>
            </a>
            @empty
            <section class="store-empty" aria-labelledby="store-empty-title">
                <div class="store-empty-art" aria-hidden="true"><img src="{{ asset('ui/lunar/realistic-moon-v2.webp') }}" alt="" width="200" height="200"><span></span></div>
                <p class="store-microcopy">THE NEXT DROP / ON THE HORIZON</p>
                <h2 id="store-empty-title">Good things.<br><span>After dark.</span></h2>
                <p>New merchandise will appear here when it is available.</p>
                <a href="{{ route('events.index') }}" class="store-explore">Explore the nights ahead <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="display:inline-block;vertical-align:middle;margin-left:6px;flex-shrink:0"><path d="M7 17 17 7M7 7h10v10"/></svg></a>
            </section>
            @endforelse
        </div>
        @if($products->hasPages())
        <div class="mt-8">{{ $products->links() }}</div>
        @endif
    </div>
</div>
@endsection
