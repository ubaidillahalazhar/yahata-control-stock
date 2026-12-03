<?php

/*
 * Pembatasan akses ke jaringan kantor (lihat docs/DEPLOY.md bagian "Jaringan kantor").
 *
 * Browser tidak bisa memberi tahu server nama WiFi. Yang dicek adalah alamat IP asal:
 * semua perangkat di WiFi kantor keluar ke internet lewat IP publik kantor yang sama.
 */

$list = static fn (?string $value): array => array_values(array_filter(array_map('trim', explode(',', (string) $value))));

return [

    // Sakelar utama. Default mati agar development di laptop tidak terkunci.
    // Server uji coba / produksi: OFFICE_IP_RESTRICTION=true. Darurat (semua terkunci): set false.
    'restrict' => filter_var(env('OFFICE_IP_RESTRICTION', false), FILTER_VALIDATE_BOOL),

    // IP publik kantor, pisahkan dengan koma. Boleh IP tunggal atau rentang CIDR,
    // mis. "103.75.54.228" atau "103.75.54.228,203.0.113.0/29".
    'allowed_ips' => $list(env('OFFICE_ALLOWED_IPS')),

    // Server di belakang proxy (Render, Nginx, Cloudflare) → "*" agar IP asli pengunjung
    // dibaca dari header X-Forwarded-For. Kosongkan bila aplikasi diakses langsung.
    'trusted_proxies' => env('TRUSTED_PROXIES'),

    // Header berisi IP asli pengunjung yang diisi CDN di depan hosting.
    // Render (di belakang Cloudflare): CF-Connecting-IP. Kosongkan bila tidak ada CDN —
    // header ini HANYA aman bila semua lalu lintas pasti lewat CDN tersebut.
    'client_ip_header' => env('OFFICE_CLIENT_IP_HEADER'),

];
