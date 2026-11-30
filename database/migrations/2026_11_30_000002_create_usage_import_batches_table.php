<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Batch import Machine Result dengan nama yang mudah dibaca: "Batch 1 Collar"
 * (nomor urut upload PER KATEGORI + kolom Category file): Batch 1 Collar, Batch 1 Bolt, Batch 2 Collar. batch_no (PLT-...) tetap jadi kunci di tool_usage_logs.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('usage_import_batches', function (Blueprint $table) {
            $table->id();
            $table->string('batch_no', 40)->unique();
            $table->unsignedInteger('seq')->comment('Nomor urut upload per kategori: Batch 1, 2, ...');
            $table->string('category', 120)->nullable()->comment('Kolom Category file Machine Result');
            $table->unique(['category', 'seq']);
            $table->string('file_name')->nullable();
            $table->date('start_date')->nullable();
            $table->string('created_by', 100)->nullable();
            $table->timestamps();
        });

        // Batch lama (sebelum tabel ini ada, tanpa kategori) diberi nomor urut sesuai waktu import.
        $old = DB::table('tool_usage_logs')
            ->whereNotNull('batch_no')
            ->groupBy('batch_no')
            ->selectRaw('batch_no, MIN(created_at) AS created_at')
            ->orderBy('created_at')
            ->get();

        foreach ($old as $i => $batch) {
            DB::table('usage_import_batches')->insert([
                'batch_no' => $batch->batch_no,
                'seq' => $i + 1,
                'created_at' => $batch->created_at,
                'updated_at' => $batch->created_at,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('usage_import_batches');
    }
};
