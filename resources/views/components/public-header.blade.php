<nav class="sticky top-0 z-50 glass-header-transparent shadow-lg" aria-label="Primary navigation">
    <div class="max-w-7xl mx-auto px-3 sm:px-6 lg:px-8">
        <div class="flex h-16 sm:h-20 items-center justify-between gap-3">
            <a href="{{ route('home') }}" class="flex-shrink-0 logo-hover" aria-label="9yt !Trybe home">
                <x-brand-wordmark />
            </a>

            <div class="hidden lg:flex flex-1 items-center justify-center gap-3">
                <a href="{{ route('events.index') }}" class="px-3 py-2 text-sm font-semibold">{{ __('Events') }}</a>
                <a href="{{ route('news.index') }}" class="px-3 py-2 text-sm font-semibold">{{ __('News') }}</a>
                <a href="{{ route('places.index') }}" class="px-3 py-2 text-sm font-semibold">{{ __('Places') }}</a>
                <details class="lunar-more" x-data @click.outside="$el.removeAttribute('open')" @keydown.escape.window="$el.removeAttribute('open')"><summary>{{ __('More +') }}</summary><div class="lunar-more-menu">
                @foreach(['shop.index'=>'Shop','gallery.index'=>'Gallery','blog.index'=>'Blog','jobs.index'=>'Jobs','team.index'=>'Team','about'=>'About','contact'=>'Contact','organizers.index'=>'Organizers','polls.index'=>'Polls'] as $navRoute=>$navLabel)
                <a href="{{ route($navRoute) }}">{{ $navLabel }}</a>
                @endforeach
                </div></details>
            </div>

            <div class="flex items-center gap-2 sm:gap-3">
                <x-global-search />

                <a href="{{ route('shop.cart') }}" class="hidden sm:inline-flex p-2 rounded-lg" aria-label="Shopping cart">
                    <svg stroke-width="1.5" class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M3 4h2l2.5 12h11L21 7H6M8 20h.01M17 20h.01"/>
                    </svg>
                </a>

                @if(Auth::guard('company')->check())
                    <a href="{{ route('organization.dashboard') }}" class="glass-btn hidden md:inline-flex px-4 py-2 rounded-lg font-semibold whitespace-nowrap">{{ __('Dashboard') }}</a>
                @elseif(Auth::check())
                    <a href="{{ route('user.dashboard') }}" class="glass-btn hidden md:inline-flex px-4 py-2 rounded-lg font-semibold whitespace-nowrap">{{ __('Dashboard') }}</a>
                @else
                    <a href="{{ route('user.login') }}" class="hidden md:inline-flex px-3 py-2 rounded-lg font-semibold whitespace-nowrap">{{ __('Log In') }}</a>
                    <a href="{{ route('user.register') }}" class="glass-btn hidden md:inline-flex px-4 py-2 rounded-lg font-semibold whitespace-nowrap">{{ __('Sign Up') }}</a>
                @endif

                @include('components.theme-switch')

                <button @click="mobileMenuOpen = !mobileMenuOpen" class="lg:hidden p-2 rounded-lg" aria-label="Toggle mobile menu" :aria-expanded="mobileMenuOpen">
                    <svg stroke-width="1.5" x-show="!mobileMenuOpen" class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M4 6h16M4 12h16M4 18h16"/>
                    </svg>
                    <svg stroke-width="1.5" x-show="mobileMenuOpen" x-cloak class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/>
                    </svg>
                </button>
            </div>
        </div>

        <div x-show="mobileMenuOpen" x-cloak @click.away="mobileMenuOpen = false" x-transition
             class="lg:hidden absolute left-2 right-2 top-full mt-2 rounded-2xl glass-dropdown shadow-2xl border border-white/30 dark:border-gray-700/50 max-h-[calc(100vh-6rem)] overflow-y-auto">
<a href="{{ route('news.index') }}" class="block px-4 py-3">{{ __('News') }}</a><a href="{{ route('places.index') }}" class="block px-4 py-3">{{ __('Places') }}</a>
            <div class="p-3 grid gap-1">
                <a href="{{ route('events.index') }}" class="px-4 py-3 rounded-xl font-semibold">{{ __('Events') }}</a>
                <a href="{{ route('shop.index') }}" class="px-4 py-3 rounded-xl font-semibold">Shop</a>
                <a href="{{ route('gallery.index') }}" class="px-4 py-3 rounded-xl font-semibold">Gallery</a>
                <a href="{{ route('blog.index') }}" class="px-4 py-3 rounded-xl font-semibold">Blog</a>
                <a href="{{ route('jobs.index') }}" class="px-4 py-3 rounded-xl font-semibold">Jobs</a>
                <a href="{{ route('team.index') }}" class="px-4 py-3 rounded-xl font-semibold">Team</a>
                <a href="{{ route('about') }}" class="px-4 py-3 rounded-xl font-semibold">About</a>
                <a href="{{ route('contact') }}" class="px-4 py-3 rounded-xl font-semibold">Contact</a>
                <a href="{{ route('shop.cart') }}" class="px-4 py-3 rounded-xl font-semibold">Cart</a>

                <div class="border-t border-white/30 dark:border-gray-700/50 mt-2 pt-2">
                    @if(Auth::guard('company')->check())
                        <a href="{{ route('organization.dashboard') }}" class="block px-4 py-3 rounded-xl font-semibold">Organization dashboard</a>
                    @elseif(Auth::check())
                        <a href="{{ route('user.dashboard') }}" class="block px-4 py-3 rounded-xl font-semibold">My dashboard</a>
                        <a href="{{ route('user.tickets') }}" class="block px-4 py-3 rounded-xl font-semibold">My tickets</a>
                    @else
                        <a href="{{ route('user.login') }}" class="block px-4 py-3 rounded-xl font-semibold">{{ __('Log In') }}</a>
                        <a href="{{ route('user.register') }}" class="glass-btn block px-4 py-3 rounded-xl font-bold text-center">{{ __('Sign Up') }}</a>
                    @endif
                </div>
            </div>
        </div>
    </div>
</nav>
