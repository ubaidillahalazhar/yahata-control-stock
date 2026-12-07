<?php

namespace App\Http\Controllers;

use App\Enums\UserStatus;
use App\Models\User;
use App\Support\SsoTicket;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "Pintu" Superapps: karyawan klik card di Superapps → /sso#tiket=... → langsung masuk.
 *
 * Superapps menentukan BOLEH masuk; sistem ini tetap menentukan JADI APA (role) lewat akun
 * lokal yang NIK-nya sama. NIK tak terdaftar / akun tidak aktif ditolak, tanpa membuat akun baru.
 *
 * /sso?embed=1#tiket=... = dibuka di dalam iframe Superapps → "mode tertanam" (lihat AllowEmbedding).
 */
class SsoController extends Controller
{
    /** Halaman /sso: membaca tiket dari #hash (tidak pernah terkirim ke server/log), lalu POST. */
    public function show(): Response
    {
        return Inertia::render('Auth/Sso');
    }

    public function store(Request $request): RedirectResponse
    {
        $tiket = trim((string) $request->input('tiket', ''));

        if ($tiket === '' || strlen($tiket) > 500) {
            return $this->reject('Tiket masuk tidak ditemukan. Buka lagi dari Superapps.');
        }

        if (! SsoTicket::isConfigured()) {
            Log::error('SSO Superapps dipanggil tetapi SSO_SECRET belum diisi / kurang dari 32 karakter.');

            return $this->reject('Masuk lewat Superapps belum diaktifkan di sistem ini. Silakan login biasa atau hubungi admin.');
        }

        $nik = SsoTicket::nik($tiket);

        if ($nik === null) {
            Log::warning('SSO Superapps: tiket ditolak', ['ip' => $request->ip()]);

            return $this->reject('Tiket masuk tidak sah, kedaluwarsa, atau sudah dipakai. Buka lagi dari Superapps.');
        }

        $user = User::query()->where('nik', $nik)->where('status', UserStatus::Active)->first();

        if (! $user) {
            Log::warning('SSO Superapps: NIK tidak terdaftar / tidak aktif', ['nik' => $nik, 'ip' => $request->ip()]);

            return $this->reject(
                "NIK {$nik} belum terdaftar atau akunnya tidak aktif di sistem ini.",
                canRegister: true,
            );
        }

        // PC bersama: sesi milik orang lain diputus dulu agar tidak tercampur.
        if (Auth::check()) {
            Auth::logout();
            $request->session()->invalidate();
        }

        Auth::login($user);
        $request->session()->regenerate();

        // Dibuka dari dalam Superapps/YOS (iframe) → tampilan tanpa sidebar & tombol keluar.
        // Dibuka biasa (tab baru) → tampilan normal lagi.
        $request->session()->put('embed', $request->boolean('embed'));

        Log::info('SSO Superapps: login berhasil', ['user_id' => $user->id, 'nik' => $nik]);

        $redirect = redirect()->to($user->homeUrl());

        // Di dalam YOS tidak perlu sapaan: user sudah login di YOS.
        return $request->boolean('embed')
            ? $redirect
            : $redirect->with('success', sprintf('Halo %s, Anda masuk lewat Superapps.', $user->name));
    }

    /** Halaman hasil SSO yang ditolak: hanya peringatan + tautan login/registrasi. */
    public function rejected(Request $request): Response
    {
        $rejection = $request->session()->get('sso_rejected');

        return Inertia::render('Auth/SsoRejected', [
            'message' => $rejection['message'] ?? 'Masuk lewat Superapps gagal. Buka lagi dari Superapps.',
            'canRegister' => (bool) ($rejection['can_register'] ?? false),
        ]);
    }

    /**
     * SSO ditolak → sesi lama di browser ini (milik siapa pun) ikut diputus, agar YOS
     * tidak pernah menampilkan dashboard akun lain di balik pesan "NIK tidak terdaftar".
     */
    private function reject(string $message, bool $canRegister = false): RedirectResponse
    {
        if (Auth::check()) {
            Auth::logout();
        }

        request()->session()->invalidate();
        request()->session()->regenerateToken();

        return to_route('sso.rejected')->with('sso_rejected', [
            'message' => $message,
            'can_register' => $canRegister,
        ]);
    }
}
