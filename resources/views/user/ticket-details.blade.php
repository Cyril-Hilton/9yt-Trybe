@extends('layouts.app')
@section('title', 'Your Tickets - ' . $order->event->title)
@section('content')
<section class="ticket-wallet max-w-6xl mx-auto px-4 sm:px-6 py-8">
    <a class="ticket-back no-print" href="{{ route('user.tickets') }}">← My tickets</a>
    <header class="ticket-wallet-intro no-print">
        <p class="ticket-micro">YOUR TRYBE / ENTRY PASS</p>
        <h1>{{ $order->event->title }}</h1>
        <div class="ticket-order-line"><span>Order {{ $order->order_number }}</span><span class="ticket-status">{{ ucfirst($order->payment_status) }}</span></div>
    </header>
    <div class="ticket-wallet-layout">
        <div class="ticket-pass-list">
            @foreach($order->attendees as $index => $attendee)
            <article class="entry-pass premium-ticket-card lunar-panel">
                <div class="entry-pass-top"><x-brand-wordmark /><span class="ticket-micro">PASS {{ str_pad($index + 1, 2, '0', STR_PAD_LEFT) }}</span></div>
                <div class="entry-pass-main">
                    @if($order->event->banner_url)
                    <img class="entry-pass-art" src="{{ $order->event->banner_url }}" alt="{{ $order->event->title }}" loading="lazy">
                    @endif
                    <div class="entry-pass-info">
                        <p class="ticket-micro">{{ $attendee->ticket->name }}</p>
                        <h2>{{ $attendee->attendee_name }}</h2>
                        <p class="ticket-email">{{ $attendee->attendee_email }}</p>
                        <dl class="ticket-facts">
                            <div><dt>WHEN</dt><dd>{{ $order->event->formatted_date }}</dd></div>
                            <div><dt>WHERE</dt><dd>{{ $order->event->location_type === 'venue' ? $order->event->venue_name : ($order->event->location_type === 'online' ? 'Online event' : 'To be announced') }}</dd></div>
                        </dl>
                        @if($attendee->checked_in)<p class="ticket-status">Checked in</p>@endif
                    </div>
                </div>
                <div class="entry-pass-scan">
                    <div class="ticket-qr">{!! \App\Support\TicketQrCode::svg($attendee->ticket_code, 180) !!}</div>
                    <div><p class="ticket-micro">SCAN AT ENTRY</p><p class="ticket-code">{{ $attendee->ticket_code }}</p><p class="ticket-scan-help">Show this code to the ticket attendant. Keep your entry pass private.</p></div>
                </div>
            </article>
            @endforeach
        </div>
        <aside class="ticket-order-panel lunar-panel no-print">
            <p class="ticket-micro">ORDER / {{ $order->attendees->count() }} {{ Str::plural('TICKET', $order->attendees->count()) }}</p>
            <h2>Payment summary</h2>
            <dl class="ticket-payment">
                <div><dt>Subtotal</dt><dd>{{ formatPrice($order->subtotal) }}</dd></div>
                @if($order->service_fee > 0)<div><dt>Service fee</dt><dd>{{ formatPrice($order->service_fee) }}</dd></div>@endif
                @if($order->processing_fee > 0)<div><dt>Processing fee</dt><dd>{{ formatPrice($order->processing_fee) }}</dd></div>@endif
                <div class="ticket-total"><dt>{{ $order->payment_status === 'completed' ? 'Total paid' : 'Order total' }}</dt><dd>{{ formatPrice($order->total) }}</dd></div>
                <div><dt>Method</dt><dd>{{ ucfirst($order->payment_method ?? 'Not available') }}</dd></div>
                @if($order->paid_at)<div><dt>Paid on</dt><dd>{{ $order->paid_at->format('d M Y, g:i A') }}</dd></div>@endif
                @if($order->payment_reference)<div><dt>Reference</dt><dd>{{ $order->payment_reference }}</dd></div>@endif
            </dl>
            @if($order->event->location_type === 'venue' && $order->event->venue_address)
            <div class="ticket-venue"><p class="ticket-micro">VENUE ADDRESS</p><p>{{ $order->event->venue_address }}</p><a href="https://www.google.com/maps/search/?api=1&query={{ urlencode($order->event->venue_address) }}" target="_blank" rel="noopener noreferrer">Get directions <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="display:inline-block;vertical-align:middle;margin-left:6px;flex-shrink:0"><path d="M7 17 17 7M7 7h10v10"/></svg></a></div>
            @endif
            <div class="ticket-wallet-actions">
                <button type="button" class="glass-btn-primary glass-btn-md" onclick="downloadTicketPDF()">Download tickets (PDF) ↓</button>
                <a class="glass-btn-secondary glass-btn-md" href="{{ route('events.show', $order->event->slug) }}">View event <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="display:inline-block;vertical-align:middle;margin-left:6px;flex-shrink:0"><path d="M7 17 17 7M7 7h10v10"/></svg></a>
            </div>
        </aside>
    </div>
</section>
@endsection
@section('scripts')
<script>
function downloadTicketPDF() { window.print(); }
</script>
@endsection
