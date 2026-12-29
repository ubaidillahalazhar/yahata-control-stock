<?php

namespace Tests\Feature;

use App\Models\DamageReport;
use App\Models\ToolsInventory;
use App\Models\ToolStation;
use App\Models\ToolUsageLog;
use App\Services\ToolLifeService;
use App\Services\ToolStationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Multi-station: satu baris master di beberapa station (Step "4# 5# 6#"). Life, aktivasi & siklus
 * per station; status baris master = station terburuk; stok tetap satu angka.
 */
class MultiStationTest extends TestCase
{
    use RefreshDatabase;

    private ToolsInventory $tool;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-11-30 10:00:00');
        $this->tool = ToolsInventory::factory()->create([
            'step' => '4# 5# 6#',
            'life_time' => 100_000,
            'current_stock' => 10,
        ]);
    }

    /** @return array<string, ToolStation> keyed by code */
    private function stations(): array
    {
        return ToolStation::query()->where('tool_id', $this->tool->id)->get()->keyBy('code')->all();
    }

    private function replaceNew(array $stationCodes, array $override = []): TestResponse
    {
        $stations = $this->stations();

        return $this->post('/damage-reports', [
            'tool_id' => $this->tool->id,
            'operator_name' => 'Operator',
            'shift' => 1,
            'qty_replaced' => max(1, count($stationCodes)),
            'damage_reason' => 'CHIPPING',
            'action' => 'REPLACE_NEW',
            'station_ids' => array_map(fn (string $code): int => $stations[$code]->id, $stationCodes),
            ...$override,
        ]);
    }

    #[Test]
    public function stations_come_from_the_step_column(): void
    {
        $this->assertSame(['4#', '5#', '6#'], array_keys($this->stations()));

        $single = ToolsInventory::factory()->create(['step' => '2#']);
        $this->assertSame(['2#'], $single->stations()->pluck('code')->all());

        $this->assertSame(['3#', '4#', '6#'], ToolStationService::codesFromStep('3#4#6#'));
        $this->assertSame(['Utama'], ToolStationService::codesFromStep(null));
    }

    #[Test]
    public function the_pic_must_tick_which_station_was_replaced(): void
    {
        $this->replaceNew([])->assertSessionHasErrors('station_ids');
        $this->assertSame(0, DamageReport::query()->count());
    }

    #[Test]
    public function replacing_one_station_activates_only_that_station(): void
    {
        $this->replaceNew(['4#'])->assertSessionHasNoErrors();

        $stations = $this->stations();
        $this->assertTrue($stations['4#']->isLifeTracked());
        $this->assertFalse($stations['5#']->isLifeTracked());
        $this->assertTrue($this->tool->fresh()->isLifeTracked(), 'Tool dilacak bila minimal 1 station dilacak');
        $this->assertSame(['4#'], DamageReport::query()->firstOrFail()->station_codes);
        $this->assertSame(9, $this->tool->fresh()->current_stock, 'Stok tetap satu angka per baris master');
    }

    #[Test]
    public function usage_adds_to_every_active_station_and_the_tool_shows_the_worst(): void
    {
        $life = app(ToolLifeService::class);

        $this->travelTo('2026-11-10 08:00:00');
        $this->replaceNew(['4#', '5#'])->assertSessionHasNoErrors();
        $life->recordUsage($this->tool->id, '2026-11-15', 60_000, 'Sari');

        // 5# diganti lagi → hanya 5# mulai dari 0.
        $this->travelTo('2026-11-20 08:00:00');
        $this->replaceNew(['5#'], ['actual_shot_count' => 60_000])->assertSessionHasNoErrors();
        $life->recordUsage($this->tool->id, '2026-11-25', 25_000, 'Sari');

        $stations = $this->stations();
        $this->assertSame(85_000, $stations['4#']->life_used);
        $this->assertSame(25_000, $stations['5#']->life_used);
        $this->assertSame(0, $stations['6#']->life_used, 'Belum dilacak');

        $tool = $this->tool->fresh();
        $this->assertSame(85_000, $tool->life_used, 'Status tool = station terburuk');
        $this->assertSame('ORDER', $tool->lifeSummary()['life_status']);

        $this->get('/control-stock')->assertInertia(fn ($page) => $page
            ->where('tools.0.life_station', '4#')
            ->has('tools.0.stations', 3)
            ->where('tools.0.stations.1.life_used', 25_000));
    }

    #[Test]
    public function the_counter_is_compared_with_the_oldest_replaced_station(): void
    {
        $life = app(ToolLifeService::class);

        $this->travelTo('2026-11-01 08:00:00');
        $this->replaceNew(['4#', '5#', '6#'])->assertSessionHasNoErrors();
        $life->recordUsage($this->tool->id, '2026-11-05', 30_000, 'Sari');
        $this->travelTo('2026-11-10 08:00:00');
        $this->replaceNew(['6#'], ['actual_shot_count' => 30_000])->assertSessionHasNoErrors();
        $life->recordUsage($this->tool->id, '2026-11-12', 10_000, 'Sari');

        // 4# = 40.000, 6# = 10.000 → diganti bersama: pembanding counter = 40.000.
        $this->travelTo('2026-11-20 08:00:00');
        $this->replaceNew(['4#', '6#'], ['actual_shot_count' => 41_000])->assertSessionHasNoErrors();

        $report = DamageReport::query()->latest('id')->firstOrFail();
        $this->assertSame(40_000, $report->system_shot_count);
        $this->assertSame(1_000, $report->shot_variance);
        $this->assertSame(['4#', '6#'], $report->station_codes);

        $stations = $this->stations();
        $this->assertSame(0, $stations['4#']->life_used);
        $this->assertSame(40_000, $stations['5#']->life_used, 'Station yang tidak dicentang tetap berjalan');
        $this->assertSame(0, $stations['6#']->life_used);
        $this->assertSame(1, ToolUsageLog::query()->where('type', 'ADJUST')->count(), 'Satu koreksi count per laporan');
    }

    #[Test]
    public function production_rows_count_per_station_activation_time(): void
    {
        $this->travelTo('2026-11-30 08:00:00');
        $this->replaceNew(['4#'])->assertSessionHasNoErrors();
        $this->travelTo('2026-11-30 12:00:00');
        $this->replaceNew(['5#'])->assertSessionHasNoErrors();

        $life = app(ToolLifeService::class);
        $life->replaceProductionUsage([
            ['tool_id' => $this->tool->id, 'usage_date' => '2026-11-30', 'usage_at' => '2026-11-30 10:00:00', 'qty' => 1_000, 'pic_name' => 'Sari', 'notes' => null, 'batch_no' => 'PLT-TEST'],
            ['tool_id' => $this->tool->id, 'usage_date' => '2026-11-30', 'usage_at' => '2026-11-30 14:00:00', 'qty' => 500, 'pic_name' => 'Sari', 'notes' => null, 'batch_no' => 'PLT-TEST'],
        ], [], 'Admin', 'Test');

        $stations = $this->stations();
        $this->assertSame(1_500, $stations['4#']->life_used);
        $this->assertSame(500, $stations['5#']->life_used, 'Baris sebelum 5# aktif tidak dihitung untuk 5#');
        $this->assertSame(1_500, $this->tool->fresh()->life_used);
    }

    #[Test]
    public function admin_can_activate_a_single_station_manually(): void
    {
        $stations = $this->stations();

        $this->post("/tools/{$this->tool->id}/life-reset", [
            'usage_date' => '2026-11-30',
            'pic_name' => 'Admin',
            'station_ids' => [$stations['6#']->id],
        ])->assertSessionHasNoErrors()->assertSessionHas('success', fn (string $message): bool => str_contains($message, 'Station 6#'));

        $stations = $this->stations();
        $this->assertTrue($stations['6#']->isLifeTracked());
        $this->assertFalse($stations['4#']->isLifeTracked());

        // Station milik tool lain ditolak.
        $other = ToolsInventory::factory()->create(['step' => '1#']);
        $this->post("/tools/{$this->tool->id}/life-reset", [
            'usage_date' => '2026-11-30',
            'pic_name' => 'Admin',
            'station_ids' => [$other->stations()->value('id')],
        ])->assertSessionHasErrors('station_ids.0');
    }

    #[Test]
    public function admin_manages_stations_and_import_master_no_longer_overrides_them(): void
    {
        $stations = $this->stations();

        $this->post("/tools/{$this->tool->id}/stations", ['code' => '7 #'])->assertSessionHasNoErrors();
        $this->post("/tools/{$this->tool->id}/stations", ['code' => '7#'])->assertSessionHasErrors('code');
        $this->patch("/stations/{$stations['6#']->id}", ['code' => '8#'])->assertSessionHasNoErrors();
        $this->delete("/stations/{$stations['5#']->id}")->assertSessionHasNoErrors();
        $this->assertSame(['4#', '7#', '8#'], $this->tool->stations()->reorder('code')->pluck('code')->all());
        $this->assertTrue($this->tool->fresh()->stations_customized);

        // Station dengan riwayat tidak bisa dihapus.
        $this->replaceNew(['4#'])->assertSessionHasNoErrors();
        $this->delete("/stations/{$stations['4#']->id}")->assertSessionHasErrors('station');

        // Import master (Step berubah) tidak menimpa station yang sudah diatur admin.
        DB::table('tools_inventory')->where('id', $this->tool->id)->update(['step' => '1#']);
        ToolStationService::sync([$this->tool->id]);
        $this->assertSame(['4#', '7#', '8#'], $this->tool->stations()->reorder('code')->pluck('code')->all());

        // PIC tidak boleh mengatur station.
        $this->actingAs($this->createPic())->post("/tools/{$this->tool->id}/stations", ['code' => '9#']);
        $this->assertSame(3, $this->tool->stations()->count());
    }

    #[Test]
    public function import_master_follows_the_step_column_for_untouched_tools(): void
    {
        $this->replaceNew(['4#'])->assertSessionHasNoErrors();

        DB::table('tools_inventory')->where('id', $this->tool->id)->update(['step' => '5# 6# 7#']);
        ToolStationService::sync([$this->tool->id]);

        // 7# ditambah; 4# punya riwayat → tetap disimpan.
        $this->assertSame(['4#', '5#', '6#', '7#'], $this->tool->stations()->reorder('code')->pluck('code')->all());
    }

    #[Test]
    public function detail_page_shows_life_per_station(): void
    {
        $this->replaceNew(['5#'])->assertSessionHasNoErrors();
        app(ToolLifeService::class)->recordUsage($this->tool->id, '2026-11-30', 2_000, 'Sari');

        $this->get("/tools/{$this->tool->id}")->assertInertia(fn ($page) => $page
            ->has('lifeHistory.stations', 3)
            ->where('lifeHistory.stations.1.code', '5#')
            ->where('lifeHistory.stations.1.life_tracked', true)
            ->where('lifeHistory.stations.1.life_used', 2_000)
            ->where('lifeHistory.stations.1.cycle_no', 1)
            ->where('lifeHistory.stations.0.life_tracked', false)
            ->where('lifeHistory.cycle_no', 1)
            ->where('usageLogs.1.station_code', '5#'));
    }
}
