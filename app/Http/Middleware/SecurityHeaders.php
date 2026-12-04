<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Response headers for every web response, including a Content-Security-Policy.
 *
 * The app ships no inline scripts and loads nothing from third parties, so scripts are limited to 'self'. Inline
 * style="" attributes are used by the layout, hence style-src 'unsafe-inline' (styles only; scripts stay strict).
 * When the Vite dev server is running (public/hot exists) its origin is added so local development still works.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $response->headers->set('X-Frame-Options', 'SAMEORIGIN');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
        $response->headers->set('Cross-Origin-Opener-Policy', 'same-origin');
        $response->headers->set('Content-Security-Policy', $this->csp());
        if ($request->isSecure()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=15552000');
        }

        return $response;
    }

    public function csp(): string
    {
        $dev = is_file(public_path('hot')) ? ' http://localhost:5173 http://127.0.0.1:5173 http://[::1]:5173' : '';
        $ws = $dev ? ' ws://localhost:5173 ws://127.0.0.1:5173 ws://[::1]:5173' : '';

        return implode('; ', [
            "default-src 'self'",
            "script-src 'self'{$dev}",
            "style-src 'self' 'unsafe-inline'{$dev}",
            "img-src 'self' data:",
            "font-src 'self' data:{$dev}",
            "connect-src 'self'{$dev}{$ws}",
            "object-src 'none'",
            "base-uri 'self'",
            "frame-ancestors 'self'",
            "form-action 'self' https://accounts.google.com",
        ]);
    }
}
