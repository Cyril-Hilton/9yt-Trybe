<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $response->headers->set('Content-Security-Policy', "base-uri 'self'; object-src 'none'; frame-ancestors 'self'");
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'SAMEORIGIN');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $cameraPolicy = $request->routeIs('organization.events.scanner', 'staff.scanner')
            ? 'camera=(self)'
            : 'camera=()';
        $response->headers->set(
            'Permissions-Policy',
            $cameraPolicy . ', microphone=(), geolocation=(self), payment=(self)'
        );

        if (
            $request->is('admin/*')
            || $request->is('organization/*')
            || $request->is('user/*')
            || $request->is('staff/*')
            || $request->is('auth/*')
            || $request->is('cart')
            || $request->is('checkout')
        ) {
            $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        }

        if ($request->is('api/*') || $request->is('search') || $request->is('search/*')) {
            $response->headers->set('X-Robots-Tag', 'noindex, follow');
        }

        if ($request->isSecure()) {
            $response->headers->set(
                'Strict-Transport-Security',
                'max-age=31536000'
            );
        }

        return $response;
    }
}
