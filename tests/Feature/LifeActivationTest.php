<?php

namespace Tests\Feature;

use App\Models\DamageReport;
use App\Models\ToolsInventory;
use App\Models\ToolUsageLog;
use App\Models\UsageImportBatch;
use App\Models\User;
use App\Services\ToolLifeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Aktivasi life per tool: life baru dilacak setelah tool diganti lewat form kerusakan
 * (Ganti Baru) atau diaktifkan manual oleh admin. Sebelum itu "Belum dilacak".
 */
class LifeActivationTest extends TestCase
{
    use RefreshDatabase;

    private ToolsInventory $tool;

    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-11-30 10:00:00');
        $this->tool = ToolsInventory::factory()->create([
            'machine_name' => 'CBP-136 (BF-01)',
            'part_no' => '983951-09011-C',
            'life_time' => 200_000,
            'current_stock' => 5,
        ]);
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    private function replaceNew(array $override = []): \Illuminate\Testing\TestResponse
    {
        return $this->post('/damage-reports', [
            'tool_id' => $this->tool->id,
            'operator_name' => 'Operator',
            'shift' => 1,
            'qty_replaced' => 1,
            'damage_reason' => 'CHIPPING',
            'action' => 'REPLACE_NEW',
            ...$override,
        ]);
    }

    /** Upload Machine Result berisi baris End (jam lengkap) untuk mesin + part tool ini, lalu terapkan. */
    private function importEnds(array $ends, string $startDate = '2026-11-01'): void
    {
        $this->post('/sync/usage-preview', ['start_date' => $startDate, 'usage_file' => $this->importFile($ends)])
            ->assertSessionHasNoErrors();
        $this->post('/sync/usage-apply', ['token' => session('usage_preview')['token']])->assertSessionHasNoErrors();
    }

    private function importFile(array $ends): UploadedFile
    {
        $rows = [['Machine Name', 'Input Date', 'Start/End', 'Input User', 'Operator', 'J/O No.', 'Lot No.', 'Part No.', "Result Q'ty (Pcs)"]];

        foreach ($ends as $i => [$at, $qty]) {
            $rows[] = ['CBP-136 (BF-01)', $at, 'Start', 'op', 'Sari', "JO-{$i}", "LOT-{$i}", '983951-09011-C', 0];
            $rows[] = ['CBP-136 (BF-01)', $at, 'End', 'op', '', "JO-{$i}", "LOT-{$i}", '983951-09011-C', $qty];
        }

        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();

        foreach ($rows as $r => $row) {
            foreach ($row as $c => $value) {
                is_string($value)
                    ? $sheet->getCell([$c + 1, $r + 1])->setValueExplicit($value, DataType::TYPE_STRING)
                    : $sheet->getCell([$c + 1, $r + 1])->setValue($value);
            }
        }

        $path = tempnam(sys_get_temp_dir(), 'mr').'.xlsx';
        (new Xlsx($spreadsheet))->save($path);
        $this->files[] = $path;

        return new UploadedFile($path, 'mr.xlsx', null, null, true);
    }

    #[Test]
    public function a_new_tool_is_not_tracked(): void
    {
        $this->tool->refresh();
        $this->assertFalse($this->tool->isLifeTracked());
        $this->assertSame(0, $this->tool->life_used);
        $this->assertSame('UNTRACKED', $this->tool->lifeSummary()['life_status']);

        $this->get('/')->assertInertia(fn ($page) => $page
            ->where('tools.0.life_tracked', false)
            ->where('tools.0.life_status', 'UNTRACKED')
            ->where('tools.0.life_level', 'none'));
    }

    #[Test]
    public function the_first_replace_new_report_activates_life_without_variance(): void
    {
        app(ToolLifeService::class)->recordUsage($this->tool->id, '2026-11-29', 150_000, 'Sari');

        // Shot count tool lama boleh kosong untuk tool yang belum dilacak.
        $this->replaceNew()->assertSessionHasNoErrors();

        $report = DamageReport::query()->latest('id')->firstOrFail();
        $this->assertNull($report->system_shot_count, 'Tidak ada angka sistem pembanding');
        $this->assertNull($report->shot_variance);
        $this->assertSame(0, ToolUsageLog::query()->where('type', 'ADJUST')->count(), 'Tidak ada koreksi count');
        $this->assertSame(4, $this->tool->fresh()->current_stock, 'Stok tetap terpotong');

        $this->tool->refresh();
        $this->assertTrue($this->tool->isLifeTracked());
        $this->assertSame('2026-11-30 10:00:00', $this->tool->life_started_at->format('Y-m-d H:i:s'), 'Mulai pada jam laporan');
        $this->assertSame(0, $this->tool->life_used);
    }

