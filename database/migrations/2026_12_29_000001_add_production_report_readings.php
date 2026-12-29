<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Import Production Report: angka Q'ty per jam disimpan SATU kali per mesin + part (bukan per tool),
 * supaya life bisa dihitung ulang saat laporan ganti tool terlambat. Dihapus otomatis setelah 3 bulan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('machine_readings', function (Blueprint $table) {
            $table->id();
            $table->string('machine_key', 100)->index()->comment('Nama mesin master, dinormalisasi');
            $table->string('reading_key', 190)->comment('machine_key|part');
            $table->dateTime('read_at');
            $table->unsignedBigInteger('qty')->comment("Q'ty (Pcs) apa adanya dari file");
            $table->boolean('is_hourly')->default(false)->comment('true = hasil per jam (GR/SL); false = angka naik per cycle');
            $table->boolean('is_anchor')->default(false)->comment('Hanya patokan awal cycle, tidak dihitung sebagai pemakaian');
            $table->string('machine_name', 150);
            $table->string('part_no', 100);
            $table->string('operator', 100)->nullable();
            $table->string('batch_no', 40)->nullable()->index();
            $table->timestamps();

            $table->index(['reading_key', 'read_at']);
        });

        Schema::table('tool_usage_logs', function (Blueprint $table) {
            $table->string('reading_key', 190)->nullable()->index()->comment('Asal mesin|part (Production Report)');
            $table->dateTime('reading_from')->nullable()->comment('Jam angka pertama; usage_at = jam angka terakhir');
            $table->unsignedBigInteger('source_qty')->nullable()->comment('Hasil hitungan sistem (pembanding koreksi admin)');
            $table->boolean('reading_locked')->default(false)->comment('Diubah manual: tidak ditimpa hitung ulang');
            $table->boolean('needs_check')->default(false)->comment('Hitungan sistem berubah setelah dikoreksi admin');
        });

        Schema::table('damage_reports', function (Blueprint $table) {
            $table->dateTime('replaced_at')->nullable()->comment('Waktu tool diganti bila laporan terlambat; null = reported_at');
        });
    }

    public function down(): void
    {
        Schema::table('damage_reports', fn (Blueprint $table) => $table->dropColumn('replaced_at'));

        Schema::table('tool_usage_logs', function (Blueprint $table) {
            $table->dropIndex(['reading_key']);
            $table->dropColumn(['reading_key', 'reading_from', 'source_qty', 'reading_locked', 'needs_check']);
        });

        Schema::dropIfExists('machine_readings');
    }
};
