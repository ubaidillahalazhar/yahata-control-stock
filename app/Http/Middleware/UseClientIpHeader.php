<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Baca IP asli pengunjung dari header yang diisi CDN di depan hosting
 * (mis. Render → Cloudflare mengisi `CF-Connecting-IP`).
 *
 * Kenapa perlu: di Render, X-Forwarded-For berisi beberapa hop dan diakhiri IP
 * internal Render (10.x.x.x), sehingga $request->ip() bukan IP pengunjung.
 * Cloudflare selalu MENIMPA header ini, jadi pengunjung tidak bisa memalsukannya —
 * asalkan semua lalu lintas memang lewat Cloudflare (berlaku untuk *.onrender.com).
 *
 * Aktif hanya bila OFFICE_CLIENT_IP_HEADER diisi. Header kosong/tidak sah → perilaku
 * biasa (gagal tertutup: IP internal tidak ada di daftar kantor).
 */
class UseClientIpHeader
{
    public function handle(Request $request, Closure $next): Response
    {
        $header = trim((string) config('office.client_ip_header'));

        if ($header !== '') {
            $ip = trim(explode(',', (string) $request->headers->get($header))[0]);

            if (filter_var($ip, FILTER_VALIDATE_IP)) {
                $request->server->set('REMOTE_ADDR', $ip);
                // IP sudah pasti → rantai X-Forwarded-For tidak dipakai lagi untuk menentukan IP.
                $request->headers->remove('X-Forwarded-For');
            }
        }

        return $next($request);
    }
}
