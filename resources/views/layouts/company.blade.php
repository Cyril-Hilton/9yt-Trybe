<!DOCTYPE html>
<html @trybe-theme.window="darkMode = $event.detail.dark" lang="{{ app()->getLocale() }}" dir="{{ config('localization.languages.'.app()->getLocale().'.direction', 'ltr') }}" x-data="{ darkMode: localStorage.getItem('darkMode') !== 'false' }" x-init="$watch('darkMode', val => localStorage.setItem('darkMode', val))" :class="{ 'dark': darkMode }">
<head>
<script defer src="{{ asset('js/ui-localization.js') }}?v={{ filemtime(public_path('js/ui-localization.js')) }}"></script>
<script src="{{ asset('js/lunar-theme.js') }}?v={{ filemtime(public_path('js/lunar-theme.js')) }}"></script>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Dashboard') - 9yt !Trybe</title>
    <meta name="robots" content="noindex, nofollow">
    <link rel="icon" type="image/png" sizes="192x192" href="{{ asset('ui/logo/favicon-192.png') }}">
    <!-- CRITICAL: Set dark mode BEFORE any rendering to prevent flash -->
    <script>
        (function() {
            var darkMode = localStorage.getItem('darkMode');
            if (darkMode !== 'false') {
                document.documentElement.classList.add('dark');
            } else {
                document.documentElement.classList.remove('dark');
            }
        })();
    </script>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <style>
        [x-cloak] { display: none !important; }

        /* iOS 26-style Liquid Glass Effect - Light Mode */
        .glass-effect {
            background: rgba(255, 255, 255, 0.8);
            backdrop-filter: blur(24px) saturate(200%) brightness(105%);
            -webkit-backdrop-filter: blur(24px) saturate(200%) brightness(105%);
            border: 1px solid rgba(255, 255, 255, 0.4);
            box-shadow: 0 8px 32px 0 rgba(31, 38, 135, 0.12),
                        inset 0 1px 0 0 rgba(255, 255, 255, 0.5);
        }

        /* Dark Mode Glass Effect */
        .dark .glass-effect {
            background: rgba(15, 23, 42, 0.8);
            backdrop-filter: blur(24px) saturate(200%) brightness(95%);
            -webkit-backdrop-filter: blur(24px) saturate(200%) brightness(95%);
            border: 1px solid rgba(148, 163, 184, 0.15);
            box-shadow: 0 8px 32px 0 rgba(0, 0, 0, 0.5),
                        inset 0 1px 0 0 rgba(255, 255, 255, 0.05);
        }

        /* Glass Dropdown - For menus and popovers */
        .glass-dropdown {
            background: rgba(255, 255, 255, 0.9);
            backdrop-filter: blur(20px) saturate(200%) brightness(108%);
            -webkit-backdrop-filter: blur(20px) saturate(200%) brightness(108%);
            border: 1px solid rgba(255, 255, 255, 0.5);
            box-shadow: 0 10px 40px 0 rgba(31, 38, 135, 0.18),
                        0 2px 8px 0 rgba(0, 0, 0, 0.08),
                        inset 0 1px 0 0 rgba(255, 255, 255, 0.6);
        }

        .dark .glass-dropdown {
            background: rgba(30, 41, 59, 0.9);
            backdrop-filter: blur(20px) saturate(200%) brightness(98%);
            -webkit-backdrop-filter: blur(20px) saturate(200%) brightness(98%);
            border: 1px solid rgba(148, 163, 184, 0.2);
            box-shadow: 0 10px 40px 0 rgba(0, 0, 0, 0.6),
                        0 2px 8px 0 rgba(0, 0, 0, 0.3),
                        inset 0 1px 0 0 rgba(255, 255, 255, 0.08);
        }

        /* Glass Card - For content cards */
        .glass-card {
            background: rgba(255, 255, 255, 0.85);
            backdrop-filter: blur(16px) saturate(180%) brightness(106%);
            -webkit-backdrop-filter: blur(16px) saturate(180%) brightness(106%);
            border: 1px solid rgba(255, 255, 255, 0.4);
            box-shadow: 0 4px 24px 0 rgba(31, 38, 135, 0.1),
                        inset 0 1px 0 0 rgba(255, 255, 255, 0.4);
        }

        .dark .glass-card {
            background: rgba(30, 41, 59, 0.85);
            backdrop-filter: blur(16px) saturate(180%) brightness(96%);
            -webkit-backdrop-filter: blur(16px) saturate(180%) brightness(96%);
            border: 1px solid rgba(148, 163, 184, 0.18);
            box-shadow: 0 4px 24px 0 rgba(0, 0, 0, 0.4),
                        inset 0 1px 0 0 rgba(255, 255, 255, 0.06);
        }

        /* TRANSPARENT GLASS HEADER - ULTRA CLEAR */
        .glass-header-transparent {
            background: rgba(255, 255, 255, 0.08) !important;
            backdrop-filter: blur(30px) saturate(180%) brightness(120%) !important;
            -webkit-backdrop-filter: blur(30px) saturate(180%) brightness(120%) !important;
            border-bottom: 1px solid rgba(255, 255, 255, 0.2) !important;
            box-shadow: 0 4px 24px rgba(0, 0, 0, 0.05),
                        inset 0 1px 0 rgba(255, 255, 255, 0.3) !important;
        }

        .dark .glass-header-transparent {
            background: rgba(15, 23, 42, 0.15) !important;
            backdrop-filter: blur(30px) saturate(180%) brightness(90%) !important;
            -webkit-backdrop-filter: blur(30px) saturate(180%) brightness(90%) !important;
            border-bottom: 1px solid rgba(148, 163, 184, 0.15) !important;
            box-shadow: 0 4px 24px rgba(0, 0, 0, 0.3),
                        inset 0 1px 0 rgba(255, 255, 255, 0.08) !important;
        }
    </style>
    <link rel="stylesheet" href="{{ asset('css/glassmorphism.css') }}?v={{ filemtime(public_path('css/glassmorphism.css')) }}">
    @stack('head')
