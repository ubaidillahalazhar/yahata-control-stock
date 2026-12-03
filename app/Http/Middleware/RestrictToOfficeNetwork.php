<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * Halaman web hanya boleh dibuka dari jaringan kantor (IP publik kantor di OFFICE_ALLOWED_IPS).
 *
 * Lapisan tambahan, BUKAN pengganti login. Dipasang di grup `web`; tidak berlaku untuk
 * /up (health check hosting) dan /api (dilindungi kunci API Superapps).
 * Daftar IP kosong saat filter aktif → semua ditolak (gagal tertutup), tetapi halaman
 * tolakan menampilkan IP pengunjung agar admin bisa langsung mendaftarkannya.
 */
class RestrictToOfficeNetwork
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('office.restrict')) {
            return $next($request);
        }

        $ip = (string) $request->ip();
        $allowed = config('office.allowed_ips', []);

        if ($allowed !== [] && IpUtils::checkIp($ip, $allowed)) {
            return $next($request);
        }

        Log::warning('Akses ditolak: di luar jaringan kantor', [
            'ip' => $ip,
            'path' => $request->path(),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 200),
        ]);

        // Info teknis untuk admin saat menyetel proxy/CDN (hanya data milik pengunjung sendiri).
        $trace = array_filter([
            'CF-Connecting-IP' => $request->server('HTTP_CF_CONNECTING_IP'),
            'True-Client-IP' => $request->server('HTTP_TRUE_CLIENT_IP'),
            'X-Forwarded-For' => $request->server('HTTP_X_FORWARDED_FOR'),
        ]);

        return response()->view('errors.office-network', ['ip' => $ip, 'trace' => $trace], 403);
    }
}
