<?php

use App\Services\ToolingMasterSyncService;
use Illuminate\Support\Facades\Artisan;

/*
 * Import master tooling dari terminal:
 *   php artisan tooling:import "storage/app/yahata tools (1).xlsx"
 *   php artisan tooling:import file.xlsx --sync-stock --pic="Admin Gudang"
 */
Artisan::command('tooling:import {path : Path file .xlsx} {--sync-stock : Samakan stok item lama dengan kolom K} {--pic= : Nama PIC}', function (ToolingMasterSyncService $sync) {
    $path = (string) $this->argument('path');
    $absolute = is_file($path) ? realpath($path) : base_path($path);

    if (! $absolute || ! is_file($absolute)) {
        $this->error("File tidak ditemukan: {$path}");

        return 1;
    }

    $result = $sync->import($absolute, (bool) $this->option('sync-stock'), $this->option('pic') ?: 'ARTISAN');

    $this->info("Referensi: {$result['reference_no']}");
    $this->table(['Baru', 'Diperbarui', 'Dilewati', 'Stok disesuaikan', 'Log stok awal'], [[
        $result['created'], $result['updated'], $result['skipped'], $result['stock_adjusted'], $result['initial_stock_logged'],
    ]]);

    foreach ($result['warnings'] as $warning) {
        $this->warn($warning);
    }

    foreach ($result['errors'] as $error) {
        $this->error($error);
    }

    return 0;
})->purpose('Import master tooling dari file Excel "control stock"');

/*
 * Uji SSO Superapps tanpa Superapps (hanya untuk uji lokal / server uji):
 *   php artisan sso:tiket 90011
 * → mencetak URL /sso#tiket=... yang berlaku 60 detik & sekali pakai.
 */
Artisan::command('sso:tiket {nik : NIK karyawan (harus sama dengan kolom nik akun)} {--ttl=60 : Masa berlaku (detik, maks 120)}', function () {
    if (! \App\Support\SsoTicket::isConfigured()) {
        $this->error('SSO_SECRET di .env belum diisi (minimal 32 karakter). Buat dengan: php -r "echo bin2hex(random_bytes(32));"');

        return 1;
    }

    $ttl = max(1, min((int) $this->option('ttl'), \App\Support\SsoTicket::MAX_TTL));
    $tiket = \App\Support\SsoTicket::make((string) $this->argument('nik'), $ttl);

    $this->info("Buka URL ini di browser dalam {$ttl} detik (sekali pakai):");
    $this->line(rtrim((string) config('app.url'), '/').'/sso#tiket='.$tiket);

    return 0;
})->purpose('Buat tiket SSO Superapps untuk uji coba');

/*
 * Buat / perbarui akun ADMIN dengan aman (password diketik tersembunyi, tidak tersimpan di git).
 * Dipakai untuk admin pertama di server baru — JANGAN pakai AdminUserSeeder di server online.
 *   php artisan admin:create --name="Mas Sigit" --email=sigit@yahata.co.id --nik=90011
 * Ke database Neon dari laptop (PowerShell):
 *   $env:DB_URL="postgresql://...neon.tech/neondb?sslmode=require"; php artisan admin:create ...; Remove-Item Env:DB_URL
 */
Artisan::command('admin:create {--name= : Nama lengkap} {--email= : Email untuk login} {--nik= : NIK karyawan (wajib sama dengan Superapps)}', function () {
    $name = trim((string) ($this->option('name') ?: $this->ask('Nama lengkap')));
    $email = mb_strtolower(trim((string) ($this->option('email') ?: $this->ask('Email'))));
    $nik = trim((string) ($this->option('nik') ?? $this->ask('NIK (kosongkan bila belum ada)', '')));

    $validator = \Illuminate\Support\Facades\Validator::make(compact('name', 'email', 'nik'), [
        'name' => ['required', 'max:100'],
        'email' => ['required', 'email', 'max:150'],
        'nik' => ['nullable', 'regex:/^[0-9]{3,30}$/'],
    ], ['nik.regex' => 'NIK hanya angka (3–30 digit).']);

    if ($validator->fails()) {
        foreach ($validator->errors()->all() as $error) {
            $this->error($error);
        }

        return 1;
    }

    $nikOwner = $nik === '' ? null : \App\Models\User::query()->where('nik', $nik)->where('email', '!=', $email)->first();

    if ($nikOwner) {
        $this->error("NIK {$nik} sudah dipakai akun lain ({$nikOwner->email}).");

        return 1;
    }

    $password = (string) $this->secret('Password (min. 8 karakter, tidak tampil saat diketik)');

    if (mb_strlen($password) < 8 || $password !== (string) $this->secret('Ulangi password')) {
        $this->error('Password kurang dari 8 karakter atau tidak sama.');

        return 1;
    }

    $user = \App\Models\User::query()->updateOrCreate(['email' => $email], [
        'name' => $name,
        'nik' => $nik === '' ? null : $nik,
        'role' => \App\Models\User::ROLE_ADMIN,
        'status' => \App\Enums\UserStatus::Active,
        'password' => $password,
        'must_change_password' => false,
    ]);

    $this->info(($user->wasRecentlyCreated ? 'Admin dibuat' : 'Admin diperbarui').": {$user->name} <{$user->email}>".($user->nik ? " NIK {$user->nik}" : ''));

    return 0;
})->purpose('Buat / perbarui akun admin dengan aman');
