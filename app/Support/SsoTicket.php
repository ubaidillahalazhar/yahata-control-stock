<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;

/**
 * Tiket SSO Superapps YFI (format wajib sama persis dengan panduan @tanny / Safety Patrol):
 *
 *   tiket = B . "." . hex( HMAC-SHA256(B, SSO_SECRET) )
 *   B     = base64url("<nik>|<exp>") tanpa padding "="
 *   exp   = detik unix UTC (waktu dibuat + 60)
 *
 * Ditolak bila: tanda tangan salah, kedaluwarsa, exp > 120 detik ke depan, atau sudah pernah dipakai.
 * Catatan "sudah dipakai" disimpan di cache → CACHE_STORE harus database/file/redis (bukan array).
 */
class SsoTicket
{
    /** Tiket yang berlaku lebih dari 2 menit ke depan ditolak (jam salah / dipalsukan). */
    public const MAX_TTL = 120;

    /** Pembuat tiket — hanya untuk uji lokal (php artisan sso:tiket <nik>). */
    public static function make(string $nik, int $ttl = 60): string
    {
        $b = rtrim(strtr(base64_encode($nik.'|'.(time() + $ttl)), '+/', '-_'), '=');

        return $b.'.'.hash_hmac('sha256', $b, self::secret());
    }

    /** NIK bila tiket sah, belum kedaluwarsa, dan belum pernah dipakai. Selain itu null. */
    public static function nik(string $tiket): ?string
    {
        [$b, $sig] = explode('.', $tiket, 2) + [1 => ''];

        if ($b === '' || ! hash_equals(hash_hmac('sha256', $b, self::secret()), $sig)) {
            return null;
        }

        [$nik, $exp] = explode('|', (string) base64_decode(strtr($b, '-_', '+/')), 2) + [1 => ''];
        $left = (int) $exp - time();

        if ($nik === '' || ! ctype_digit($exp) || $left < 0 || $left > self::MAX_TTL) {
            return null;
        }

        // Sekali pakai: tanda tangan dicatat sampai tiket kedaluwarsa.
        return Cache::add("sso:{$sig}", true, $left + 1) ? $nik : null;
    }

    public static function isConfigured(): bool
    {
        return strlen((string) config('services.sso.secret')) >= 32;
    }

    private static function secret(): string
    {
        abort_unless(self::isConfigured(), 503, 'SSO belum dikonfigurasi (SSO_SECRET di .env, minimal 32 karakter).');

        return (string) config('services.sso.secret');
    }
}
