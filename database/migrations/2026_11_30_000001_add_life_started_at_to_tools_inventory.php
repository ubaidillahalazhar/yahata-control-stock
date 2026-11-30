<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Aktivasi life per tool. life_started_at = awal siklus tool yang sedang terpasang
 * (waktu Ganti Tool terakhir yang aktif). NULL = "Belum dilacak": life tidak dihitung,
 * tanpa persen & tanpa ORDER. Cache — dihitung ulang dari tool_usage_logs (RESET aktif terakhir).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tools_inventory', function (Blueprint $table) {
            $table->timestamp('life_started_at')->nullable()->after('life_used')
                ->comment('Awal siklus life sekarang; NULL = belum dilacak');
        });
    }

    public function down(): void
    {
        Schema::table('tools_inventory', function (Blueprint $table) {
            $table->dropColumn('life_started_at');
        });
    }
};
