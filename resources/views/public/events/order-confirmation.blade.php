<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ config('localization.languages.'.app()->getLocale().'.direction', 'ltr') }}">
<head>
<meta name="csrf-token" content="{{ csrf_token() }}">
<script defer src="{{ asset('js/ui-localization.js') }}?v={{ filemtime(public_path('js/ui-localization.js')) }}"></script>
<script src="{{ asset('js/lunar-theme.js') }}?v={{ filemtime(public_path('js/lunar-theme.js')) }}"></script>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Order Confirmed - {{ $order->event->title ?? 'Event' }}</title>
    <meta name="robots" content="noindex, nofollow">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
<link rel="stylesheet" href="{{ asset('css/app-night.css') }}?v={{ filemtime(public_path('css/app-night.css')) }}">
<link rel="stylesheet" href="{{ asset('css/lunar-system.css') }}?v={{ filemtime(public_path('css/lunar-system.css')) }}">
<link rel="stylesheet" href="{{ asset('css/lunar-chrome.css') }}?v={{ filemtime(public_path('css/lunar-chrome.css')) }}">
<link rel="stylesheet" href="{{ asset('css/lunar-pages.css') }}?v={{ filemtime(public_path('css/lunar-pages.css')) }}">
<link rel="stylesheet" href="{{ asset('css/landing-sky.css') }}?v={{ filemtime(public_path('css/landing-sky.css')) }}">
<link rel="stylesheet" href="{{ asset('css/app-sky.css') }}?v={{ filemtime(public_path('css/app-sky.css')) }}">
<link rel="stylesheet" href="{{ asset('css/lunar-booking.css') }}?v={{ filemtime(public_path('css/lunar-booking.css')) }}">
<link rel="stylesheet" href="{{ asset('css/lunar-controls.css') }}?v={{ filemtime(public_path('css/lunar-controls.css')) }}">