<link rel="stylesheet" href="{{ asset('css/app-night.css') }}?v={{ filemtime(public_path('css/app-night.css')) }}">
<link rel="stylesheet" href="{{ asset('css/lunar-system.css') }}?v={{ filemtime(public_path('css/lunar-system.css')) }}">
<link rel="stylesheet" href="{{ asset('css/lunar-chrome.css') }}?v={{ filemtime(public_path('css/lunar-chrome.css')) }}">
<link rel="stylesheet" href="{{ asset('css/lunar-pages.css') }}?v={{ filemtime(public_path('css/lunar-pages.css')) }}">
<link rel="stylesheet" href="{{ asset('css/landing-sky.css') }}?v={{ filemtime(public_path('css/landing-sky.css')) }}">
<link rel="stylesheet" href="{{ asset('css/app-sky.css') }}?v={{ filemtime(public_path('css/app-sky.css')) }}">
<link rel="stylesheet" href="{{ asset('css/lunar-controls.css') }}?v={{ filemtime(public_path('css/lunar-controls.css')) }}">

<link rel="stylesheet" href="{{ asset('css/lunar-theme.css') }}?v={{ filemtime(public_path('css/lunar-theme.css')) }}">
</head>
<body class="trybe-night lunar-workspace bg-gray-50 dark:bg-dark-bg transition-colors duration-200">
@include('components.night-sky')
    <div x-data="{ sidebarOpen: window.innerWidth >= 1024, desktopSidebar: window.innerWidth >= 1024 }" @resize.window.debounce.100ms="if(desktopSidebar !== (window.innerWidth >= 1024)) { desktopSidebar = window.innerWidth >= 1024; sidebarOpen = desktopSidebar; }" @keydown.escape.window="sidebarOpen = false" @click="if(!desktopSidebar && sidebarOpen && !$event.target.closest('aside') && !$event.target.closest('[data-sidebar-toggle]')) sidebarOpen = false" class="min-h-screen">
        <!-- Sidebar with Glass Effect -->
        <aside x-cloak :inert="!sidebarOpen" :aria-hidden="!sidebarOpen" :class="sidebarOpen ? 'translate-x-0' : '-translate-x-full'"
               class="fixed top-0 left-0 z-40 w-64 lg:w-64 md:w-56 h-screen transition-transform duration-300 ease-in-out glass-effect border-r-2 border-white/30 dark:border-gray-700/50 shadow-2xl">
            <div class="h-full px-3 py-4 overflow-y-auto flex flex-col">
                <!-- Logo -->
                <div class="flex items-center justify-center mb-6 p-4 bg-gradient-to-br from-slate-100 to-slate-200 dark:from-slate-800 dark:to-slate-900 rounded-xl border border-slate-200 dark:border-slate-700">
                    <div class="text-center">
                        <div class="flex items-center justify-center">
                            <x-brand-wordmark />
                        </div>
                        <p class="text-xs text-slate-500 dark:text-slate-400 mt-1">Organizer Portal</p>
                    </div>
                </div>

                <!-- Navigation -->
                <nav class="space-y-1 flex-1">
                    <a href="{{ route('organization.dashboard') }}"
                       class="flex items-center p-3 text-gray-900 dark:text-white rounded-xl transition-all duration-200 {{ request()->routeIs('organization.dashboard') ? 'bg-white/40 dark:bg-gray-800/60 font-semibold border border-white/30 dark:border-gray-700/40 shadow-lg' : 'bg-white/20 dark:bg-gray-800/30 hover:bg-white/35 dark:hover:bg-gray-800/50 border border-white/20 dark:border-gray-700/30' }}">
                        <svg stroke-width="1.5" class="w-5 h-5 mr-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M3 12l2-2m0 0l7-7 7 7M5 10v10a1 1 0 001 1h3m10-11l2 2m-2-2v10a1 1 0 01-1 1h-3m-6 0a1 1 0 001-1v-4a1 1 0 011-1h2a1 1 0 011 1v4a1 1 0 001 1m-6 0h6"/>
                        </svg>
                        <span class="font-medium">{{ __('Dashboard') }}</span>
                    </a>

                    <!-- Event Management Section -->
                    <x-sidebar-group label="Events" :active="request()->routeIs('organization.events.*', 'organization.conferences.*', 'organization.staff.*')">
