<?php

namespace Tests\Feature;

use App\Models\DamageReport;
use App\Models\MachineReading;
use App\Models\ToolsInventory;
use App\Models\ToolUsageLog;
use App\Models\UsageImportBatch;
use App\Services\ToolLifeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\Attributes\Test;
use Tests\BuildsProductionReport;
use Tests\TestCase;

/**
 * Import Pemakaian Life Time (Day) dari export Production Report.
 */
class UsageImportTest extends TestCase
{
    use BuildsProductionReport;
    use RefreshDatabase;

    private const PART = '983951-09011-C';

    /** Cycle pertama BF-01 dari file asli. */
    private const FIRST_CYCLE = [['08:00', 3100], ['09:00', 6300], ['10:00', 9500], ['13:00', 10500], ['14:00', 13600]];

    private ToolsInventory $chuck;

    private ToolsInventory $cutDie;

    private ToolsInventory $otherPart;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-11-24 10:00:00');

        // Penulisan Machine Name di master berbeda urutan & tanda baca — tetap satu mesin.
        $this->chuck = $this->tool('BF-01 CBP-136', self::PART, 200_000);
        $this->cutDie = $this->tool('CBP-136 (BF-01)', self::PART, 1_000_000);
        $this->otherPart = $this->tool('BF-01 CBP-136', 'X4609532', 200_000);

