<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ config('localization.languages.'.app()->getLocale().'.direction', 'ltr') }}">
<head>
<meta name="csrf-token" content="{{ csrf_token() }}">
<script defer src="{{ asset('js/ui-localization.js') }}?v={{ filemtime(public_path('js/ui-localization.js')) }}"></script>
<script src="{{ asset('js/lunar-theme.js') }}?v={{ filemtime(public_path('js/lunar-theme.js')) }}"></script>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Thank You - {{ $survey->title }}</title>
    <meta name="robots" content="noindex, nofollow">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
<link rel="stylesheet" href="{{ asset('css/app-night.css') }}?v={{ filemtime(public_path('css/app-night.css')) }}">
<link rel="stylesheet" href="{{ asset('css/lunar-system.css') }}?v={{ filemtime(public_path('css/lunar-system.css')) }}">
<link rel="stylesheet" href="{{ asset('css/lunar-chrome.css') }}?v={{ filemtime(public_path('css/lunar-chrome.css')) }}">
<link rel="stylesheet" href="{{ asset('css/lunar-pages.css') }}?v={{ filemtime(public_path('css/lunar-pages.css')) }}">
<link rel="stylesheet" href="{{ asset('css/landing-sky.css') }}?v={{ filemtime(public_path('css/landing-sky.css')) }}">
<link rel="stylesheet" href="{{ asset('css/app-sky.css') }}?v={{ filemtime(public_path('css/app-sky.css')) }}">
<link rel="stylesheet" href="{{ asset('css/lunar-controls.css') }}?v={{ filemtime(public_path('css/lunar-controls.css')) }}">

<link rel="stylesheet" href="{{ asset('css/lunar-theme.css') }}?v={{ filemtime(public_path('css/lunar-theme.css')) }}">
</head>
<body class="trybe-night lunar-standalone bg-gradient-to-br from-gray-50 to-gray-100 min-h-screen flex items-center justify-center">
@include('components.night-sky')
@include('components.lunar-shell')
    <div class="max-w-md mx-auto px-4">
        <div class="lunar-panel bg-white rounded-2xl shadow-xl p-8 text-center">
            <div class="w-20 h-20 bg-green-100 rounded-full flex items-center justify-center mx-auto mb-6">
                <svg stroke-width="1.5" class="w-10 h-10 text-green-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"></path>
                </svg>
            </div>
            <x-lunar-detail-heading>Thank You!</x-lunar-detail-heading>
            @if($survey->thank_you_message)
                <p class="text-gray-600 mb-6">{{ $survey->thank_you_message }}</p>
            @else
                <p class="text-gray-600 mb-6">Your response has been recorded successfully. We appreciate your time!</p>
            @endif
            <p class="text-sm text-gray-500">You can now close this window.</p>
        </div>
    </div>
<script src="{{ asset('js/app-night.js') }}" defer></script>
<script src="{{ asset('js/landing-sky.js') }}?v={{ filemtime(public_path('js/landing-sky.js')) }}" defer></script>
</body>
</html>