<a href="{{ route('organization.events.index') }}"
                           class="flex items-center p-3 text-gray-900 dark:text-white rounded-xl transition-all duration-200 {{ request()->routeIs('organization.events.*') ? 'bg-white/40 dark:bg-gray-800/60 font-semibold border border-white/30 dark:border-gray-700/40 shadow-lg' : 'bg-white/20 dark:bg-gray-800/30 hover:bg-white/35 dark:hover:bg-gray-800/50 border border-white/20 dark:border-gray-700/30' }}">
                            <svg stroke-width="1.5" class="w-5 h-5 mr-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/>
                            </svg>
                            <span class="font-medium">{{ __('All Events') }}</span>
                        </a>
<a href="{{ route('organization.conferences.index') }}"
                           class="flex items-center p-3 text-gray-900 dark:text-white rounded-xl transition-all duration-200 {{ request()->routeIs('organization.conferences.*') ? 'bg-white/40 dark:bg-gray-800/60 font-semibold border border-white/30 dark:border-gray-700/40 shadow-lg' : 'bg-white/20 dark:bg-gray-800/30 hover:bg-white/35 dark:hover:bg-gray-800/50 border border-white/20 dark:border-gray-700/30' }}">
                            <svg stroke-width="1.5" class="w-5 h-5 mr-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm6 3a2 2 0 11-4 0 2 2 0 014 0zM7 10a2 2 0 11-4 0 2 2 0 014 0z"/>
                            </svg>
                            <span class="font-medium">{{ __('Conferences') }}</span>
                        </a>