        foreach ([$this->chuck, $this->cutDie, $this->otherPart] as $tool) {
            $this->activateLife($tool);
        }
    }

    private function tool(string $machine, string $part, int $lifeTime = 1_000_000): ToolsInventory
    {
        return ToolsInventory::factory()->create(['machine_name' => $machine, 'part_no' => $part, 'life_time' => $lifeTime, 'current_stock' => 9]);
    }

    /** @return list<list<mixed>> */
    private function cycle(array $hours, string $date = '04/Nov/2026'): array
    {
        return array_map(fn (array $hour): array => $this->hour("{$date} {$hour[0]}", $hour[1]), $hours);
    }

    /** @return list<int> pemakaian aktif tool ini, urut waktu */
    private function usage(ToolsInventory $tool): array
    {
        return ToolUsageLog::query()->active()->where('tool_id', $tool->id)->where('type', 'USAGE')
            ->orderBy('usage_at')->pluck('qty')->all();
    }

    private function replaceNew(ToolsInventory $tool, array $override = []): TestResponse
    {
        return $this->post('/damage-reports', [
            'tool_id' => $tool->id, 'operator_name' => 'Operator', 'shift' => 1, 'qty_replaced' => 1,
            'actual_shot_count' => 0, 'damage_reason' => 'CHIPPING', 'action' => 'REPLACE_NEW', ...$override,
        ]);
    }

    #[Test]
    public function only_the_last_value_of_each_cycle_counts_for_every_tool_of_that_machine_and_part(): void
    {
        $preview = $this->previewReport([
            ...$this->cycle(self::FIRST_CYCLE),
            ...$this->cycle([['15:00', 3300], ['16:00', 6900], ['17:00', 8800]]),
        ]);

        $this->assertSame([13_600, 8_800], array_column($preview['rows'], 'qty'));
        $this->assertSame('08:00–14:00', $preview['rows'][0]['time_display']);
        $this->assertSame(2, $preview['rows'][0]['recorded_tools']);
        $this->assertSame(0, MachineReading::query()->count(), 'Preview tidak menulis data');

        $this->applyReport($preview)->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertSame([13_600, 8_800], $this->usage($this->chuck));
        $this->assertSame(22_400, $this->chuck->fresh()->life_used);
        $this->assertSame(22_400, $this->cutDie->fresh()->life_used);
        $this->assertSame(0, $this->otherPart->fresh()->life_used);
        $this->assertSame(8, MachineReading::query()->count(), 'Angka per jam disimpan sekali, bukan per tool');

        $log = ToolUsageLog::query()->where('tool_id', $this->chuck->id)->where('qty', 8_800)->firstOrFail();
        $this->assertSame('production_report', $log->source->value);
        $this->assertSame('2026-11-04 17:00', $log->usage_at->format('Y-m-d H:i'));
        $this->assertSame('Saipul', $log->pic_name);
        $this->assertSame([13_600, 22_400], [$log->life_used_before, $log->life_used_after]);
        $this->assertSame(22_400, ToolLifeService::monthlyActuals($this->chuck->id, ['2026-11'])['2026-11']['actual_qty']);
        $this->assertSame('Batch 1 Production Report', UsageImportBatch::query()->firstOrFail()->label());
    }

    #[Test]
    public function job_order_and_comment_are_ignored(): void
    {
        // J/O berganti tanpa angka turun = cycle yang sama; komentar "total" bukan patokan.
        $this->importReport([
            $this->hour('11/Nov/2026 19:00', 14_700, jo: '43377-1'),
            $this->hour('11/Nov/2026 19:55', 17_000, jo: '43432-1', comment: 'TOTAL 99.999 PCS'),
        ]);

        $this->assertSame([17_000], $this->usage($this->chuck));
    }

    #[Test]
    public function a_cycle_crossing_midnight_is_split_per_day(): void
    {
        $this->importReport([
            $this->hour('04/Nov/2026 21:00', 2_000), $this->hour('04/Nov/2026 23:00', 9_200),
            $this->hour('05/Nov/2026 00:00', 12_800), $this->hour('05/Nov/2026 02:40', 22_400),
        ]);

        $logs = ToolUsageLog::query()->where('tool_id', $this->chuck->id)->where('type', 'USAGE')->orderBy('usage_at')->get();
        $this->assertSame([['2026-11-04', 9_200], ['2026-11-05', 13_200]], $logs->map(fn ($log): array => [$log->usage_date->toDateString(), $log->qty])->all());
    }

    #[Test]
    public function two_values_in_the_same_hour_are_read_from_small_to_large(): void
    {
        $this->importReport($this->cycle([['10:00', 1400], ['10:00', 700], ['11:00', 2100], ['13:50', 4100]]));

        $this->assertSame([4_100], $this->usage($this->chuck));
    }

    #[Test]
    public function hourly_machines_count_every_value_and_aliases_are_matched(): void
    {
        $grinding = $this->activateLife($this->tool('GD MY760', 'P1'));
        $slitter = $this->activateLife($this->tool('SL-01 (SLITTER NO 1)', 'P1'));
        $nut = $this->activateLife($this->tool('NF-01 NF-19', 'P1'));
        $rows = [];

        foreach (['GR-01 (MY-7640)', 'SL-01 (SLITTER NO 1)', 'NF-01 (NF-19B)'] as $machine) {
            foreach ([['08:00', 100], ['09:00', 240], ['10:00', 240], ['11:00', 100], ['11:00', 100]] as [$time, $qty]) {
                $rows[] = $this->hour("04/Nov/2026 {$time}", $qty, $machine, 'P1');
            }
        }

        $this->importReport($rows);

        $this->assertSame(780, $grinding->fresh()->life_used, 'GR: setiap Q\'ty dihitung, termasuk dua kali di jam yang sama');
        $this->assertSame(780, $slitter->fresh()->life_used);
        $this->assertSame(340, $nut->fresh()->life_used, 'NF: per cycle (240 + 100)');
    }

    #[Test]
    public function rows_without_machine_or_quantity_and_machines_outside_the_master_are_skipped(): void
    {
        $preview = $this->previewReport([
            $this->hour('04/Nov/2026 07:00', ''),
            $this->hour('04/Nov/2026 08:00', 3_100),
            $this->hour('04/Nov/2026 08:30', 9_999, machine: ''),
            $this->hour('04/Nov/2026 09:00', 500, machine: 'SM-03 (COLLAR SORTING MACHINE)'),
            $this->hour('04/Nov/2026 10:00', 800, machine: 'SM-03 (COLLAR SORTING MACHINE)'),
            $this->hour('04/Nov/2026 09:00', 'rusak', machine: 'SM-03 (COLLAR SORTING MACHINE)'),
        ]);

        $this->assertSame([3_100], array_column($preview['rows'], 'qty'));
        $this->assertSame(1, $preview['summary']['blank_machine_rows']);
        $this->assertSame([[
            'machine_name' => 'SM-03 (COLLAR SORTING MACHINE)', 'part_no' => self::PART,
            'reason' => 'Mesin tidak ada di master', 'rows' => 2, 'qty' => 800,
        ]], $preview['skipped']);
    }

    #[Test]
    public function the_value_before_the_start_date_is_only_a_baseline(): void
    {
        $rows = [
            $this->hour('04/Nov/2026 21:00', 2_000), $this->hour('04/Nov/2026 23:00', 9_200),
            $this->hour('05/Nov/2026 00:00', 12_800), $this->hour('05/Nov/2026 02:40', 22_400),
        ];
        $this->importReport($rows, '2026-11-05');
        $this->assertSame([13_200], $this->usage($this->chuck), 'Bukan 22.400');

        // Mulai tanggal dimundurkan → hari sebelumnya ikut masuk, hari ini tidak dobel.
        $this->importReport($rows, '2026-11-04');
        $this->assertSame([9_200, 13_200], $this->usage($this->chuck));
    }

    #[Test]
    public function reuploading_never_counts_twice_and_a_running_cycle_is_continued(): void
    {
        $this->importReport($this->cycle(array_slice(self::FIRST_CYCLE, 0, 3)));
        $this->assertSame([9_500], $this->usage($this->chuck));

        $this->importReport($this->cycle(self::FIRST_CYCLE));
        $this->assertSame([13_600], $this->usage($this->chuck), 'Cycle berlanjut: 9.500 diganti 13.600');

        $same = $this->previewReport($this->cycle(self::FIRST_CYCLE));
        $this->assertSame(['same'], array_column($same['rows'], 'status'));
        $this->applyReport($same)->assertSessionHas('success', 'Tidak ada perubahan: isi file sama persis dengan import sebelumnya.');
        $this->assertSame(2, UsageImportBatch::query()->count());

        // File lanjutan saja (tanpa jam sebelumnya) tetap menyambung angka yang tersimpan.
        $this->importReport($this->cycle([['15:00', 15_000]]));
        $this->assertSame([15_000], $this->usage($this->chuck));

        // Angka diperbaiki di sistem produksi: jam 14:00 salah part → pindah ke part lain.
        $changed = $this->previewReport([
            ...$this->cycle(array_slice(self::FIRST_CYCLE, 0, 4)),
            $this->hour('04/Nov/2026 14:00', 13_600, part: 'X4609532'),
            $this->hour('04/Nov/2026 15:00', 15_000, part: 'X4609532'),
        ]);
        $this->assertSame(15_000, $changed['tools'][0]['life_used_before']);
        $this->assertSame(10_500, $changed['tools'][0]['life_used_after']);
        $this->applyReport($changed)->assertSessionHasNoErrors();
        $this->assertSame([10_500], $this->usage($this->chuck));
        $this->assertSame([15_000], $this->usage($this->otherPart));

        $old = ToolUsageLog::query()->where('tool_id', $this->chuck->id)->where('qty', 9_500)->firstOrFail();
        $this->assertStringContainsString('Diupdate import', $old->cancel_reason, 'Dibatalkan, bukan dihapus');
    }

    #[Test]
    public function a_late_replacement_report_moves_the_rest_of_the_cycle_to_the_new_tool(): void
    {
        $this->importReport($this->cycle(self::FIRST_CYCLE));

        $this->replaceNew($this->chuck, ['replaced_at' => '2026-11-04T11:00', 'actual_shot_count' => 9_500])->assertSessionHasNoErrors();

        $this->assertSame([9_500, 4_100], $this->usage($this->chuck));
        $this->assertSame(4_100, $this->chuck->fresh()->life_used, 'Tool baru: 13.600 − 9.500');
        $this->assertSame(13_600, $this->cutDie->fresh()->life_used, 'Tool lain tidak berubah');
        $report = DamageReport::query()->latest('id')->firstOrFail();
        $this->assertSame(9_500, $report->system_shot_count, 'Pembanding counter = life sampai jam 11:00');
        $this->assertSame(0, $report->shot_variance);

        // Upload ulang file yang sama → pembagian tetap, tidak dobel, tidak ada yang ditahan.
        $preview = $this->previewReport($this->cycle(self::FIRST_CYCLE));
        $this->assertSame(0, $preview['summary']['held_rows']);
        $this->applyReport($preview)->assertSessionHasNoErrors();
        $this->assertSame([9_500, 4_100], $this->usage($this->chuck));
    }

    #[Test]
    public function replacement_time_must_be_after_the_last_one_and_not_in_the_future(): void
    {
        $this->replaceNew($this->chuck, ['replaced_at' => '2026-11-24T10:30'])->assertSessionHasErrors('replaced_at');
        $this->replaceNew($this->chuck, ['replaced_at' => '2025-12-31T10:00'])->assertSessionHasErrors('replaced_at');
        $this->assertSame(0, DamageReport::query()->count());
    }

    #[Test]
    public function a_tool_replaced_before_the_upload_only_gets_the_rest_of_the_cycle(): void
    {
        $this->travelTo('2026-11-04 11:00:00');
        $this->replaceNew($this->chuck)->assertSessionHasNoErrors();
        $this->travelTo('2026-11-24 10:00:00');

        $preview = $this->previewReport($this->cycle(self::FIRST_CYCLE));
        $this->assertSame('04/11/2026 11:00', $preview['rows'][0]['held_tools'][$this->chuck->id]['until']);
        $this->applyReport($preview)->assertSessionHasNoErrors();

        $this->assertSame([4_100], $this->usage($this->chuck), 'Bagian sebelum 11:00 ditahan: sudah tercakup counter laporan');
        $this->assertSame(4_100, $this->chuck->fresh()->life_used);
        $this->assertSame([13_600], $this->usage($this->cutDie));

        // Dicentang "Tetap masukkan" → masuk riwayat siklus lama, life tool baru tetap 4.100.
        $preview = $this->previewReport($this->cycle(self::FIRST_CYCLE));
        $this->applyReport($preview, [$preview['rows'][0]['row']])->assertSessionHasNoErrors();
        $this->assertSame([9_500, 4_100], $this->usage($this->chuck));
        $this->assertSame(4_100, $this->chuck->fresh()->life_used);
    }

    #[Test]
    public function usage_is_kept_for_inactive_tools_and_added_when_life_is_activated_later(): void
    {
        $late = $this->tool('BF-01 CBP-136', self::PART);
        $this->importReport($this->cycle(self::FIRST_CYCLE));
        $this->assertSame([], $this->usage($late));

        $this->replaceNew($late, ['replaced_at' => '2026-11-04T11:00', 'actual_shot_count' => null])->assertSessionHasNoErrors();

        $this->assertSame([4_100], $this->usage($late), 'Tanpa upload ulang');
        $this->assertSame(4_100, $late->fresh()->life_used);
    }

    #[Test]
    public function a_file_can_be_stored_even_when_no_tool_is_active_yet(): void
    {
        ToolUsageLog::query()->where('type', 'RESET')->update(['cancelled_at' => now()]);
        $preview = $this->previewReport($this->cycle(self::FIRST_CYCLE));
        $this->assertSame(['inactive'], array_column($preview['rows'], 'status'));

        $this->applyReport($preview)->assertSessionHasNoErrors()
            ->assertSessionHas('success', fn (string $message): bool => str_contains($message, '5 angka mesin'));
        $this->assertSame([], $this->usage($this->chuck));
        $this->assertSame(5, MachineReading::query()->count());
    }

    #[Test]
    public function an_admin_correction_is_never_overwritten_only_flagged(): void
    {
        $this->importReport($this->cycle(array_slice(self::FIRST_CYCLE, 0, 3)));
        $log = ToolUsageLog::query()->active()->where('type', 'USAGE')->where('tool_id', $this->chuck->id)->firstOrFail();
        $this->post("/tool-usages/{$log->id}/correct", [
            'usage_date' => '2026-11-04', 'qty' => 9_000, 'pic_name' => 'Admin', 'reason' => 'salah catat',
        ])->assertSessionHasNoErrors();

        // File sama → tidak ditandai.
        $this->importReport($this->cycle(array_slice(self::FIRST_CYCLE, 0, 3)));
        $this->assertSame(0, ToolUsageLog::query()->where('needs_check', true)->count());

        // Hitungan sistem berubah → angka admin tetap, ditandai.
        $preview = $this->previewReport($this->cycle(self::FIRST_CYCLE));
        $this->assertSame([1, 1], [$preview['summary']['locked_rows'], $preview['summary']['flagged']]);
        $this->applyReport($preview)->assertSessionHasNoErrors();
        $this->assertSame([9_000], $this->usage($this->chuck));
        $this->assertSame([13_600], $this->usage($this->cutDie));

        $this->get('/tool-usages?state=check')->assertInertia(fn ($page) => $page
            ->has('logs.data', 1)
            ->where('logs.data.0.needs_check', true)
            ->where('logs.data.0.source_qty', 13_600));

        $flagged = ToolUsageLog::query()->where('needs_check', true)->firstOrFail();
        $this->post("/tool-usages/{$flagged->id}/checked")->assertSessionHasNoErrors();
        $this->applyReport($this->previewReport($this->cycle(self::FIRST_CYCLE)))->assertSessionHasNoErrors();
        $this->assertFalse($flagged->fresh()->needs_check, 'Sudah dicek & hitungan sama → tidak ditandai lagi');
    }

    #[Test]
    public function a_row_cancelled_by_admin_is_not_revived_by_a_recalculation(): void
    {
        $this->importReport($this->cycle(self::FIRST_CYCLE));
        $log = ToolUsageLog::query()->active()->where('type', 'USAGE')->where('tool_id', $this->chuck->id)->firstOrFail();
        $this->post("/tool-usages/{$log->id}/cancel", ['pic_name' => 'Admin'])->assertSessionHasNoErrors();

        $this->replaceNew($this->chuck, ['replaced_at' => '2026-11-04T11:00'])->assertSessionHasNoErrors();
        $this->assertSame([], $this->usage($this->chuck));
    }

    #[Test]
    public function master_changes_leave_the_history_alone(): void
    {
        $this->importReport($this->cycle(self::FIRST_CYCLE));
        $this->chuck->update(['machine_name' => 'BF-03 CBP-105']);

        $this->importReport([
            ...$this->cycle([...self::FIRST_CYCLE, ['15:00', 14_000]]),
            $this->hour('20/Nov/2026 08:00', 500, machine: 'BF-03 (CBP-105)'),
        ]);

        $this->assertSame([13_600, 500], $this->usage($this->chuck), 'Riwayat BF-01 tetap, BF-03 sejak upload baru');
        $this->assertSame([14_000], $this->usage($this->cutDie));
    }

    #[Test]
    public function cancelling_a_batch_restores_what_the_other_batches_say(): void
    {
        $this->importReport($this->cycle(array_slice(self::FIRST_CYCLE, 0, 3)));
        $this->importReport($this->cycle(self::FIRST_CYCLE));
        [$first, $second] = UsageImportBatch::query()->orderBy('id')->pluck('batch_no')->all();

        $this->post("/tool-usages/batches/{$second}/cancel", ['pic_name' => 'Admin'])->assertSessionHasNoErrors();
        $this->assertSame([9_500], $this->usage($this->chuck));

        $this->post("/tool-usages/batches/{$first}/cancel", ['pic_name' => 'Admin'])->assertSessionHasNoErrors();
        $this->assertSame([], $this->usage($this->chuck));
        $this->assertSame(0, $this->chuck->fresh()->life_used);
        $this->assertSame(0, MachineReading::query()->count());
    }

    #[Test]
    public function hourly_values_are_deleted_after_three_months_but_usage_stays(): void
    {
        $this->importReport($this->cycle(self::FIRST_CYCLE));

        $this->travelTo('2027-02-10 10:00:00');
        $this->importReport([$this->hour('09/Feb/2027 08:00', 14_000)], '2027-02-09');

        $this->assertSame([[13_600, true], [14_000, false]], MachineReading::query()->orderBy('read_at')->get()
            ->map(fn (MachineReading $reading): array => [$reading->qty, $reading->is_anchor])->all(), 'Angka terakhir disisakan sebagai patokan');
        $this->assertSame([13_600, 400], $this->usage($this->chuck));

        // Setelah penghapusan, upload ulang tidak mengubah apa pun.
        $this->importReport([$this->hour('09/Feb/2027 08:00', 14_000)], '2027-02-09');
        $this->assertSame([13_600, 400], $this->usage($this->chuck));
    }

    #[Test]
    public function a_bad_row_for_a_master_machine_blocks_the_whole_file(): void
    {
        $this->post('/sync/usage-preview', ['start_date' => '2026-11-01', 'usage_file' => $this->reportFile([
            $this->hour('04/Nov/2026 08:00', 3_100),
            $this->hour('31/Feb/2026 09:00', 'dua ribu'),
            $this->hour('25/Nov/2026 09:00', 100),
        ])])->assertSessionHas('error');

        $preview = session('usage_preview');
        $this->assertNull($preview['token']);
        $this->assertSame([3, 4], array_column($preview['errors'], 'row'));
        $this->assertCount(2, $preview['errors'][0]['reasons']);
        $this->assertStringContainsString('akan datang', $preview['errors'][1]['reasons'][0]);
        $this->assertSame(0, MachineReading::query()->count());
    }

    #[Test]
    public function a_new_replacement_after_the_preview_requires_a_new_review(): void
    {
        $preview = $this->previewReport($this->cycle(self::FIRST_CYCLE));
        $this->replaceNew($this->chuck)->assertSessionHasNoErrors();

        $this->applyReport($preview)->assertSessionHasErrors('usage_import');
        $this->assertSame(0, MachineReading::query()->count(), 'Tidak ada yang tersimpan setengah');
    }

    #[Test]
    public function other_inputs_since_the_start_date_are_reported_but_not_replaced(): void
    {
        app(ToolLifeService::class)->recordUsage($this->chuck->id, '2026-11-10', 500, 'Budi');

        $preview = $this->previewReport([$this->hour('04/Nov/2026 08:00', 1_000)]);
        $this->assertSame(['rows' => 1, 'tools' => 1, 'total_qty' => 500], $preview['other_inputs']);

        $this->applyReport($preview)->assertSessionHasNoErrors();
        $this->assertSame(1_500, $this->chuck->fresh()->life_used);
    }

    #[Test]
    public function excel_date_and_time_cells_and_title_rows_are_understood(): void
    {
        $row = $this->hour('04/Nov/2026 08:00', '3.100');
        [$row[1], $row[2]] = [46330, 0.375]; // 04/11/2026 dan 09:00 sebagai angka Excel
        $preview = $this->previewReport([$row, $this->hour('4/Des/2025 08:00', 5)], above: [['Production Report'], []]);

        $this->assertSame(['04/11/2026', '09:00', 3_100], [$preview['rows'][0]['date_display'], $preview['rows'][0]['time_display'], $preview['rows'][0]['qty']]);
    }

    #[Test]
    public function wrong_file_or_bad_start_date_is_rejected_with_a_clear_message(): void
    {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->fromArray([['Machine Name', 'Input Date'], ['X', '01/11/2026']]);
        $path = tempnam(sys_get_temp_dir(), 'bad').'.xlsx';
        (new Xlsx($spreadsheet))->save($path);
        $this->reportFiles[] = $path;

        $this->post('/sync/usage-preview', ['start_date' => '2026-11-01', 'usage_file' => new UploadedFile($path, 'salah.xlsx', null, null, true)])
            ->assertSessionHasErrors(['usage_file' => 'Format tidak sesuai. Upload export "Production Report" apa adanya (kolom wajib: Machine, Date, Time, Q\'ty(Pcs), Operator, Part No.).']);

        $rows = [$this->hour('04/Nov/2026 08:00', 100)];
        $this->post('/sync/usage-preview', ['usage_file' => $this->reportFile($rows)])->assertSessionHasErrors('start_date');
        // Hari ini 24/11/2026 → besok tidak boleh.
        $this->post('/sync/usage-preview', ['usage_file' => $this->reportFile($rows), 'start_date' => '2026-11-25'])->assertSessionHasErrors('start_date');
        // Semua baris sebelum mulai tanggal → tidak ada yang bisa diimport.
        $this->post('/sync/usage-preview', ['usage_file' => $this->reportFile($rows), 'start_date' => '2026-11-20'])->assertSessionHasErrors('usage_file');
    }

    #[Test]
    public function history_can_be_filtered_from_a_start_day(): void
    {
        $life = app(ToolLifeService::class);
        $life->recordUsage($this->chuck->id, '2026-11-10', 100, 'Budi');
        $life->recordUsage($this->chuck->id, '2026-11-15', 200, 'Budi');
        $life->recordUsage($this->chuck->id, '2026-11-20', 300, 'Budi');

        $this->get('/tool-usages?from=2026-11-15')->assertInertia(fn ($page) => $page
            ->where('totals.qty', 500)
            ->where('logs.data.0.qty', 300)
            ->where('logs.data.1.qty', 200)
            ->where('filters.from', '2026-11-15'));

        // Day start – Day end, urutan dibalik (terlama dulu).
        $this->get('/tool-usages?from=2026-11-10&to=2026-11-15&sort=asc')->assertInertia(fn ($page) => $page
            ->where('totals.qty', 300)
            ->has('logs.data', 2)
            ->where('logs.data.0.qty', 100)
            ->where('logs.data.1.qty', 200));

        // Day end sebelum Day start ditolak.
        $this->get('/tool-usages?from=2026-11-15&to=2026-11-10')->assertSessionHasErrors('to');
    }

    #[Test]
    public function history_page_can_jump_straight_to_a_page(): void
    {
        $life = app(ToolLifeService::class);

        foreach (range(1, 30) as $day) {
            $life->recordUsage($this->chuck->id, sprintf('2026-11-%02d', $day), $day, 'Budi');
        }

        $this->get('/tool-usages?page=2')->assertInertia(fn ($page) => $page
            ->where('logs.meta.current_page', 2)
            ->where('logs.meta.last_page', 2)
            ->has('logs.data', 5)
            ->where('logs.data.0.qty', 5));
    }

    #[Test]
    public function replacement_rows_are_not_listed_in_usage_history(): void
    {
        app(ToolLifeService::class)->recordUsage($this->chuck->id, '2026-11-10', 100, 'Budi');

        $this->get('/tool-usages')->assertInertia(fn ($page) => $page
            ->has('logs.data', 1)
            ->where('logs.data.0.type', 'USAGE'));

        $this->get('/tool-usages?type=RESET')->assertSessionHasErrors('type');
    }
}
