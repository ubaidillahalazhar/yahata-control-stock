<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Multi-station: satu baris master bisa dipasang di beberapa station (Step "4# 5# 6#").
 * Life, aktivasi & siklus dilacak PER STATION; stok tetap satu angka per baris master.
 *
 * - tool_stations.life_used / life_started_at = cache per station (dihitung ulang dari log).
 * - tool_usage_logs.station_id: diisi untuk RESET (ganti tool / aktivasi station itu).
 *   USAGE tetap per tool: setiap baris End menambah life semua station yang aktif.
 * - damage_reports.station_codes: station yang dicentang PIC saat Ganti Baru (snapshot kode).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tool_stations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tool_id')->constrained('tools_inventory')->cascadeOnDelete();
            $table->string('code', 20)->comment('Mis. 4#; dari kolom Step master');
            $table->unsignedSmallInteger('position')->default(0);
            $table->unsignedBigInteger('life_used')->default(0)->comment('Cache life siklus sekarang');
            $table->timestamp('life_started_at')->nullable()->comment('Cache awal siklus; null = belum dilacak');
            $table->timestamps();

            $table->unique(['tool_id', 'code']);
        });

        Schema::table('tools_inventory', function (Blueprint $table) {
            $table->boolean('stations_customized')->default(false)
                ->comment('Station diubah admin → tidak diselaraskan lagi dari kolom Step saat import master');
        });

        Schema::table('tool_usage_logs', function (Blueprint $table) {
            $table->foreignId('station_id')->nullable()->after('tool_id')
                ->constrained('tool_stations')->restrictOnDelete();
        });

        Schema::table('damage_reports', function (Blueprint $table) {
            $table->json('station_codes')->nullable()->comment('Station yang diganti (Ganti Baru)');
        });

        $this->backfill();
    }

    /**
     * Station dari kolom Step untuk semua tool. RESET lama (sebelum multi-station) tidak tahu
     * station mana yang diganti → dianggap berlaku untuk SEMUA station tool itu.
     */
    private function backfill(): void
    {
        $now = now();

        DB::table('tools_inventory')->orderBy('id')->select(['id', 'step', 'life_used', 'life_started_at'])
            ->chunk(500, function ($tools) use ($now): void {
                foreach ($tools as $tool) {
                    preg_match_all('/(\d+)\s*#/', (string) $tool->step, $matches);
                    $codes = array_values(array_unique(array_map(fn (string $n): string => ((int) $n).'#', $matches[1])));
                    $codes = $codes === [] ? [mb_substr(trim((string) $tool->step), 0, 20) ?: 'Utama'] : $codes;

                    $stationIds = [];

                    foreach ($codes as $position => $code) {
                        $stationIds[] = DB::table('tool_stations')->insertGetId([
                            'tool_id' => $tool->id,
                            'code' => $code,
                            'position' => $position,
                            'life_used' => (int) $tool->life_used,
                            'life_started_at' => $tool->life_started_at,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                    }

                    $resets = DB::table('tool_usage_logs')->where('tool_id', $tool->id)->where('type', 'RESET')->whereNull('station_id')->get();

                    foreach ($resets as $reset) {
                        DB::table('tool_usage_logs')->where('id', $reset->id)->update(['station_id' => $stationIds[0]]);

                        foreach (array_slice($stationIds, 1) as $stationId) {
                            $copy = (array) $reset;
                            unset($copy['id']);
                            $copy['station_id'] = $stationId;
                            DB::table('tool_usage_logs')->insert($copy);
                        }
                    }
                }
            });
    }

    public function down(): void
    {
        // Salinan RESET per station dibuang: sisakan satu RESET per tool (station pertama).
        $first = DB::table('tool_stations')->selectRaw('MIN(id)')->groupBy('tool_id');
        DB::table('tool_usage_logs')->whereNotNull('station_id')->whereNotIn('station_id', $first)->delete();

        Schema::table('damage_reports', function (Blueprint $table) {
            $table->dropColumn('station_codes');
        });

        Schema::table('tool_usage_logs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('station_id');
        });

        Schema::table('tools_inventory', function (Blueprint $table) {
            $table->dropColumn('stations_customized');
        });

        Schema::dropIfExists('tool_stations');
    }
};