    #[Test]
    public function machine_result_rows_count_only_after_the_activation_time(): void
    {
        $this->travelTo('2026-11-30 08:00:00');
        $this->replaceNew()->assertSessionHasNoErrors();
        $this->travelTo('2026-11-30 18:00:00');

        $this->importEnds([
            ['30/11/2026 07:00', 5_000],  // sebelum ganti tool 08:00 → milik tool lama
            ['30/11/2026 09:00', 2_000],  // setelah → tool baru
            ['30/11/2026 15:00', 3_000],
        ]);

        $this->assertSame(5_000, $this->tool->fresh()->life_used);
        $this->assertSame(5_000, ToolLifeService::monthlyActuals($this->tool->id, ['2026-11'])['2026-11']['actual_qty'], 'Baris sebelum aktivasi tidak dicatat');
        $this->assertSame(2, ToolUsageLog::query()->where('type', 'USAGE')->count());
    }

    #[Test]
    public function machine_result_rows_of_inactive_tools_are_not_recorded(): void
    {
        $this->travelTo('2026-11-30 18:00:00');
        $file = $this->importFile([['30/11/2026 09:00', 2_000]]);

        $this->post('/sync/usage-preview', ['start_date' => '2026-11-01', 'usage_file' => $file])->assertSessionHasNoErrors();
        $preview = session('usage_preview');
        $this->assertSame('inactive', $preview['rows'][0]['status']);
        $this->assertSame(1, $preview['summary']['inactive_rows']);
        $this->assertSame(1, $preview['summary']['inactive_tools']);
        $this->assertSame(0, $preview['summary']['new_rows']);

        $this->post('/sync/usage-apply', ['token' => $preview['token']])->assertSessionHasErrors('usage_import');
        $this->assertSame(0, ToolUsageLog::query()->where('type', 'USAGE')->count(), 'Tidak masuk riwayat');
    }

    #[Test]
    public function only_active_tools_of_a_machine_and_part_are_recorded(): void
    {
        $other = ToolsInventory::factory()->create(['machine_name' => 'CBP-136 (BF-01)', 'part_no' => '983951-09011-C', 'life_time' => 200_000]);
        $this->activateLife($this->tool, '2026-11-01 00:00:00');
        $this->travelTo('2026-11-30 18:00:00');

        $this->importEnds([['30/11/2026 09:00', 2_000]]);

        $this->assertSame(2_000, $this->tool->fresh()->life_used);
        $this->assertSame(0, ToolUsageLog::query()->where('tool_id', $other->id)->count());
        $this->assertSame(1, UsageImportBatch::query()->count());
    }

    #[Test]
    public function manual_usage_is_rejected_until_life_is_active(): void
    {
        $this->post('/tool-usages', ['tool_id' => $this->tool->id, 'usage_date' => '2026-11-30', 'qty' => 500, 'pic_name' => 'Sari'])
            ->assertSessionHasErrors('tool_id');
        $this->assertSame(0, ToolUsageLog::query()->count());

        $this->activateLife($this->tool, '2026-11-20 08:00:00');
        $this->post('/tool-usages', ['tool_id' => $this->tool->id, 'usage_date' => '2026-11-19', 'qty' => 500, 'pic_name' => 'Sari'])
            ->assertSessionHasErrors('usage_date');
        $this->post('/tool-usages', ['tool_id' => $this->tool->id, 'usage_date' => '2026-11-20', 'qty' => 500, 'pic_name' => 'Sari'])
            ->assertSessionHasNoErrors();
        $this->assertSame(500, $this->tool->fresh()->life_used);
    }

    #[Test]
    public function backdated_manual_activation_reminds_to_reupload(): void
    {
        $this->post("/tools/{$this->tool->id}/life-reset", ['usage_date' => '2026-11-20', 'pic_name' => 'Admin'])
            ->assertSessionHas('success', fn (string $message): bool => str_contains($message, 'Upload ulang file Machine Result dengan mulai tanggal 20/11/2026'));

        // Upload ulang sejak 20/11 → pemakaian sejak aktivasi masuk.
        $this->importEnds([['21/11/2026 09:00', 3_000], ['19/11/2026 09:00', 9_000]], '2026-11-19');
        $this->assertSame(3_000, $this->tool->fresh()->life_used);
    }

