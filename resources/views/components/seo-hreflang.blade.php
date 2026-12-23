{{-- Only emit alternates backed by real translated page URLs. A list of configured languages alone does not prove translations exist. --}}
@foreach(($hreflangAlternates ?? []) as $language => $alternateUrl)
    <link rel="alternate" hreflang="{{ $language }}" href="{{ $alternateUrl }}">
@endforeach
@if(!empty($hreflangAlternates))
    <link rel="alternate" hreflang="x-default" href="{{ url()->current() }}">
@endif