<a href="{{ route('organization.staff.index') }}"
                           class="flex items-center p-3 text-gray-900 dark:text-white rounded-xl transition-all duration-200 {{ request()->routeIs('organization.staff.*') ? 'bg-white/40 dark:bg-gray-800/60 font-semibold border border-white/30 dark:border-gray-700/40 shadow-lg' : 'bg-white/20 dark:bg-gray-800/30 hover:bg-white/35 dark:hover:bg-gray-800/50 border border-white/20 dark:border-gray-700/30' }}">
                            <svg stroke-width="1.5" class="w-5 h-5 mr-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M12 4.354a4 4 0 110 5.292M15 21H3v-1a6 6 0 0112 0v1zm0 0h6v-1a6 6 0 00-9-5.197M13 7a4 4 0 11-8 0 4 4 0 018 0z"/>
                            </svg>
                            <span class="font-medium">{{ __('Ticket Attendants') }}</span>
                        </a>
</x-sidebar-group>
<x-sidebar-group label="Audience Engagement" :active="request()->routeIs('organization.surveys.*', 'organization.polls.*')">
<a href="{{ route('organization.surveys.index') }}"
                           class="flex items-center p-3 text-gray-900 dark:text-white rounded-xl transition-all duration-200 {{ request()->routeIs('organization.surveys.*') ? 'bg-white/40 dark:bg-gray-800/60 font-semibold border border-white/30 dark:border-gray-700/40 shadow-lg' : 'bg-white/20 dark:bg-gray-800/30 hover:bg-white/35 dark:hover:bg-gray-800/50 border border-white/20 dark:border-gray-700/30' }}">
                            <svg stroke-width="1.5" class="w-5 h-5 mr-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-3 7h3m-3 4h3m-6-4h.01M9 16h.01"/>
                            </svg>
                            <span class="font-medium">{{ __('Surveys') }}</span>
                        </a>
<a href="{{ route('organization.polls.index') }}"
                           class="flex items-center p-3 text-gray-900 dark:text-white rounded-xl transition-all duration-200 {{ request()->routeIs('organization.polls.*') ? 'bg-white/40 dark:bg-gray-800/60 font-semibold border border-white/30 dark:border-gray-700/40 shadow-lg' : 'bg-white/20 dark:bg-gray-800/30 hover:bg-white/35 dark:hover:bg-gray-800/50 border border-white/20 dark:border-gray-700/30' }}">
                            <svg stroke-width="1.5" class="w-5 h-5 mr-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z"/>
                            </svg>
                            <span class="font-medium">{{ __('Polls & Voting') }}</span>
                        </a>
</x-sidebar-group>

                    <!-- Finance Section -->
                    <x-sidebar-group label="Finance" :active="request()->routeIs('organization.finance.*', 'organization.payouts.*')">
