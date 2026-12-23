@props(['label', 'active' => false])
<details {{ $attributes->class(['portal-nav-group']) }} @if($active) open @endif>
    <summary class="portal-nav-group-heading">
        <span>{{ $label }}</span>
        <svg class="portal-nav-group-chevron" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path d="m9 5 7 7-7 7" stroke-linecap="round" stroke-linejoin="round" /></svg>
    </summary>
    <div class="portal-nav-group-links">{{ $slot }}</div>
</details>
