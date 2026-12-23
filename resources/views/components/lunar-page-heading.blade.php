@props(['eyebrow'=>'CITY / CULTURE / AFTER DARK','lead'=>'','outline'=>'','tail'=>'','description'=>'','compact'=>false])
<header class="page-heading {{ $compact?'page-heading-compact':'' }}">
<div class="page-heading-copy"><p>{{ $eyebrow }}</p><h1>{{ $lead }}<br><span>{{ $outline }}</span> {{ $tail }}</h1>@if($description)<div class="page-heading-description">{{ $description }}</div>@endif</div>
<div class="page-heading-sky" aria-hidden="true"><span class="page-heading-ring"></span><img src="{{ asset('ui/lunar/realistic-moon-v2.webp') }}" alt="" width="150" height="150"><i>✦</i><b>◐ / AFTER DARK</b></div>
</header>
