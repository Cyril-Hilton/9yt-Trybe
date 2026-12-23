<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ config('localization.languages.'.app()->getLocale().'.direction', 'ltr') }}">
<head>
<meta name="csrf-token" content="{{ csrf_token() }}">
<script defer src="{{ asset('js/ui-localization.js') }}?v={{ filemtime(public_path('js/ui-localization.js')) }}"></script>
<script src="{{ asset('js/lunar-theme.js') }}?v={{ filemtime(public_path('js/lunar-theme.js')) }}"></script>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Thank You for Registering!</title>
    <meta name="robots" content="noindex, nofollow">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <style>
        @keyframes checkmark {
            0% { stroke-dashoffset: 100; }
            100% { stroke-dashoffset: 0; }
        }
        .checkmark {
            stroke-dasharray: 100;
            stroke-dashoffset: 100;
            animation: checkmark 0.8s ease-in-out 0.3s forwards;
        }
        .fade-in { animation: fadeIn 0.5s ease-in; }
        .scale-in { animation: scaleIn 0.5s ease-in; }
        @keyframes fadeIn {
            from { opacity: 0; }
            to { opacity: 1; }
        }
        @keyframes scaleIn {
            from { transform: scale(0.8); opacity: 0; }
            to { transform: scale(1); opacity: 1; }
        }
    </style>
<link rel="stylesheet" href="{{ asset('css/app-night.css') }}?v={{ filemtime(public_path('css/app-night.css')) }}">
<link rel="stylesheet" href="{{ asset('css/lunar-system.css') }}?v={{ filemtime(public_path('css/lunar-system.css')) }}">
<link rel="stylesheet" href="{{ asset('css/lunar-chrome.css') }}?v={{ filemtime(public_path('css/lunar-chrome.css')) }}">
<link rel="stylesheet" href="{{ asset('css/lunar-pages.css') }}?v={{ filemtime(public_path('css/lunar-pages.css')) }}">
<link rel="stylesheet" href="{{ asset('css/landing-sky.css') }}?v={{ filemtime(public_path('css/landing-sky.css')) }}">
<link rel="stylesheet" href="{{ asset('css/app-sky.css') }}?v={{ filemtime(public_path('css/app-sky.css')) }}">
<link rel="stylesheet" href="{{ asset('css/lunar-controls.css') }}?v={{ filemtime(public_path('css/lunar-controls.css')) }}">