<link rel="stylesheet" href="{{ asset('css/lunar-theme.css') }}?v={{ filemtime(public_path('css/lunar-theme.css')) }}">
</head>
<body class="trybe-night lunar-standalone lunar-booking lunar-order-confirmation bg-gray-50">
@include('components.night-sky')
@include('components.lunar-shell')
    <div class="min-h-screen py-12">
        <div class="max-w-3xl mx-auto px-4 sm:px-6 lg:px-8">
            <!-- Success Message -->
            <div class="text-center mb-8">
                <div class="inline-flex items-center justify-center w-20 h-20 bg-green-100 rounded-full mb-4">
                    <svg stroke-width="1.5" class="w-12 h-12 text-green-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/>
                    </svg>
                </div>
                <x-lunar-detail-heading>Order Confirmed!</x-lunar-detail-heading>
                <p class="text-lg text-gray-600 mt-2">Your tickets have been sent to your email</p>
            </div>

            <!-- Order Details -->
            <div class="lunar-panel bg-white rounded-lg shadow-md p-6 mb-6">
                <div class="flex justify-between items-start mb-6">
                    <div>
                        <h2 class="text-xl font-bold text-gray-900">Order Details</h2>
                        <p class="text-sm text-gray-600 mt-1">Order #{{ $order->order_number }}</p>
                    </div>
                    <span class="px-3 py-1 bg-green-100 text-green-800 text-sm font-semibold rounded-full">
                        {{ ucfirst($order->payment_status) }}
                    </span>
                </div>

                <!-- Event Info -->
                <div class="border-b border-gray-200 pb-4 mb-4">
                    @if($order->event)
                    <h3 class="font-semibold text-gray-900 mb-2">{{ $order->event->title }}</h3>
                    <p class="text-sm text-gray-600">{{ $order->event->formatted_date }}</p>
                    <p class="text-sm text-gray-600">{{ $order->event->formatted_time }}</p>
                    @if($order->event->location_type === 'venue')
                    <p class="text-sm text-gray-600 mt-2">{{ $order->event->venue_name }}</p>
                    @elseif($order->event->location_type === 'online')
                    <p class="text-sm text-gray-600 mt-2">Online Event</p>
                    @endif
                    @else
                    <h3 class="font-semibold text-gray-900 mb-2">Event not found</h3>
                    @endif
                </div>

                <!-- Customer Info -->
                <div class="border-b border-gray-200 pb-4 mb-4">
                    <h3 class="font-semibold text-gray-900 mb-2">Contact Information</h3>
                    <p class="text-sm text-gray-600">{{ $order->customer_name }}</p>
                    <p class="text-sm text-gray-600">{{ $order->customer_email }}</p>
                    @if($order->customer_phone)
                    <p class="text-sm text-gray-600">{{ $order->customer_phone }}</p>
                    @endif
                </div>

                <!-- Tickets -->
                <div class="border-b border-gray-200 pb-4 mb-4">
                    <h3 class="font-semibold text-gray-900 mb-2">Your Tickets</h3>
                    <div class="space-y-3">
                        @foreach($order->attendees as $attendee)
                        <div class="lunar-panel bg-gray-50 rounded-lg p-4">
                            <div class="flex flex-col md:flex-row justify-between items-start md:items-center gap-4">
                                <div class="flex-1">
                                    <p class="font-semibold text-gray-900">{{ $attendee->ticket->name }}</p>
                                    <p class="text-sm text-gray-600 mt-1">Ticket Code: <span class="font-mono font-bold text-indigo-600">{{ $attendee->ticket_code }}</span></p>
                                    <p class="font-semibold text-gray-900 mt-2">{{ formatPrice($attendee->price_paid) }}</p>
                                    @if($attendee->transport_reserved)
                                    <p class="mt-2 inline-flex items-center rounded-full bg-cyan-100 px-3 py-1 text-xs font-semibold text-cyan-800">Transport Badge {{ $attendee->transport_badge_number }} · Seat {{ $attendee->transport_seat_number }}</p>
                                    @endif
                                </div>
                                <div class="flex flex-col items-center gap-2">
                                    <div class="lunar-panel bg-white p-2 rounded-lg border-2 border-gray-300">
                                        {!! \App\Support\TicketQrCode::svg($attendee->ticket_code, 120) !!}
                                    </div>
                                    <p class="text-xs text-gray-500">Scan to verify</p>
                                </div>
                            </div>
                        </div>
                        @endforeach
                    </div>
                </div>

                <!-- Pricing -->
                <div class="space-y-2">
                    <div class="flex justify-between text-sm">
                        <span class="text-gray-600">Subtotal</span>
                        <span class="font-semibold">{{ formatPrice($order->subtotal) }}</span>
                    </div>
                    @if($order->service_fee > 0)
                    <div class="flex justify-between text-sm">
                        <span class="text-gray-600">Service Fee</span>
                        <span class="font-semibold">{{ formatPrice($order->service_fee) }}</span>
                    </div>
                    @endif
                    @if($order->processing_fee > 0)
                    <div class="flex justify-between text-sm">
                        <span class="text-gray-600">Processing Fee</span>
                        <span class="font-semibold">{{ formatPrice($order->processing_fee) }}</span>
                    </div>
                    @endif
                    <div class="flex justify-between text-lg font-bold pt-2 border-t border-gray-200">
                        <span>Total Paid</span>
                        <span>{{ $order->formatted_total }}</span>
                    </div>
                </div>
            </div>

            <!-- Important Information -->
            <div class="bg-blue-50 border border-blue-200 rounded-lg p-6 mb-6">
                <h3 class="font-semibold text-blue-900 mb-2"> Check Your Email</h3>
                <p class="text-sm text-blue-800">
                    We've sent your tickets to <strong>{{ $order->customer_email }}</strong>.
                    Please check your inbox and spam folder.
                </p>
                @if($order->attendees->where('ticket.type', 'in_person')->count() > 0)
                <p class="text-sm text-blue-800 mt-3">
                    <strong>Important:</strong> Please present your ticket QR code at the event entrance for check-in.
                </p>
                @endif
            </div>

            <!-- Actions -->
            <div class="flex justify-center space-x-4">
                @if($order->event)
                <a href="{{ route('events.show', $order->event->slug) }}"
                   class="lunar-panel px-6 py-3 bg-white border-2 border-gray-300 text-gray-700 rounded-lg font-semibold hover:bg-gray-50 transition">
                    Back to Event
                </a>
                @endif
                <a href="{{ route('events.index') }}"
                   class="px-6 py-3 bg-gradient-to-r from-indigo-600 to-blue-600 text-white rounded-lg font-semibold hover:from-indigo-700 hover:to-blue-700 transition">
                    Browse More Events
                </a>
            </div>
        </div>
    </div>
<script src="{{ asset('js/app-night.js') }}" defer></script>
<script src="{{ asset('js/landing-sky.js') }}?v={{ filemtime(public_path('js/landing-sky.js')) }}" defer></script>
</body>
</html>