    #[Test]
    public function tracked_tools_still_need_the_shot_count_and_get_a_variance(): void
    {
        $this->activateLife($this->tool, '2026-11-01 00:00:00');
        app(ToolLifeService::class)->recordUsage($this->tool->id, '2026-11-20', 10_000, 'Sari');

        $this->replaceNew()->assertSessionHasErrors('actual_shot_count');
        $this->replaceNew(['actual_shot_count' => 10_500])->assertSessionHasNoErrors();

        $report = DamageReport::query()->latest('id')->firstOrFail();
        $this->assertSame(10_000, $report->system_shot_count);
        $this->assertSame(500, $report->shot_variance);
    }

    #[Test]
    public function pending_count_on_an_activation_report_adds_no_variance(): void
    {
        $this->replaceNew(['count_pending' => true])->assertSessionHasNoErrors();
        $report = DamageReport::query()->latest('id')->firstOrFail();

        $this->post("/damage-reports/{$report->id}/count", ['actual_shot_count' => 90_000])->assertSessionHasNoErrors();

        $this->assertSame(90_000, $report->fresh()->actual_shot_count);
        $this->assertNull($report->fresh()->shot_variance);
        $this->assertSame(0, ToolUsageLog::query()->where('type', 'ADJUST')->count());
    }

    #[Test]
    public function admin_can_activate_manually_and_pic_cannot(): void
    {
        $admin = auth()->user();
        $this->actingAs($this->createPic())
            ->post("/tools/{$this->tool->id}/life-reset", ['usage_date' => '2026-11-30', 'pic_name' => 'x']);
        $this->assertFalse($this->tool->fresh()->isLifeTracked());

        $this->actingAs($admin)
            ->post("/tools/{$this->tool->id}/life-reset", ['usage_date' => '2026-11-30', 'pic_name' => 'Admin'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', fn (string $message): bool => str_contains($message, 'mulai dilacak'));

        $this->assertSame('2026-11-30 10:00', $this->tool->fresh()->life_started_at->format('Y-m-d H:i'));
    }

    #[Test]
    public function cancelling_the_only_activation_makes_the_tool_untracked_again(): void
    {
        $this->activateLife($this->tool, '2026-11-01 00:00:00');
        app(ToolLifeService::class)->recordUsage($this->tool->id, '2026-11-20', 10_000, 'Sari');
        $this->assertSame(10_000, $this->tool->fresh()->life_used);

        $reset = ToolUsageLog::query()->where('type', 'RESET')->firstOrFail();
        $this->post("/tool-usages/{$reset->id}/cancel", ['pic_name' => 'Admin'])->assertSessionHasNoErrors();

        $this->tool->refresh();
        $this->assertFalse($this->tool->isLifeTracked());
        $this->assertSame(0, $this->tool->life_used);
    }

    #[Test]
    public function detail_page_shows_cycles_and_last_used(): void
    {
        $life = app(ToolLifeService::class);
        $this->activateLife($this->tool, '2026-11-01 07:00:00');
        $life->recordUsage($this->tool->id, '2026-11-10', 120_000, 'Sari');
        $this->travelTo('2026-11-20 13:15:00');
        $this->replaceNew(['actual_shot_count' => 120_000])->assertSessionHasNoErrors();
        $this->travelTo('2026-11-30 10:00:00');
        $life->recordUsage($this->tool->id, '2026-11-25', 7_000, 'Sari');

        $this->get("/tools/{$this->tool->id}")->assertInertia(fn ($page) => $page
            ->where('tool.life_tracked', true)
            ->where('tool.life_started_display', '20/11/2026 13:15')
            ->where('lifeHistory.cycle_no', 2)
            ->where('lifeHistory.cycles.0.no', 2)
            ->where('lifeHistory.cycles.0.is_current', true)
            ->where('lifeHistory.cycles.0.life_used', 7_000)
            ->where('lifeHistory.cycles.1.life_used', 120_000)
            ->where('lifeHistory.cycles.1.ended_display', '20/11/2026 13:15')
            ->where('lifeHistory.last_used_display', '25/11/2026')
            ->where('lifeHistory.total_used', 127_000));
    }
}
