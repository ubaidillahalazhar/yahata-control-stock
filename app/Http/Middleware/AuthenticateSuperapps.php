<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pengaman semua /api/v1 (dipanggil server ke server, mis. Superapps "jendela"):
 * 1. Kunci API khusus (SUPERAPPS_API_KEY) di header `X-Superapps-Key` atau `Authorization: Bearer`.
 * 2. Bila SUPERAPPS_ALLOWED_IPS diisi → hanya IP server Superapps yang dilayani.
 * (Lapisan 3 & 4 — data ringkasan saja + throttle — ada di route/controller.)
 */
class AuthenticateSuperapps
{
    public function handle(Request $request, Closure $next): Response
    {
        $key = (string) config('services.superapps.key');

        if (strlen($key) < 32) {
            return response()->json(['message' => 'API belum dikonfigurasi (SUPERAPPS_API_KEY minimal 32 karakter).'], 503);
        }

        $given = (string) ($request->header('X-Superapps-Key') ?: $request->bearerToken());

        if ($given === '' || ! hash_equals($key, $given)) {
            Log::warning('API ditolak: kunci salah / kosong', ['ip' => $request->ip(), 'path' => $request->path()]);

            return response()->json(['message' => 'Kunci API tidak valid.'], 401);
        }

        $allowed = config('services.superapps.allowed_ips', []);

        if ($allowed !== [] && ! IpUtils::checkIp((string) $request->ip(), $allowed)) {
            Log::warning('API ditolak: IP bukan server Superapps', ['ip' => $request->ip(), 'path' => $request->path()]);

            return response()->json(['message' => 'Alamat IP tidak diizinkan.'], 403);
        }

        return $next($request);
    }
}
