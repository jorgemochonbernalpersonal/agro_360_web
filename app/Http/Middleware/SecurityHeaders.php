<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SecurityHeaders
{
    private const SECRET_ROUTE_PARAMETERS = ['token', 'hash'];

    private const SECRET_QUERY_PARAMETERS = ['token', 'email', 'reset_email', 'signature', 'founder_code'];

    public static function urlCarriesSecret(Request $request): bool
    {
        foreach (self::SECRET_ROUTE_PARAMETERS as $parameter) {
            if ($request->route()?->hasParameter($parameter)) {
                return true;
            }
        }

        return array_intersect(self::SECRET_QUERY_PARAMETERS, $request->query->keys()) !== [];
    }

    /**
     * @param \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response) $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $isDevelopment = app()->environment('local', 'development');

        $scriptSrc = "'self' 'unsafe-inline' 'unsafe-eval' https://www.google.com https://www.gstatic.com https://challenges.cloudflare.com";
        $styleSrc = "'self' 'unsafe-inline' https://fonts.googleapis.com https://fonts.bunny.net";
        $fontSrc = "'self' data: https://fonts.gstatic.com https://fonts.bunny.net";
        $connectSrc = "'self'";

        if ($isDevelopment) {
            $scriptSrc .= ' http://localhost:5173';
            $styleSrc .= ' http://localhost:5173';
            $connectSrc .= ' http://localhost:5173 ws://localhost:5173';
        }

        $response->headers->set('X-Frame-Options', 'SAMEORIGIN');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-XSS-Protection', '1; mode=block');
        $response->headers->set('Referrer-Policy', self::urlCarriesSecret($request) ? 'strict-origin' : 'strict-origin-when-cross-origin');
        $response->headers->set('Permissions-Policy', 'geolocation=(), microphone=(), camera=()');

        if (! $isDevelopment && $request->secure()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        $csp = "default-src 'self'; ".
               "script-src {$scriptSrc} https://cdn.jsdelivr.net https://unpkg.com https://www.googletagmanager.com https://googletagmanager.com; ".
               "style-src {$styleSrc}; ".
               "img-src 'self' data: blob: https://www.google.com https://maps.gstatic.com https://maps.googleapis.com https://*.googletagmanager.com https://*.google-analytics.com; ".
               "font-src {$fontSrc}; ".
               "connect-src {$connectSrc} https://agro365.es https://*.googletagmanager.com https://*.google-analytics.com https://*.analytics.google.com https://challenges.cloudflare.com; ".
               'frame-src https://www.google.com https://challenges.cloudflare.com https://www.googletagmanager.com; '.
               "frame-ancestors 'self'; ".
               "object-src 'none'; ".
               "base-uri 'self'; ".
               "form-action 'self'";

        if (! $isDevelopment && $request->secure()) {
            $csp .= '; upgrade-insecure-requests';
        }

        $csp .= ';';

        $response->headers->set('Content-Security-Policy', $csp);

        return $response;
    }
}
