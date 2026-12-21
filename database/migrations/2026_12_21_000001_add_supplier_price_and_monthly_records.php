<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Data tambahan dari Excel master format baru (Des 2026): Supplier & Price per tool, dan rekap
 * bulanan (Beginning Book, IN / OUT per tanggal, Remark). Rekap hanya catatan dari Excel:
 * tidak mengubah current_stock dan terpisah dari stock_transactions.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tools_inventory', function (Blueprint $table) {
            $table->string('supplier_name')->nullable()->after('lead_time_days');
            $table->decimal('price', 15, 2)->nullable()->after('supplier_name')->comment('Rupiah per pcs');
        });

        Schema::create('tool_monthly_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tool_id')->constrained('tools_inventory')->cascadeOnDelete();
            $table->date('period')->comment('Tanggal 1 bulan rekap');
            $table->integer('beginning_book')->nullable();
            $table->json('in_daily')->comment('{"tanggal": qty}, hanya tanggal yang terisi');
            $table->json('out_daily')->comment('{"tanggal": qty}, hanya tanggal yang terisi');
            $table->integer('ending_actual')->comment('Current Stock di Excel saat upload');
            $table->text('remark')->nullable();
            $table->string('reference_no', 50)->comment('Import terakhir (IMP-...)');
            $table->timestamps();

            $table->unique(['tool_id', 'period']);
            $table->index('period');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tool_monthly_records');
        Schema::table('tools_inventory', function (Blueprint $table) {
            $table->dropColumn(['supplier_name', 'price']);
        });
    }
};
