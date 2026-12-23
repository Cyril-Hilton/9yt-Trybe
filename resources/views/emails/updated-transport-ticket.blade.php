<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><title>Updated bus ticket</title>@include('emails.partials.lunar-style')
</head>
<body style="font-family:Arial,sans-serif;color:#1f2937;line-height:1.5;max-width:620px;margin:auto;padding:24px">
    <h1 style="color:#202127">Your updated bus ticket</h1>
    <p>Hello {{ $attendee->attendee_name }},</p>
    <p>The bus for <strong>{{ $event->title }}</strong> is now a <strong>15-seater</strong>. Your group has been kept together and your bus assignment has changed. Please use the updated badge and seat below; your existing ticket code remains valid.</p>
    <div style="border:1px solid #cbd5e1;border-radius: 2px;padding:20px;margin:20px 0">
        <p><strong>Passenger:</strong> {{ $attendee->attendee_name }}</p>
        <p><strong>Bus badge:</strong> {{ $attendee->transport_badge_number }}<br><strong>Seat:</strong> {{ $attendee->transport_seat_number }}</p>
        <p><strong>Ticket code:</strong> {{ $attendee->ticket_code }}</p>
        @if($qrCid)<p><img src="{{ $qrCid }}" alt="Your ticket QR code" width="220" height="220"></p>@endif
    </div>
    <p><strong>Pickup information:</strong> {{ $event->transport_pickup_details ?: 'Please contact the organizer for pickup details.' }}</p>
    <p>Keep this email and present your QR code or ticket code at check-in. If you booked with friends, each passenger receives their own updated ticket.</p>
    <p>Questions? Reply to this email.<br>9YT !TRYBE° Support</p>
</body>
</html>
