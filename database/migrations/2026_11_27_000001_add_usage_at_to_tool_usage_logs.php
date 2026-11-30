<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Import Machine Result per "mulai tanggal" (bukan per periode bulan lagi).
 *
 * usage_at = tanggal + jam baris End. Kunci update import: tool (= mesin + part) + usage_at sama
 * → baris lama dibatalkan & diganti. import_period (kunci lama per bulan) tidak dipakai lagi.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tool_usage_logs', function (Blueprint $table) {
            $table->timestamp('usage_at')->nullable()->after('usage_date')
                ->comment('Tanggal + jam baris End Machine Result');
            $table->index(['tool_id', 'usage_at']);

            $table->dropIndex(['source', 'import_period']);
            $table->dropColumn('import_period');
        });
    }

    public function down(): void
    {
        Schema::table('tool_usage_logs', function (Blueprint $table) {
            $table->string('import_period', 7)->nullable()->after('batch_no')
                ->comment('Y-m periode import Machine Result');
            $table->index(['source', 'import_period']);

            $table->dropIndex(['tool_id', 'usage_at']);
            $table->dropColumn('usage_at');
        });
    }
};
