@extends('layouts.company')

@section('title', 'Attendees - ' . $event->title)

@section('content')
<div class="py-12">
    <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">
        <!-- Header -->
        <div class="mb-6">
            <nav class="text-sm mb-4">
                <a href="{{ route('organization.events.index') }}" class="text-indigo-600 hover:text-indigo-800">Events</a>
                <span class="mx-2 text-gray-400">/</span>
                <a href="{{ route('organization.events.show', $event) }}" class="text-indigo-600 hover:text-indigo-800">{{ Str::limit($event->title, 30) }}</a>
                <span class="mx-2 text-gray-400">/</span>
                <span class="text-gray-600">Attendees</span>
            </nav>
            <div class="flex justify-between items-center">
                <div>
                    <x-lunar-detail-heading>Attendees</x-lunar-detail-heading>
                    <p class="mt-2 text-gray-600" data-user-content>{{ $event->title }}</p>
                </div>
                <a href="{{ route('organization.events.attendees.export', $event) }}"
                   class="px-4 py-2 bg-green-600 text-white rounded-lg font-semibold hover:bg-green-700 transition">
                    <svg stroke-width="1.5" class="w-5 h-5 inline mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/>
                    </svg>
                    Export CSV
                </a>
            </div>
        </div>

        <!-- Stats -->
        <div class="grid grid-cols-1 md:grid-cols-{{ $event->transportation_enabled ? '4' : '3' }} gap-6 mb-6">
            <div class="lunar-panel bg-white rounded-lg shadow-md p-6">
                <div class="flex items-center justify-between">
                    <div>
                        <p class="text-sm text-gray-600">Total Attendees</p>
                        <p class="text-3xl font-bold text-gray-900">{{ $stats['total_attendees'] }}</p>
                    </div>
                    <div class="p-3 bg-blue-100 rounded-lg">
                        <svg stroke-width="1.5" class="w-8 h-8 text-blue-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm6 3a2 2 0 11-4 0 2 2 0 014 0zM7 10a2 2 0 11-4 0 2 2 0 014 0z"/>
                        </svg>
                    </div>
                </div>
            </div>

            @if($event->transportation_enabled)
            <div class="bg-cyan-50 border border-cyan-200 rounded-lg shadow-md p-6">
                <div class="flex items-center justify-between">
                    <div>
                        <p class="text-sm text-cyan-800">Transport Reservations</p>
                        <p class="text-3xl font-bold text-cyan-950">{{ $stats['transport_reserved'] }}</p>
                        <p class="mt-1 text-xs text-cyan-700">{{ $stats['transport_badges'] }} badge{{ $stats['transport_badges'] === 1 ? '' : 's' }} scheduled</p>
                    </div>
                    <div class="p-3 bg-cyan-100 rounded-lg"><svg stroke-width="1.5" class="w-8 h-8 text-cyan-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M8 16l2.879-2.879a3 3 0 014.242 0L16 14m-6 2h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg></div>
                </div>
            </div>
            @endif

            <div class="lunar-panel bg-white rounded-lg shadow-md p-6">
                <div class="flex items-center justify-between">
                    <div>
                        <p class="text-sm text-gray-600">Checked In</p>
                        <p class="text-3xl font-bold text-green-600">{{ $stats['checked_in'] }}</p>
                    </div>
                    <div class="p-3 bg-green-100 rounded-lg">
                        <svg stroke-width="1.5" class="w-8 h-8 text-green-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/>
                        </svg>
                    </div>
                </div>
            </div>

            <div class="lunar-panel bg-white rounded-lg shadow-md p-6">
                <div class="flex items-center justify-between">
                    <div>
                        <p class="text-sm text-gray-600">Not Checked In</p>
                        <p class="text-3xl font-bold text-gray-900">{{ $stats['not_checked_in'] }}</p>
                    </div>
                    <div class="lunar-panel p-3 bg-gray-100 rounded-lg">
                        <svg stroke-width="1.5" class="w-8 h-8 text-gray-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/>
                        </svg>
                    </div>
                </div>
            </div>
        </div>

        <!-- Attendees Table -->
        <div class="lunar-panel bg-white rounded-lg shadow-md overflow-hidden">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200">
                    <thead class="bg-gray-50">
                        <tr>
                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Attendee</th>
                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Ticket</th>
                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Ticket Code</th>
                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Price</th>
                            @if($event->transportation_enabled)<th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Transport</th>@endif
                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Status</th>
                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="bg-white divide-y divide-gray-200">
                        @forelse($attendees as $attendee)
                        <tr>
                            <td class="px-6 py-4 whitespace-nowrap">
                                <div class="text-sm font-medium text-gray-900">{{ $attendee->attendee_name }}</div>
                                <div class="text-sm text-gray-500">{{ $attendee->attendee_email }}</div>
                                @if($attendee->attendee_phone)
                                <div class="text-sm text-gray-500">{{ $attendee->attendee_phone }}</div>
                                @endif
                            </td>
                            <td class="px-6 py-4 whitespace-nowrap">
                                <div class="text-sm text-gray-900">{{ $attendee->ticket->name ?? 'N/A' }}</div>
                                <div class="text-xs text-gray-500">Order: {{ $attendee->order->order_number ?? 'N/A' }}</div>
                            </td>
                            <td class="px-6 py-4 whitespace-nowrap">
                                <div class="text-sm font-mono font-bold text-indigo-600">{{ $attendee->ticket_code }}</div>
                            </td>
                            <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-900">
                                {{ formatPrice($attendee->price_paid) }}
                            </td>
                            @if($event->transportation_enabled)
                            <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-900">
                                @if($attendee->transport_reserved)
                                <span class="font-semibold text-cyan-800">Badge {{ $attendee->transport_badge_number }}</span><br><span class="text-xs text-cyan-700">Seat {{ $attendee->transport_seat_number }}</span>
                                @else
                                <span class="text-gray-400">Own transport</span>
                                @endif
                            </td>
                            @endif
                            <td class="px-6 py-4 whitespace-nowrap">
                                @if($attendee->checked_in)
                                <span class="px-2 inline-flex text-xs leading-5 font-semibold rounded-full bg-green-100 text-green-800">
                                    Checked In
                                </span>
                                @else
                                <span class="px-2 inline-flex text-xs leading-5 font-semibold rounded-full bg-gray-100 text-gray-800">
                                    Not Checked In
                                </span>
                                @endif
                            </td>
                            <td class="px-6 py-4 whitespace-nowrap text-sm font-medium">
                                @if(!$attendee->checked_in)
                                <form action="{{ route('organization.events.attendees.check-in', [$event, $attendee]) }}" method="POST" class="inline">
                                    @csrf
                                    <button type="submit" class="text-indigo-600 hover:text-indigo-900">Check In</button>
                                </form>
                                @else
                                <span class="text-gray-400">Checked in {{ $attendee->checked_in_at->diffForHumans() }}</span>
                                @endif
                            </td>
                        </tr>
                        @empty
                        <tr>
                            <td colspan="{{ $event->transportation_enabled ? 7 : 6 }}" class="px-6 py-12 text-center">
                                <svg stroke-width="1.5" class="mx-auto h-12 w-12 text-gray-400 mb-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm6 3a2 2 0 11-4 0 2 2 0 014 0zM7 10a2 2 0 11-4 0 2 2 0 014 0z"/>
                                </svg>
                                <p class="text-gray-500">No attendees yet</p>
                            </td>
                        </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            @if($attendees->hasPages())
            <div class="px-6 py-4 border-t border-gray-200">
                {{ $attendees->links() }}
            </div>
            @endif
        </div>
    </div>
</div>
@endsection
