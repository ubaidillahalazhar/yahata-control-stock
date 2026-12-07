<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Siapa yang boleh menampilkan halaman sistem ini di dalam iframe.
 *
 * Hanya alamat di EMBED_ALLOWED_ORIGINS (Superapps/YOS). Situs lain ditolak browser,
 * sehingga halaman tidak bisa "dibungkus" situs asing untuk menipu klik (clickjacking).
 */
class AllowEmbedding
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $origins = array_filter(
            (array) config('services.superapps.embed_origins', []),
            fn (string $origin): bool => (bool) preg_match('#^https?://[a-z0-9.\-]+(:\d+)?$#i', $origin),
        );

        $response->headers->set(
            'Content-Security-Policy',
            trim("frame-ancestors 'self' ".implode(' ', $origins)),
        );

        return $response;
    }
}