<a href="{{ route('organization.finance.invoices') }}" @if(request()->routeIs('organization.finance.invoices')) aria-current="page" @endif class="portal-nav-link"><span>{{ __('Invoices') }}</span></a>
<a href="{{ route('organization.finance.payouts') }}" @if(request()->routeIs('organization.finance.payouts')) aria-current="page" @endif class="portal-nav-link"><span>{{ __('Payouts') }}</span></a>
<a href="{{ route('organization.finance.bank-accounts') }}" @if(request()->routeIs('organization.finance.bank-accounts')) aria-current="page" @endif class="portal-nav-link"><span>{{ __('Bank Accounts') }}</span></a>
</x-sidebar-group>

                    <!-- Communication Section -->
                    <x-sidebar-group label="Communication" :active="request()->routeIs('organization.sms.*')">


                        <a href="{{ route('organization.sms.dashboard') }}"
                           class="flex items-center p-3 text-gray-900 dark:text-white rounded-xl transition-all duration-200 {{ request()->routeIs('organization.sms.*') ? 'bg-white/40 dark:bg-gray-800/60 font-semibold border border-white/30 dark:border-gray-700/40 shadow-lg' : 'bg-white/20 dark:bg-gray-800/30 hover:bg-white/35 dark:hover:bg-gray-800/50 border border-white/20 dark:border-gray-700/30' }}">
                            <svg stroke-width="1.5" class="w-5 h-5 mr-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M8 12h.01M12 12h.01M16 12h.01M21 12c0 4.418-4.03 8-9 8a9.863 9.863 0 01-4.255-.949L3 20l1.395-3.72C3.512 15.042 3 13.574 3 12c0-4.418 4.03-8 9-8s9 3.582 9 8z"/>
                            </svg>
                            <span class="font-medium">Bulk SMS</span>
                        </a>

</x-sidebar-group>

                    <!-- Organization Section -->
                    <x-sidebar-group label="Organization" :active="request()->routeIs('organization.profile.*', 'organization.organization.*')">


                        <a href="{{ route('organization.profile.edit') }}"
                           class="flex items-center p-3 text-gray-900 dark:text-white rounded-xl transition-all duration-200 {{ request()->routeIs('organization.profile.*') ? 'bg-white/40 dark:bg-gray-800/60 font-semibold border border-white/30 dark:border-gray-700/40 shadow-lg' : 'bg-white/20 dark:bg-gray-800/30 hover:bg-white/35 dark:hover:bg-gray-800/50 border border-white/20 dark:border-gray-700/30' }}">
                            <svg stroke-width="1.5" class="w-5 h-5 mr-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16m14 0h2m-2 0h-5m-9 0H3m2 0h5M9 7h1m-1 4h1m4-4h1m-1 4h1m-5 10v-5a1 1 0 011-1h2a1 1 0 011 1v5m-4 0h4"/>
                            </svg>
                            <span class="font-medium">{{ __('Profile') }}</span>
                        </a>

