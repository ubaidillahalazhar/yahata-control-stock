<?php

$list = static fn (?string $value): array => array_values(array_filter(array_map('trim', explode(',', (string) $value))));

return [

    /*
     * SSO Superapps YFI ("pintu"): kunci HMAC untuk memeriksa tiket /sso#tiket=...
     * Minimal 32 karakter, berbeda dari sistem lain, dev ≠ produksi. Jangan masuk git.
     */
    'sso' => [
        'secret' => env('SSO_SECRET'),
    ],

    /*
     * API ringkasan dashboard untuk Superapps ("jendela").
     * key         → dikirim server Superapps di header X-Superapps-Key (minimal 32 karakter).
     * allowed_ips → IP server Superapps (koma). Kosong = belum dibatasi IP (kunci tetap wajib).
     */
    'superapps' => [
        'key' => env('SUPERAPPS_API_KEY'),
        'allowed_ips' => $list(env('SUPERAPPS_ALLOWED_IPS')),

        // Alamat Superapps/YOS yang boleh menampilkan sistem ini di dalam iframe (mode tertanam),
        // mis. "http://localhost:8080,https://yos.yahata.co.id". Kosong = tidak boleh ditanam di mana pun.
        'embed_origins' => $list(env('EMBED_ALLOWED_ORIGINS')),
    ],

];
