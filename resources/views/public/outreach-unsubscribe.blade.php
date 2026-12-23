@extends('layouts.auth')
@section('title', 'Email preferences')
@section('content')
<section class="lunar-panel p-6 space-y-5" aria-labelledby="email-preferences-title">
 <h2 id="email-preferences-title" class="text-3xl">Email preferences</h2>
 @if($done)
 <p role="status">You’ve opted out of business outreach from 9YT !TRYBE°. You won’t receive further outreach or follow-ups.</p>
 @else
 <p>Would you like to stop business outreach emails from 9YT !TRYBE°?</p>
 <form method="POST" action="{{ $action }}">@csrf<button type="submit" class="glass-btn-primary min-h-11 w-full">Stop outreach emails</button></form>
 @endif
</section>
@endsection