</x-sidebar-group>
                </nav>

                <!-- Logout Button -->
                <div class="mt-auto pt-4 border-t border-slate-200 dark:border-slate-700">
                    <form method="POST" action="{{ route('organization.logout') }}">
                        @csrf
                        <button type="submit"
                                class="w-full flex items-center p-3 text-slate-700 dark:text-slate-300 rounded-lg hover:bg-red-50 dark:hover:bg-red-900/20 hover:text-red-600 dark:hover:text-red-400 transition-all duration-200">
                            <svg stroke-width="1.5" class="w-5 h-5 mr-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1"/>
                            </svg>
                            <span class="font-medium">Logout</span>
                        </button>
                    </form>
                </div>
            </div>
        </aside>

        <!-- Main Content -->
        <div :class="(desktopSidebar && sidebarOpen) ? 'lg:ml-64 md:ml-56 ml-0' : 'ml-0'" class="transition-all duration-300">
            <!-- Top Navigation with LIQUID GLASS EFFECT -->
            <nav class="glass-header-transparent sticky top-0 z-50 shadow-lg transition-all duration-300">
                <div class="px-2 sm:px-4 py-2 sm:py-3">
                    <div class="flex items-center justify-between">
                        <!-- Left Side -->
                        <div class="flex items-center gap-2 sm:gap-3 min-w-0 flex-1">
                            <button data-sidebar-toggle aria-label="Toggle navigation" :aria-expanded="sidebarOpen" @click="sidebarOpen = !sidebarOpen"
                                    class="p-1.5 sm:p-2 text-white hover:text-cyan-300 rounded-lg hover:bg-white/20 transition-all duration-200 flex-shrink-0">
                                <svg class="w-5 h-5 sm:w-6 sm:h-6" fill="currentColor" viewBox="0 0 20 20">
                                    <path fill-rule="evenodd" d="M3 5a1 1 0 011-1h12a1 1 0 110 2H4a1 1 0 01-1-1zM3 10a1 1 0 011-1h12a1 1 0 110 2H4a1 1 0 01-1-1zM3 15a1 1 0 011-1h12a1 1 0 110 2H4a1 1 0 01-1-1z" clip-rule="evenodd"/>
                                </svg>
                            </button>

                            <!-- Page Title -->
                            <h1 class="text-sm sm:text-base md:text-lg lg:text-xl font-semibold text-white truncate">@yield('title', 'Dashboard')</h1>
                        </div>

                        <!-- Right Side -->
                        <div class="flex items-center gap-2 sm:gap-3">
                            <!-- Cart Icon - Hidden on small mobile -->
                            <a aria-label="Shopping cart" href="{{ route('shop.cart') }}" class="hidden sm:block p-1.5 sm:p-2 text-white hover:text-cyan-300 rounded-lg hover:bg-white/20 transition-all duration-200 flex-shrink-0">
                                <svg stroke-width="1.5" class="w-5 h-5 sm:w-6 sm:h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M3 3h2l.4 2M7 13h10l4-8H5.4M7 13L5.4 5M7 13l-2.293 2.293c-.63.63-.184 1.707.707 1.707H17m0 0a2 2 0 100 4 2 2 0 000-4zm-8 2a2 2 0 11-4 0 2 2 0 014 0z"/>
                                </svg>
                            </a>

                            <!-- Dark Mode Toggle -->
                            @include('components.theme-switch')

                            <!-- User Profile -->
                            <div class="relative flex-shrink-0" x-data="{ open: false }">
                                <button @click="open = !open"
                                        class="flex items-center gap-1 sm:gap-2 p-1 sm:p-1.5 md:p-2 rounded-lg text-white hover:text-cyan-300 hover:bg-white/20 transition-all duration-200">
                                    <div class="flex items-center justify-center w-7 h-7 sm:w-8 sm:h-8 md:w-9 md:h-9 rounded-full bg-gradient-to-r from-indigo-600 to-purple-600 text-white font-semibold text-xs sm:text-sm">
                                        {{ substr(Auth::guard('company')->user()->name, 0, 2) }}
                                    </div>
                                    <div class="hidden lg:block text-left">
                                        <p class="text-xs sm:text-sm font-semibold text-white truncate max-w-[120px]">{{ Auth::guard('company')->user()->name }}</p>
                                        <p class="text-xs text-cyan-300">Company Admin</p>
                                    </div>
                                    <svg stroke-width="1.5" class="w-3 h-3 sm:w-4 sm:h-4 text-white flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7"/>
                                    </svg>
                                </button>

                                <div x-show="open"
                                     @click.away="open = false"
                                     x-cloak
                                     x-transition:enter="transition ease-out duration-200"
                                     x-transition:enter-start="opacity-0 transform scale-95"
                                     x-transition:enter-end="opacity-100 transform scale-100"
                                     class="absolute right-0 mt-2 w-56 rounded-lg shadow-lg bg-white dark:bg-dark-card border border-slate-200 dark:border-dark-border z-50">
                                    <div class="p-3 border-b border-slate-200 dark:border-slate-700">
                                        <p class="text-xs text-slate-500 dark:text-slate-400">Signed in as</p>
                                        <p class="text-sm font-semibold text-slate-900 dark:text-slate-100 truncate">{{ Auth::guard('company')->user()->email }}</p>
                                    </div>
                                    <div class="p-2">
                                        <a href="{{ route('organization.profile.edit') }}"
                                           class="flex items-center px-3 py-2 text-sm text-slate-700 dark:text-slate-300 hover:bg-slate-100 dark:hover:bg-slate-800 rounded-lg transition-colors duration-200">
                                            <svg stroke-width="1.5" class="w-4 h-4 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"/>
                                            </svg>
                                            Edit Profile
                                        </a>
                                    </div>
                                    <div class="border-t border-slate-200 dark:border-slate-700 p-2">
                                        <form method="POST" action="{{ route('organization.logout') }}">
                                            @csrf
                                            <button type="submit"
                                                    class="flex items-center w-full px-3 py-2 text-sm text-red-600 dark:text-red-400 hover:bg-red-50 dark:hover:bg-red-900/20 rounded-lg transition-colors duration-200">
                                                <svg stroke-width="1.5" class="w-4 h-4 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                    <path stroke-linecap="round" stroke-linejoin="round" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1"/>
                                                </svg>
                                                Sign Out
                                            </button>
                                        </form>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </nav>

            <!-- Content Area -->
            <main class="p-3 sm:p-4 md:p-6 min-h-[calc(100vh-4rem)]">
                <!-- Flash Messages -->
                @if(session('success'))
                    <div class="mb-6 p-4 bg-emerald-50 dark:bg-emerald-900/20 border border-emerald-200 dark:border-emerald-800 rounded-lg">
                        <div class="flex items-center">
                            <svg stroke-width="1.5" class="h-5 w-5 text-emerald-600 dark:text-emerald-400 mr-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/>
                            </svg>
                            <p class="text-sm font-medium text-emerald-800 dark:text-emerald-200">{{ session('success') }}</p>
                        </div>
                    </div>
                @endif

                @if(session('error'))
                    <div class="mb-6 p-4 bg-red-50 dark:bg-red-900/20 border border-red-200 dark:border-red-800 rounded-lg">
                        <div class="flex items-center">
                            <svg stroke-width="1.5" class="h-5 w-5 text-red-600 dark:text-red-400 mr-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/>
                            </svg>
                            <p class="text-sm font-medium text-red-800 dark:text-red-200">{{ session('error') }}</p>
                        </div>
                    </div>
                @endif

                @include('components.lunar-shell')
