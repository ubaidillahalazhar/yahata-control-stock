<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rack_slots', function (Blueprint $table) {
            $table->id();
            $table->string('slot_code', 20)->unique();       // A1..D18
            $table->string('zone_name', 100)->default('Ruang Tooling Utama')->index();
            $table->string('row_group', 5)->index();         // A, B, C, D
            $table->string('bay_group', 20)->index();        // A1-A6, A7-A12, A13-A18
            $table->unsignedSmallInteger('slot_number');     // 1..18
            $table->string('status', 20)->default('free')->index(); // occupied | free
            $table->timestamps();
        });

        Schema::create('storage_boxes', function (Blueprint $table) {
            $table->id();
            $table->string('qr_token', 32)->unique();        // Permanen: BX-A07-1 (melekat di box)
            $table->string('layout_key', 60)->nullable()->unique(); // Kunci stabil untuk re-import tanpa reset
            $table->foreignId('rack_slot_id')->nullable()->constrained('rack_slots')->nullOnDelete();
            $table->unsignedSmallInteger('sub_index')->default(1);
            $table->string('part_label', 150);               // Nama lengkap (Sheet3)
            $table->string('short_label', 150)->nullable();  // Nama ringkas (Sheet4)
            $table->unsignedSmallInteger('qty_box')->default(1);
            $table->string('slot_qty_spec', 30)->nullable(); // Nilai asli kolom QTY BOX (mis. 2.1.1)
            $table->string('status', 20)->default('active')->index(); // active | inactive
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('storage_box_tool', function (Blueprint $table) {
            $table->id();
            $table->foreignId('storage_box_id')->constrained('storage_boxes')->cascadeOnDelete();
            $table->foreignId('tool_id')->constrained('tools_inventory')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['storage_box_id', 'tool_id']);
        });

        Schema::create('rack_relayout_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('storage_box_id')->nullable()->constrained('storage_boxes')->nullOnDelete();
            $table->string('action', 30)->index();           // move_box | swap_boxes | move_zone | import_layout | reset_layout | link_tools
            $table->string('from_slot_code', 20)->nullable();
            $table->string('to_slot_code', 20)->nullable();
            $table->string('from_zone', 100)->nullable();
            $table->string('to_zone', 100)->nullable();
            $table->text('reason')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        if (! Schema::hasColumn('tools_inventory', 'qr_token')) {
            Schema::table('tools_inventory', function (Blueprint $table) {
                $table->string('qr_token', 32)->nullable()->unique()->after('rack_location');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('tools_inventory', 'qr_token')) {
            Schema::table('tools_inventory', function (Blueprint $table) {
                $table->dropUnique(['qr_token']);
                $table->dropColumn('qr_token');
            });
        }

        Schema::dropIfExists('rack_relayout_logs');
        Schema::dropIfExists('storage_box_tool');
        Schema::dropIfExists('storage_boxes');
        Schema::dropIfExists('rack_slots');
    }
};