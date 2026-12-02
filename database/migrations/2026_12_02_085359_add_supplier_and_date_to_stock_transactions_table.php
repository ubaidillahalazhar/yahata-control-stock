<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('stock_transactions', function (Blueprint $table) {
            $table->date('transaction_date')->nullable()->after('type');
            $table->string('supplier', 150)->nullable()->after('reference_no');
        });

        // Isi transaksi lama dengan tanggal dari created_at agar tidak kosong
        DB::statement('UPDATE stock_transactions SET transaction_date = CAST(created_at AS DATE) WHERE transaction_date IS NULL');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('stock_transactions', function (Blueprint $table) {
            $table->dropColumn(['transaction_date', 'supplier']);
        });
    }
};