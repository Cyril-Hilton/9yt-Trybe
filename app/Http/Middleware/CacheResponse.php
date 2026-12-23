<?php

namespace App\Http\Middleware;

use App\Services\Discovery\EventLocationFilter;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

class CacheResponse
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next, int $ttl = 600): Response
    {
        // Local previews must reflect database and template edits immediately.
        if (app()->environment('local')) {
            return $next($request);
        }

        // Only cache GET requests
        if (! $request->isMethod('get')) {
            return $next($request);
        }

        // Do not cache for authenticated users
        if (Auth::check() || Auth::guard('company')->check() || Auth::guard('admin')->check()) {
            return $next($request);
        }

        // Keep keys short and deterministic across cache drivers.
        $catalogScript = public_path('js/ui-localization.js');
        $uiRevision = is_file($catalogScript) ? filemtime($catalogScript) : 0;
        $articleRevision = $request->is('/', 'sitemap.xml', 'blog', 'blog/*', 'news', 'news/*')
            ? Cache::get('public:articles:revision', '0') : '0';
        $location = ($request->is('/') || $request->is('events', 'events/calendar'))
            ? app(EventLocationFilter::class)->resolve($request)['cache_key'] : 'none';
        $key = 'route_cache:'.sha1($request->fullUrl().'|release:'.\App\Support\ReleaseRevision::current().'|location:'.$location.'|locale:'.app()->getLocale().'|ui:'.$uiRevision.'|articles:'.$articleRevision.'|spotlight:'.Cache::get('public:spotlight:revision', '0').'|events:'.Cache::get('public:events:revision', '0'));
        $cached = Cache::get($key);

        if (is_array($cached) && array_key_exists('content', $cached)) {
            return response(
                str_replace('__TRYBE_CSRF_TOKEN__', csrf_token(), $cached['content']),
                $cached['status'] ?? 200,
                array_filter([
                    'Content-Type' => $cached['content_type'] ?? null,
                    'X-Page-Cache' => 'HIT',
                ])
            );
        }

        $response = $next($request);

        // Only cache successful responses
        if ($response->getStatusCode() === 200) {
            Cache::put($key, [
                'content' => str_replace(csrf_token(), '__TRYBE_CSRF_TOKEN__', $response->getContent()),
                'status' => $response->getStatusCode(),
                'content_type' => $response->headers->get('Content-Type'),
            ], now()->addSeconds($ttl));

            $response->headers->set('X-Page-Cache', 'MISS');
        }

        return $response;
    }
}
