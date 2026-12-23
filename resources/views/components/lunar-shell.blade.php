@php
$workspace = request()->is('admin*') ? 'CONTROL ROOM' : (request()->is('organization*') ? 'CREATOR STUDIO' : (request()->is('user*') ? 'YOUR TRYBE' : 'CITY / CULTURE / AFTER DARK'));
@endphp
<div class="lunar-shell-band">
    <a href="{{ route('home') }}" class="lunar-wordmark" aria-label="9YT !TRYBE home"><x-brand-wordmark /></a>
    <span class="lunar-shell-index">{{ $workspace }}</span>
    <div class="lunar-shell-orbit" aria-hidden="true"><span>◐</span><i>✦</i></div>
</div>
