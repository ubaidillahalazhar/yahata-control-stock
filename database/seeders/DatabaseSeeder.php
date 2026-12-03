<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Database awal yang bersih: hanya akun admin (Mas Sigit & Pak Apri).
     * Data master tooling diisi lewat web: Sinkronisasi Excel → Import Master.
     *
     * Khusus laptop development — jangan dijalankan ke server online
     * (password contoh tertulis di AdminUserSeeder).
     */
    public function run(): void
    {
        $this->call(AdminUserSeeder::class);
    }
}
