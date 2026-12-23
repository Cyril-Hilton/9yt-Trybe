@extends('layouts.company')

@section('title', 'Events')

@section('content')
<div class="py-12">
    <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">
        <!-- Header -->
        <div class="mb-6">
            <div class="flex flex-col sm:flex-row sm:justify-between sm:items-center gap-4 mb-4">
                <div>
                    <x-lunar-detail-heading>Events</x-lunar-detail-heading>
                    <p class="mt-2 text-sm sm:text-base text-gray-600 dark:text-gray-400">Manage your events and track performance</p>
                </div>
                <a href="{{ route('organization.events.create') }}" class="inline-flex items-center justify-center px-4 sm:px-6 py-2.5 sm:py-3 bg-gradient-to-r from-indigo-600 to-purple-600 text-white rounded-lg font-semibold hover:from-indigo-700 hover:to-purple-700 transition shadow-lg text-sm sm:text-base whitespace-nowrap">
                    <svg stroke-width="1.5" class="w-4 h-4 sm:w-5 sm:h-5 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 6v6m0 0v6m0-6h6m-6 0H6"/>
                    </svg>
                    Create Event
                </a>
            </div>

            <!-- Quick Links -->
            <div class="flex flex-wrap gap-3">
                <a href="{{ route('organization.finance.payouts') }}" class="lunar-finance-link inline-flex items-center px-4 py-2 bg-white border border-gray-300 rounded-lg text-sm font-medium text-gray-700 hover:bg-gray-50 transition">
                    <svg stroke-width="1.5" class="w-4 h-4 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M4 7h16v13H4zM4 11h16M8 4h8M12 14v3m-2-2 2 2 2-2"/>
                    </svg>
                    Payouts
                </a>
                <a href="{{ route('organization.finance.invoices') }}" class="lunar-finance-link inline-flex items-center px-4 py-2 bg-white border border-gray-300 rounded-lg text-sm font-medium text-gray-700 hover:bg-gray-50 transition">
                    <svg stroke-width="1.5" class="w-4 h-4 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2"/>
                    </svg>
                    Invoices
                </a>
                <a href="{{ route('organization.finance.bank-accounts') }}" class="lunar-finance-link inline-flex items-center px-4 py-2 bg-white border border-gray-300 rounded-lg text-sm font-medium text-gray-700 hover:bg-gray-50 transition">
                    <svg stroke-width="1.5" class="w-4 h-4 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M3 10h18M7 15h1m4 0h1m-7 4h12a3 3 0 003-3V8a3 3 0 00-3-3H6a3 3 0 00-3 3v8a3 3 0 003 3z"/>
                    </svg>
                    Bank Accounts
                </a>
                <a href="{{ route('events.index') }}" target="_blank" class="lunar-finance-link inline-flex items-center px-4 py-2 bg-white border border-gray-300 rounded-lg text-sm font-medium text-gray-700 hover:bg-gray-50 transition">
                    <svg stroke-width="1.5" class="w-4 h-4 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/>
                        <path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/>
                    </svg>
                    View Public Events
                </a>
            </div>
        </div>

        <!-- Tabs -->
        <div class="border-b border-gray-200 mb-6">
            <nav class="lunar-event-status-tabs -mb-px flex space-x-8">
                <a href="?status=all" class="@if(request('status', 'all') === 'all') border-indigo-500 text-indigo-600 @else border-transparent text-gray-500 hover:text-gray-700 hover:border-gray-300 @endif whitespace-nowrap py-4 px-1 border-b-2 font-medium text-sm">
                    All Events
                </a>
                <a href="?status=draft" class="@if(request('status') === 'draft') border-indigo-500 text-indigo-600 @else border-transparent text-gray-500 hover:text-gray-700 hover:border-gray-300 @endif whitespace-nowrap py-4 px-1 border-b-2 font-medium text-sm">
                    Drafts
                </a>
                <a href="?status=pending" class="@if(request('status') === 'pending') border-indigo-500 text-indigo-600 @else border-transparent text-gray-500 hover:text-gray-700 hover:border-gray-300 @endif whitespace-nowrap py-4 px-1 border-b-2 font-medium text-sm">
                    Pending Approval
                </a>
                <a href="?status=approved" class="@if(request('status') === 'approved') border-indigo-500 text-indigo-600 @else border-transparent text-gray-500 hover:text-gray-700 hover:border-gray-300 @endif whitespace-nowrap py-4 px-1 border-b-2 font-medium text-sm">
                    Live
                </a>
                <a href="?status=rejected" class="@if(request('status') === 'rejected') border-indigo-500 text-indigo-600 @else border-transparent text-gray-500 hover:text-gray-700 hover:border-gray-300 @endif whitespace-nowrap py-4 px-1 border-b-2 font-medium text-sm">
                    Rejected
                </a>
            </nav>
        </div>

        @if($events->count() > 0)
        <!-- Events Grid -->
        <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6">
            @foreach($events as $event)
            <div class="lunar-panel bg-white rounded-lg shadow-md overflow-hidden hover:shadow-xl transition">
                <!-- Event Image -->
                <div class="relative bg-gradient-to-br from-indigo-500 to-purple-600 overflow-hidden">
                    @if($event->banner_image)
                    <img src="{{ $event->banner_url }}" alt="{{ $event->title }}" class="w-full h-auto">
                    @else
                    <div class="absolute inset-0 flex items-center justify-center">
                        <svg stroke-width="1.5" class="w-16 h-16 text-white opacity-50" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/>
                        </svg>
                    </div>
                    @endif

                    <!-- Status Badge -->
                    <span class="absolute top-3 right-3 px-3 py-1 text-xs font-bold rounded-full shadow-lg
                        @if($event->status === 'approved') bg-green-500 text-white
                        @elseif($event->status === 'pending') bg-yellow-500 text-white
                        @elseif($event->status === 'rejected') bg-red-500 text-white
                        @else bg-gray-500 text-white
                        @endif">
                        {{ ucfirst($event->status) }}
                    </span>
                </div>

                <!-- Event Details -->
                <div class="p-5">
                    <h3 class="text-lg font-bold text-gray-900 mb-2 line-clamp-2" data-user-content>{{ $event->title }}</h3>

                    <div class="flex items-center text-sm text-gray-600 mb-2">
                        <svg stroke-width="1.5" class="w-4 h-4 mr-2 text-indigo-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/>
                        </svg>
                        {{ $event->start_date->format('M j, Y') }}
                    </div>

                    <!-- Stats -->
                    <div class="grid grid-cols-3 gap-2 mb-4 text-xs text-gray-600">
                        <div class="text-center">
                            <div class="font-bold text-gray-900">{{ $event->views_count }}</div>
                            <div>Views</div>
                        </div>
                        <div class="text-center">
                            <div class="font-bold text-gray-900">{{ $event->tickets_sold }}</div>
                            <div>Sold</div>
                        </div>
                        <div class="text-center">
                            <div class="font-bold text-indigo-600">{{ formatPrice($event->total_revenue) }}</div>
                            <div>Revenue</div>
                        </div>
                    </div>

                    <!-- Actions -->
                    <div class="flex space-x-2">
                        <a href="{{ route('organization.events.show', $event) }}" class="flex-1 px-3 py-2 bg-indigo-600 text-white text-sm font-medium rounded-lg hover:bg-indigo-700 transition text-center">
                            View
                        </a>
                        <a href="{{ route('organization.events.edit', $event) }}" class="flex-1 px-3 py-2 bg-gray-200 text-gray-700 text-sm font-medium rounded-lg hover:bg-gray-300 transition text-center">
                            Edit
                        </a>

                        @if($event->isDraft())
                        <form action="{{ route('organization.events.publish', $event) }}" method="POST" class="flex-1">
                            @csrf
                            <button type="submit" class="w-full px-3 py-2 bg-green-600 text-white text-sm font-medium rounded-lg hover:bg-green-700 transition">
                                Publish
                            </button>
                        </form>
                        @endif
                    </div>
                </div>
            </div>
            @endforeach
        </div>

        <!-- Pagination -->
        <div class="mt-6">
            {{ $events->links() }}
        </div>

        @else
        <!-- Empty State -->
        <div class="lunar-panel bg-white rounded-lg shadow-md p-12 text-center">
            <svg stroke-width="1.5" class="mx-auto h-24 w-24 text-gray-400 mb-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/>
            </svg>
            <h3 class="text-xl font-medium text-gray-900 mb-2">No events yet</h3>
            <p class="text-gray-600 mb-6">Create your first event to get started</p>
            <a href="{{ route('organization.events.create') }}" class="inline-flex items-center px-6 py-3 bg-gradient-to-r from-indigo-600 to-purple-600 text-white rounded-lg font-semibold hover:from-indigo-700 hover:to-purple-700 transition">
                <svg stroke-width="1.5" class="w-5 h-5 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 6v6m0 0v6m0-6h6m-6 0H6"/>
                </svg>
                Create Your First Event
            </a>
        </div>
        @endif
    </div>
</div>
@endsection