<link rel="stylesheet" href="{{ asset('css/lunar-theme.css') }}?v={{ filemtime(public_path('css/lunar-theme.css')) }}">
</head>
<body class="trybe-night lunar-standalone bg-gradient-to-br from-indigo-50 to-blue-50">
@include('components.night-sky')
@include('components.lunar-shell')
    <div class="min-h-screen flex items-center justify-center py-12 px-4 sm:px-6 lg:px-8">
        <div class="max-w-2xl w-full">
            <!-- Success Icon -->
            <div class="flex justify-center mb-8 scale-in">
                <div class="relative">
                    <div class="w-32 h-32 bg-green-100 rounded-full flex items-center justify-center">
                        <svg class="w-20 h-20" viewBox="0 0 100 100">
                            <circle cx="50" cy="50" r="45" fill="none" stroke="#10B981" stroke-width="4" opacity="0.3"/>
                            <path class="checkmark" fill="none" stroke="#10B981" stroke-width="6" stroke-linecap="round" stroke-linejoin="round" d="M25 50 L40 65 L75 30"/>
                        </svg>
                    </div>
                    <div class="absolute -top-2 -right-2 bg-green-500 rounded-full p-2">
                        <svg class="w-6 h-6 text-white" fill="currentColor" viewBox="0 0 20 20">
                            <path fill-rule="evenodd" d="M16.707 5.293a1 1 0 010 1.414l-8 8a1 1 0 01-1.414 0l-4-4a1 1 0 011.414-1.414L8 12.586l7.293-7.293a1 1 0 011.414 0z" clip-rule="evenodd"></path>
                        </svg>
                    </div>
                </div>
            </div>

            <!-- Success Message Card -->
            <div class="lunar-panel bg-white shadow-2xl rounded-2xl p-8 md:p-12 text-center fade-in" style="animation-delay: 0.3s">
                <x-lunar-detail-heading>
                    Thank You For Registering!
                </x-lunar-detail-heading>
                
                <p class="text-xl text-green-600 font-semibold mb-6">
                    Your registration was successful.
                </p>

                <div class="bg-gradient-to-r from-blue-50 to-indigo-50 border border-indigo-200 rounded-xl p-6 mb-8">
                    <div class="flex items-start text-left">
                        <svg class="w-6 h-6 text-indigo-600 mr-3 flex-shrink-0 mt-0.5" fill="currentColor" viewBox="0 0 20 20">
                            <path d="M2.003 5.884L10 9.882l7.997-3.998A2 2 0 0016 4H4a2 2 0 00-1.997 1.884z"></path>
                            <path d="M18 8.118l-8 4-8-4V14a2 2 0 002 2h12a2 2 0 002-2V8.118z"></path>
                        </svg>
                        <div class="flex-1">
                            <h3 class="font-semibold text-gray-900 mb-2">Check Your Email</h3>
                            <p class="text-gray-700 text-sm leading-relaxed">
                                Please check your email for 
                                @if($attendanceType === 'in_person')
                                    <span class="font-semibold text-indigo-600">your unique ID</span>. 
                                    If you selected in-person attendance during registration, you will need to present this ID when checking in at the conference.
                                @else
                                    your confirmation message. Further details about online access will be sent closer to the event date.
                                @endif
                            </p>
                        </div>
                    </div>
                </div>

                @if($attendanceType === 'in_person')
                <div class="bg-yellow-50 border border-yellow-200 rounded-xl p-6 mb-8">
                    <div class="flex items-start text-left">
                        <svg class="w-6 h-6 text-yellow-600 mr-3 flex-shrink-0 mt-0.5" fill="currentColor" viewBox="0 0 20 20">
                            <path fill-rule="evenodd" d="M18 10a8 8 0 11-16 0 8 8 0 0116 0zm-7-4a1 1 0 11-2 0 1 1 0 012 0zM9 9a1 1 0 000 2v3a1 1 0 001 1h1a1 1 0 100-2v-3a1 1 0 00-1-1H9z" clip-rule="evenodd"></path>
                        </svg>
                        <div class="flex-1">
                            <h3 class="font-semibold text-yellow-900 mb-2">Important Reminder</h3>
                            <p class="text-yellow-800 text-sm leading-relaxed">
                                Your unique ID is a <span class="font-bold">4-digit number</span>. Keep it safe and bring it with you on the day of the conference. You will be asked to present it at the reception desk during check-in.
                            </p>
                        </div>
                    </div>
                </div>
                @endif

                <div class="lunar-panel bg-gray-50 border border-gray-200 rounded-xl p-6 mb-8">
                    <div class="flex items-start text-left">
                        <svg class="w-6 h-6 text-gray-600 mr-3 flex-shrink-0 mt-0.5" fill="currentColor" viewBox="0 0 20 20">
                            <path fill-rule="evenodd" d="M18 10a8 8 0 11-16 0 8 8 0 0116 0zm-7 4a1 1 0 11-2 0 1 1 0 012 0zm-1-9a1 1 0 00-1 1v4a1 1 0 102 0V6a1 1 0 00-1-1z" clip-rule="evenodd"></path>
                        </svg>
                        <div class="flex-1">
                            <h3 class="font-semibold text-gray-900 mb-2">Didn't receive the email?</h3>
                            <p class="text-gray-700 text-sm">
                                If you haven't received the email in your main inbox, please check your <span class="font-semibold">spam or junk folder</span>. The email should arrive within a few minutes.
                            </p>
                        </div>
                    </div>
                </div>

                <!-- Next Steps -->
                <div class="border-t border-gray-200 pt-8">
                    <h3 class="text-lg font-semibold text-gray-900 mb-4">What's Next?</h3>
                    <div class="grid grid-cols-1 md:grid-cols-3 gap-4 text-sm">
                        <div class="bg-indigo-50 rounded-lg p-4">
                            <svg stroke-width="1.5" class="w-12 h-12 mx-auto mb-2 text-indigo-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"/>
                            </svg>
                            <p class="font-medium text-gray-900">1. Check Email</p>
                            <p class="text-gray-600 text-xs mt-1">Confirm your registration details</p>
                        </div>
                        @if($attendanceType === 'in_person')
                        <div class="bg-indigo-50 rounded-lg p-4">
                            <svg stroke-width="1.5" class="w-12 h-12 mx-auto mb-2 text-indigo-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M7 20l4-16m2 16l4-16M6 9h14M4 15h14"/>
                            </svg>
                            <p class="font-medium text-gray-900">2. Save Your ID</p>
                            <p class="text-gray-600 text-xs mt-1">Keep your unique ID safe</p>
                        </div>
                        <div class="bg-indigo-50 rounded-lg p-4">
                            <svg stroke-width="1.5" class="w-12 h-12 mx-auto mb-2 text-green-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/>
                            </svg>
                            <p class="font-medium text-gray-900">3. Attend Event</p>
                            <p class="text-gray-600 text-xs mt-1">Present ID at reception</p>
                        </div>
                        @else
                        <div class="bg-indigo-50 rounded-lg p-4">
                            <svg stroke-width="1.5" class="w-12 h-12 mx-auto mb-2 text-indigo-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/>
                            </svg>
                            <p class="font-medium text-gray-900">2. Mark Calendar</p>
                            <p class="text-gray-600 text-xs mt-1">Save the event date</p>
                        </div>
                        <div class="bg-indigo-50 rounded-lg p-4">
                            <svg stroke-width="1.5" class="w-12 h-12 mx-auto mb-2 text-indigo-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M9.75 17L9 20l-1 1h8l-1-1-.75-3M3 13h18M5 17h14a2 2 0 002-2V5a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"/>
                            </svg>
                            <p class="font-medium text-gray-900">3. Join Online</p>
                            <p class="text-gray-600 text-xs mt-1">Link will be sent later</p>
                        </div>
                        @endif
                    </div>
                </div>

                <!-- Social Share -->
                <div class="mt-8 pt-6 border-t border-gray-200">
                    <p class="text-sm text-gray-600 mb-4">Share this event with others:</p>
                    <div class="flex justify-center space-x-3">
                        <a href="https://wa.me/?text=Check%20out%20this%20conference!" 
                           target="_blank"
                           class="inline-flex items-center px-4 py-2 bg-green-500 text-white rounded-lg hover:bg-green-600 transition">
                            <svg class="w-5 h-5 mr-2" fill="currentColor" viewBox="0 0 24 24">
                                <path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413-.074-.124-.272-.198-.57-.347m-5.421 7.403h-.004a9.87 9.87 0 01-5.031-1.378l-.361-.214-3.741.982.998-3.648-.235-.374a9.86 9.86 0 01-1.51-5.26c.001-5.45 4.436-9.884 9.888-9.884 2.64 0 5.122 1.03 6.988 2.898a9.825 9.825 0 012.893 6.994c-.003 5.45-4.437 9.884-9.885 9.884m8.413-18.297A11.815 11.815 0 0012.05 0C5.495 0 .16 5.335.157 11.892c0 2.096.547 4.142 1.588 5.945L.057 24l6.305-1.654a11.882 11.882 0 005.683 1.448h.005c6.554 0 11.89-5.335 11.893-11.893a11.821 11.821 0 00-3.48-8.413z"/>
                            </svg>
                            WhatsApp
                        </a>
                        
                        <a href="https://twitter.com/intent/tweet?text=Just%20registered%20for%20an%20amazing%20conference!" 
                           target="_blank"
                           class="inline-flex items-center px-4 py-2 bg-blue-400 text-white rounded-lg hover:bg-blue-500 transition">
                            <svg class="w-5 h-5 mr-2" fill="currentColor" viewBox="0 0 24 24">
                                <path d="M23.953 4.57a10 10 0 01-2.825.775 4.958 4.958 0 002.163-2.723c-.951.555-2.005.959-3.127 1.184a4.92 4.92 0 00-8.384 4.482C7.69 8.095 4.067 6.13 1.64 3.162a4.822 4.822 0 00-.666 2.475c0 1.71.87 3.213 2.188 4.096a4.904 4.904 0 01-2.228-.616v.06a4.923 4.923 0 003.946 4.827 4.996 4.996 0 01-2.212.085 4.936 4.936 0 004.604 3.417 9.867 9.867 0 01-6.102 2.105c-.39 0-.779-.023-1.17-.067a13.995 13.995 0 007.557 2.209c9.053 0 13.998-7.496 13.998-13.985 0-.21 0-.42-.015-.63A9.935 9.935 0 0024 4.59z"/>
                            </svg>
                            Twitter
                        </a>
                    </div>
                </div>
            </div>

            <!-- Close Button -->
            <div class="text-center mt-8 fade-in" style="animation-delay: 0.5s">
                <button 
                    onclick="window.close()" 
                    class="text-gray-600 hover:text-gray-900 transition"
                >
                    Close this page
                </button>
            </div>
        </div>
    </div>
<script src="{{ asset('js/app-night.js') }}" defer></script>
<script src="{{ asset('js/landing-sky.js') }}?v={{ filemtime(public_path('js/landing-sky.js')) }}" defer></script>
</body>
</html>