<div class="lunar-page"><div class="lunar-atmosphere" aria-hidden="true"><span class="lunar-float"><svg stroke-width="1.5" class="lunar-sparkle" viewBox="0 0 40 40" fill="none" aria-hidden="true"><path d="M20 1C22 16 24 18 39 20C24 22 22 24 20 39C18 24 16 22 1 20C16 18 18 16 20 1Z" fill="currentColor"/><path d="M6 6L34 34M34 6L6 34" stroke="currentColor" opacity=".5"/></svg></span><span class="lunar-float lunar-half-moon"></span><span class="lunar-float"><svg stroke-width="1.5" class="lunar-sparkle" viewBox="0 0 40 40" fill="none" aria-hidden="true"><path d="M20 1C22 16 24 18 39 20C24 22 22 24 20 39C18 24 16 22 1 20C16 18 18 16 20 1Z" fill="currentColor"/><path d="M6 6L34 34M34 6L6 34" stroke="currentColor" opacity=".5"/></svg></span><span class="lunar-satellite"></span></div>@yield('content')</div>
            </main>
        </div>
    </div>
<script>
        // Global form loading state component
        document.addEventListener("alpine:init", () => {
            Alpine.data("formLoading", () => ({
                loading: false,
                submit(callback) {
                    this.loading = true;
                    if (callback) callback();
                }
            }));
        });
    </script>
    <script src="{{ asset('js/alpine-components.js') }}"></script>

    {{-- Toast Notifications --}}
    @include('components.toast-notifications')

    @include('components.support-chat')
<script src="{{ asset('js/app-night.js') }}?v={{ filemtime(public_path('js/app-night.js')) }}" defer></script>
<script src="{{ asset('js/landing-sky.js') }}?v={{ filemtime(public_path('js/landing-sky.js')) }}" defer></script>
</body>
</html>
