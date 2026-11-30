<?php

namespace Tests\Feature;

use App\Models\ToolsInventory;
use App\Models\ToolUsageLog;
use App\Models\UsageImportBatch;
use App\Services\ToolLifeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Import Pemakaian Life Time (Day) dari export Machine Result.
 */
class UsageImportTest extends TestCase
{
    use RefreshDatabase;

    /** Urutan & judul kolom seperti export Machine Result asli (sebagian). */
    private const HEADINGS = [
        'Machine Group', 'Machine Name', 'Input Date', 'Status', 'Start/End', 'Input User', 'Operator',
        'J/O No.', 'Lot No.', 'Part No.', 'Part Name', 'Shift', "Result Q'ty (Pcs)", "Result Q'ty (Kg)",
    ];

    private const PART = '983951-09011-C';

    /** @var list<string> */
    private array $files = [];

    private ToolsInventory $chuck;

    private ToolsInventory $cutDie;

    private ToolsInventory $otherPart;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-11-24 10:00:00');

        // Penulisan Machine Name di master berbeda urutan & tanda baca — tetap satu mesin.
        $this->chuck = ToolsInventory::factory()->create([
            'machine_name' => 'CBP-136 (BF-01)', 'part_no' => self::PART,
            'tools_name_yes' => 'CBP136 1# CUK COLLAR 19.9', 'tools_name' => 'CHUCK FINGER', 'life_time' => 200_000,
        ]);
        $this->cutDie = ToolsInventory::factory()->create([
            'machine_name' => 'BF-01 CBP-136', 'part_no' => self::PART,
            'tools_name_yes' => 'BF-01 CBP-1361# CUT OF DIE', 'tools_name' => 'CUT OF DIE', 'life_time' => 1_000_000,
        ]);
        // Mesin sama, part lain → tidak bertambah.
        $this->otherPart = ToolsInventory::factory()->create([
            'machine_name' => 'CBP-136 (BF-01)', 'part_no' => 'X4609532',
            'tools_name_yes' => 'CBP136 1# CUK X460', 'tools_name' => 'CHUCK FINGER', 'life_time' => 200_000,
        ]);

        // Ketiganya sudah dilacak (pernah diganti lewat form) sejak awal tahun.
        foreach ([$this->chuck, $this->cutDie, $this->otherPart] as $tool) {
            $this->activateLife($tool);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    /** Pasangan baris Start + End satu J/O (Operator hanya di baris Start, seperti export asli). */
    private function job(string $jo, string $start, string $end, mixed $qty, string $operator = 'nanda ferry', string $machine = 'CBP-136 (BF-01)', string $part = self::PART, string $inputUser = 'admin prod'): array
    {
        $lot = "LOT-{$jo}";

        return [
            ['BF', $machine, $start, 'Running', 'Start', $inputUser, $operator, $jo, $lot, $part, 'Collar', 'DAY', 0, 0],
            ['BF', $machine, $end, 'Running', 'End', $inputUser, '', $jo, $lot, $part, 'Collar', 'DAY', $qty, 0],
        ];
    }

    /**
     * @param  list<list<mixed>>  $rows
     * @param  list<list<mixed>>  $above  baris tambahan di atas judul
     */
    private function file(array $rows, array $above = []): UploadedFile
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Machine Result');

        foreach ([...$above, self::HEADINGS, ...$rows] as $r => $row) {
            foreach (array_values($row) as $c => $value) {
                if ($value === null) {
                    continue;
                }

                // Input Date di export asli = teks "dd/mm/yyyy HH:MM".
                $cell = $sheet->getCell([$c + 1, $r + 1]);
                is_string($value) ? $cell->setValueExplicit($value, DataType::TYPE_STRING) : $cell->setValue($value);
            }
        }

        $path = tempnam(sys_get_temp_dir(), 'mr').'.xlsx';
        (new Xlsx($spreadsheet))->save($path);
        $this->files[] = $path;

        return new UploadedFile($path, 'Machine_Result.xlsx', null, null, true);
    }

    /**
     * @return array<string, mixed>
     */
    private function preview(array $rows, string $startDate = '2026-11-01', array $above = []): array
    {
        $this->post('/sync/usage-preview', ['usage_file' => $this->file($rows, $above), 'start_date' => $startDate])
            ->assertSessionHasNoErrors();

        return session('usage_preview');
    }

    private function apply(array $preview, array $includeRows = []): \Illuminate\Testing\TestResponse
    {
        return $this->post('/sync/usage-apply', ['token' => $preview['token'], 'include_rows' => $includeRows]);
    }

    #[Test]
    public function each_end_row_adds_its_result_to_every_tool_of_that_machine_and_part(): void
    {
        $preview = $this->preview([
            ...$this->job('42684-1', '02/11/2026 00:00', '02/11/2026 01:00', 22400),
            ...$this->job('42685-1', '02/11/2026 18:00', '03/11/2026 08:00', 21900, operator: 'IIS '),
            ...$this->job('42686-1', '28/10/2026 08:00', '31/10/2026 08:00', 5000),                       // sebelum mulai tanggal
            ...$this->job('50001-1', '05/11/2026 08:00', '05/11/2026 10:00', 4000, machine: 'NT-3B (GR-02)'), // mesin tidak di master
        ]);

        $this->assertSame(2, $preview['summary']['end_rows']);
        $this->assertSame(0, $preview['summary']['error_rows']);
        $this->assertSame(1, $preview['summary']['before_start_rows']);
        $this->assertSame(2, $preview['summary']['new_rows']);
        $this->assertSame(2, $preview['summary']['tools']);
        $this->assertSame('nanda ferry', $preview['rows'][0]['pic_name'], 'Operator dari baris Start pasangannya');
        $this->assertSame('IIS', $preview['rows'][1]['pic_name']);
        $this->assertSame([$this->chuck->id, $this->cutDie->id], $preview['rows'][0]['tool_ids']);
        $this->assertSame([['machine_name' => 'NT-3B (GR-02)', 'part_no' => self::PART, 'reason' => 'Mesin tidak ada di master', 'end_rows' => 1, 'qty' => 4000]], $preview['skipped']);
        $this->assertSame(0, ToolUsageLog::query()->where('type', 'USAGE')->count(), 'Preview tidak menulis data');

        $this->apply($preview)->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertSame(44_300, $this->chuck->fresh()->life_used);
        $this->assertSame(44_300, $this->cutDie->fresh()->life_used);
        $this->assertSame(0, $this->otherPart->fresh()->life_used);
        $this->assertSame(4, ToolUsageLog::query()->where('type', 'USAGE')->count());

        $log = ToolUsageLog::query()->where('tool_id', $this->chuck->id)->where('qty', 21_900)->firstOrFail();
        $this->assertSame('2026-11-03', $log->usage_date->toDateString(), 'Tanggal = Input Date baris End');
        $this->assertSame('machine_result', $log->source->value);
        $this->assertSame('2026-11-03 08:00', $log->usage_at->format('Y-m-d H:i'), 'Jam baris End ikut disimpan');
        $this->assertStringContainsString('J/O 42685-1', $log->notes);
        $this->assertSame(22_400, $log->life_used_before);
        $this->assertSame(44_300, $log->life_used_after);

        $actual = ToolLifeService::monthlyActuals($this->chuck->id, ['2026-11']);
        $this->assertSame(44_300, $actual['2026-11']['actual_qty']);
    }

    #[Test]
    public function only_end_rows_from_the_start_date_are_taken(): void
    {
        $preview = $this->preview([
            ...$this->job('1-1', '14/11/2026 00:00', '14/11/2026 23:59', 100), // sebelum 15/11 → diabaikan
            ...$this->job('2-1', '14/11/2026 22:00', '15/11/2026 00:30', 200), // End 15/11 → diambil
        ], startDate: '2026-11-15');

        $this->assertSame(1, $preview['summary']['before_start_rows']);
        $this->assertSame([200], array_column($preview['rows'], 'qty'));
        $this->assertSame('15/11/2026', $preview['start_label']);
    }

    #[Test]
    public function several_end_rows_on_one_day_are_kept_apart_by_their_time(): void
    {
        // Gambar dari user: 1 operator, 4 baris End di tanggal 02/11 → 4 × 22.400, bukan 22.400.
        $rows = [
            ...$this->job('42684-1', '02/11/2026 00:00', '02/11/2026 01:00', 22400),
            ...$this->job('42685-1', '02/11/2026 02:00', '02/11/2026 03:00', 22400),
            ...$this->job('42686-1', '02/11/2026 04:00', '02/11/2026 05:00', 22400),
            ...$this->job('42691-1', '02/11/2026 05:05', '02/11/2026 09:00', 22400),
        ];

        $preview = $this->preview($rows);
        $this->assertSame(4, $preview['summary']['new_rows']);
        $this->assertSame(0, $preview['summary']['held_rows']);
        $this->apply($preview)->assertSessionHasNoErrors();

        $this->assertSame(89_600, $this->chuck->fresh()->life_used);
        $this->assertSame(4, ToolUsageLog::query()->where('type', 'USAGE')->where('tool_id', $this->chuck->id)->count());
    }

    #[Test]
    public function reuploading_the_same_rows_updates_instead_of_adding(): void
    {
        $this->apply($this->preview([
            ...$this->job('42684-1', '02/11/2026 00:00', '02/11/2026 01:00', 22400),
            ...$this->job('42685-1', '02/11/2026 02:00', '02/11/2026 03:00', 22400),
        ]))->assertSessionHasNoErrors();
        $firstBatch = ToolUsageLog::query()->whereNotNull('batch_no')->value('batch_no');
        $this->assertSame(44_800, $this->chuck->fresh()->life_used);

        // Upload ulang file yang sama persis → semua "sama", tidak ada yang ditulis.
        $this->travel(1)->minutes();
        $same = $this->preview([
            ...$this->job('42684-1', '02/11/2026 00:00', '02/11/2026 01:00', 22400),
            ...$this->job('42685-1', '02/11/2026 02:00', '02/11/2026 03:00', 22400),
        ]);
        $this->assertSame(['same', 'same'], array_column($same['rows'], 'status'));
        $this->apply($same)->assertSessionHasNoErrors()->assertSessionHas('success', 'Tidak ada perubahan: semua baris sama persis dengan import sebelumnya.');
        $this->assertSame(4, ToolUsageLog::query()->where('type', 'USAGE')->count());

        // Jumlah 01:00 berubah + baris baru 05:00 (mulai tanggal lain tidak masalah).
        $this->travel(1)->minutes();
        $changed = $this->preview([
            ...$this->job('42684-1', '02/11/2026 00:00', '02/11/2026 01:00', 20000),
            ...$this->job('42685-1', '02/11/2026 02:00', '02/11/2026 03:00', 22400),
            ...$this->job('42686-1', '02/11/2026 04:00', '02/11/2026 05:00', 1000),
        ], startDate: '2026-11-02');
        $this->assertSame(['changed', 'same', 'new'], array_column($changed['rows'], 'status'));
        $this->assertSame(22_400, $changed['rows'][0]['old_qty']);
        $this->assertSame(44_800, $changed['tools'][0]['life_used_before']);
        $this->assertSame(43_400, $changed['tools'][0]['life_used_after'], 'Baris lama tidak ikut dihitung');

        $this->apply($changed)->assertSessionHasNoErrors();

        $this->assertSame(43_400, $this->chuck->fresh()->life_used, 'Tidak terhitung dobel');
        $old = ToolUsageLog::query()->where('batch_no', $firstBatch)->where('tool_id', $this->chuck->id)->where('qty', 22_400)->orderBy('id')->firstOrFail();
        $this->assertTrue($old->isCancelled(), 'Baris lama dibatalkan, bukan dihapus');
        $this->assertStringContainsString('Diupdate import', $old->cancel_reason);
        $this->assertFalse(ToolUsageLog::query()->where('batch_no', $firstBatch)->where('qty', 22_400)->where('usage_at', '2026-11-02 03:00:00')->firstOrFail()->isCancelled(), 'Baris yang sama tidak disentuh');
    }

    #[Test]
    public function correction_of_an_imported_row_keeps_its_time_key(): void
    {
        $this->apply($this->preview($this->job('42684-1', '02/11/2026 00:00', '02/11/2026 01:00', 22400)));
        $log = ToolUsageLog::query()->where('type', 'USAGE')->where('tool_id', $this->chuck->id)->firstOrFail();

        $this->post("/tool-usages/{$log->id}/correct", [
            'usage_date' => '2026-11-02', 'qty' => 2240, 'pic_name' => 'Admin', 'reason' => 'salah ketik',
        ])->assertSessionHasNoErrors();
        $this->assertSame('2026-11-02 01:00', ToolUsageLog::query()->latest('id')->first()->usage_at->format('Y-m-d H:i'));

        // File asli diupload ulang → dianggap berubah (2.240 → 22.400) dan mengganti hasil koreksi, tidak dobel.
        $preview = $this->preview($this->job('42684-1', '02/11/2026 00:00', '02/11/2026 01:00', 22400));
        $this->assertSame('changed', $preview['rows'][0]['status']);
        $this->apply($preview)->assertSessionHasNoErrors();

        $this->assertSame(22_400, $this->chuck->fresh()->life_used);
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
    public function a_bad_row_for_a_master_machine_blocks_the_whole_file_but_unknown_machines_are_ignored(): void
    {
        $this->post('/sync/usage-preview', ['start_date' => '2026-11-01', 'usage_file' => $this->file([
            ...$this->job('42684-1', '02/11/2026 00:00', '02/11/2026 01:00', 22400),
            ...$this->job('42685-1', '03/11/2026 00:00', '31/02/2026 01:00', 'dua ribu'),
            ...$this->job('42686-1', '04/11/2026 00:00', '04/11/2026 01:00', 500, operator: '', inputUser: ''),
            ...$this->job('50001-1', '05/11/2026 08:00', '05/11/2026 10:00', 'rusak', machine: 'NT-3B (GR-02)'),
        ])])->assertSessionHas('error');

        $preview = session('usage_preview');
        $this->assertNull($preview['token']);
        $this->assertSame(2, $preview['summary']['error_rows']);
        $this->assertSame(['input_date', 'qty'], array_column($preview['rows'][1]['problems'], 'field'));
        $this->assertSame(['pic_name'], array_column($preview['rows'][2]['problems'], 'field'));
        $this->assertSame(1, $preview['summary']['skipped_rows']);
        $this->assertSame(0, ToolUsageLog::query()->where('type', 'USAGE')->count());
    }

    #[Test]
    public function operator_falls_back_to_input_user_when_start_row_has_none(): void
    {
        $preview = $this->preview($this->job('42684-1', '02/11/2026 00:00', '02/11/2026 01:00', 100, operator: '', inputUser: 'yossi tera'));

        $this->assertSame('yossi tera', $preview['rows'][0]['pic_name']);
    }

    #[Test]
    public function rows_already_covered_by_a_replace_new_report_are_held_until_included(): void
    {
        // Laporan Ganti Baru chuck tgl 22/11 → pemakaian chuck s.d. 22/11 sudah tercakup counter.
        $admin = auth()->user();
        $this->travelTo('2026-11-22 08:00:00');
        $this->actingAs($this->createPic())->post('/damage-reports', [
            'tool_id' => $this->chuck->id,
            'operator_name' => 'Operator',
            'shift' => 1,
            'qty_replaced' => 1,
            'actual_shot_count' => 5_000,
            'damage_reason' => 'CHIPPING',
            'action' => 'REPLACE_NEW',
        ])->assertSessionHasNoErrors();
        $this->actingAs($admin);
        $this->travelTo('2026-11-24 10:00:00');

        $preview = $this->preview([
            ...$this->job('1-1', '21/11/2026 00:00', '21/11/2026 05:00', 1200), // baris 3 → chuck ditahan
            ...$this->job('2-1', '22/11/2026 00:00', '22/11/2026 05:00', 800),  // baris 5 → chuck ditahan (tanggal sama)
            ...$this->job('3-1', '23/11/2026 00:00', '23/11/2026 05:00', 900),  // baris 7 → OK
        ]);

        $this->assertSame([(string) $this->chuck->id => '22/11/2026 08:00'], array_map('strval', $preview['rows'][0]['held_tools']));
        $this->assertSame([], $preview['rows'][2]['held_tools']);
        $this->assertSame(2, $preview['summary']['held_rows']);

        $this->apply($preview, includeRows: [5])->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('tool_usage_logs', ['tool_id' => $this->chuck->id, 'qty' => 1200]);
        $this->assertDatabaseHas('tool_usage_logs', ['tool_id' => $this->chuck->id, 'qty' => 800, 'source' => 'machine_result']);
        $this->assertDatabaseHas('tool_usage_logs', ['tool_id' => $this->chuck->id, 'qty' => 900]);
        // Tool lain di mesin yang sama tidak punya laporan → tidak ditahan.
        $this->assertDatabaseHas('tool_usage_logs', ['tool_id' => $this->cutDie->id, 'qty' => 1200]);
        // End 22/11 05:00 terjadi SEBELUM Ganti Baru 08:00 → milik tool lama, tidak menambah life tool baru.
        $this->assertSame(900, $this->chuck->fresh()->life_used, 'Dibandingkan per jam, bukan per tanggal');
    }

    #[Test]
    public function the_same_job_twice_in_one_file_is_held_as_duplicate(): void
    {
        $job = $this->job('42684-1', '02/11/2026 00:00', '02/11/2026 01:00', 22400);
        $preview = $this->preview([...$job, $job[1]]);

        $this->assertStringContainsString('Input Date (jam) sama dengan baris End 3', $preview['rows'][1]['duplicate']);
        $this->apply($preview)->assertSessionHasNoErrors();
        $this->assertSame(22_400, $this->chuck->fresh()->life_used);
    }

    #[Test]
    public function other_inputs_since_the_start_date_are_reported_but_not_replaced(): void
    {
        app(ToolLifeService::class)->recordUsage($this->chuck->id, '2026-11-10', 500, 'Budi');

        $preview = $this->preview($this->job('42684-1', '02/11/2026 00:00', '02/11/2026 01:00', 1000));
        $this->assertSame(['rows' => 1, 'tools' => 1, 'total_qty' => 500], $preview['other_inputs']);

        $this->apply($preview)->assertSessionHasNoErrors();
        $this->assertSame(1_500, $this->chuck->fresh()->life_used);
    }

    #[Test]
    public function header_row_is_found_below_title_rows(): void
    {
        $preview = $this->preview(
            $this->job('42684-1', '02/11/2026 00:00', '02/11/2026 01:00', 100),
            above: [['Machine Result Report'], ['Tanggal: November 2026'], []],
        );

        $this->assertSame(6, $preview['rows'][0]['row']);
    }

    #[Test]
    public function wrong_file_or_bad_start_date_is_rejected_with_a_clear_message(): void
    {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->fromArray([['Tools Name YES', 'Tanggal Pemakaian'], ['X', '01/11/2026']]);
        $path = tempnam(sys_get_temp_dir(), 'bad').'.xlsx';
        (new Xlsx($spreadsheet))->save($path);
        $this->files[] = $path;

        $this->post('/sync/usage-preview', ['start_date' => '2026-11-01', 'usage_file' => new UploadedFile($path, 'salah.xlsx', null, null, true)])
            ->assertSessionHasErrors(['usage_file' => 'Format tidak sesuai. Upload export "Machine Result" apa adanya (kolom wajib: Machine Name, Input Date, Start/End, Operator, Part No., Result Q\'ty (Pcs)).']);

        $rows = $this->job('42684-1', '02/11/2026 00:00', '02/11/2026 01:00', 100);
        $this->post('/sync/usage-preview', ['usage_file' => $this->file($rows)])->assertSessionHasErrors('start_date');
        // Hari ini 24/11/2026 → besok tidak boleh.
        $this->post('/sync/usage-preview', ['usage_file' => $this->file($rows), 'start_date' => '2026-11-25'])->assertSessionHasErrors('start_date');

        // Semua baris End sebelum mulai tanggal → tidak ada yang bisa diimport.
        $this->post('/sync/usage-preview', ['usage_file' => $this->file($rows), 'start_date' => '2026-11-20'])
            ->assertSessionHasErrors('usage_file');
    }

    #[Test]
    public function applied_batch_can_still_be_cancelled_at_once(): void
    {
        $this->apply($this->preview($this->job('42684-1', '02/11/2026 00:00', '02/11/2026 01:00', 22400)));
        $batch = ToolUsageLog::query()->whereNotNull('batch_no')->value('batch_no');

        $this->post("/tool-usages/batches/{$batch}/cancel", ['pic_name' => 'Admin'])->assertSessionHasNoErrors();

        $this->assertSame(0, $this->chuck->fresh()->life_used);
        $this->assertSame(0, $this->cutDie->fresh()->life_used);
    }

    #[Test]
    public function the_real_machine_result_export_layout_is_understood(): void
    {
        // Potongan baris asli (judul lengkap 30 kolom, nama operator berspasi di akhir).
        $headings = ['Machine Group', 'Machine Name', 'Input Date', 'Status', 'Start/End', 'Input User', 'Operator', 'J/O No.', 'Lot No.', 'Plan Q\'ty', 'Material Code', 'Material Lot No.', 'Process', 'Customer', 'Customer Name', 'Part No.', 'Part Name', 'Part Size', 'Material', 'Category', 'Surface', 'Unit weight (g)', 'Shift', "Result Q'ty (Pcs)", "Result Q'ty (Kg)", 'Scrap (Kg)', 'NG (Pcs)', 'Hold (Pcs)', 'Remarks', 'Location'];
        $start = ['BF', 'CBP-136 (BF-01)', '02/11/2026 18:00', 'Running', 'Start', 'IIS ', 'IIS ', '42693-1', '26B0006-01/01', 19188, 'W10A1200', 'MA26A0084-001', 'FR', 'AIA', 'PT. AISIN INDONESIA', self::PART, 'Collar', '19.9 x 14', 'SWCH10A', 'COLLAR', 'CR+3 YELLOW', 13.8, 'DAY', 0, 0, 0, 0, 0, '', ''];
        $end = [...$start];
        [$end[2], $end[4], $end[6], $end[23], $end[24], $end[29]] = ['03/11/2026 08:00', 'End', '', 21900, 302.22, 'free'];

        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->fromArray([$headings, $start, $end], null, 'A1', true);
        $path = tempnam(sys_get_temp_dir(), 'mr').'.xlsx';
        (new Xlsx($spreadsheet))->save($path);
        $this->files[] = $path;

        $this->post('/sync/usage-preview', ['start_date' => '2026-11-01', 'usage_file' => new UploadedFile($path, 'Machine_Result.xlsx', null, null, true)])
            ->assertSessionHasNoErrors();
        $row = session('usage_preview')['rows'][0];

        $this->assertSame(['2026-11-03', 21_900, 'IIS', 2], [$row['usage_date'], $row['qty'], $row['pic_name'], $row['tools_count']]);
        $this->assertSame('COLLAR', $row['category']);

        // Nama batch mudah dibaca: nomor urut upload + kolom Category.
        $this->post('/sync/usage-apply', ['token' => session('usage_preview')['token']])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('usage_result', fn (array $result): bool => $result['batch_label'] === 'Batch 1 Collar');
    }

    #[Test]
    public function batch_numbers_are_counted_per_category(): void
    {
        $upload = function (string $category, string $end, string $jo): void {
            $rows = [
                ['BF', 'CBP-136 (BF-01)', $end, 'Running', 'Start', 'op', 'Sari', $jo, "LOT-{$jo}", self::PART, $category, 'DAY', 0],
                ['BF', 'CBP-136 (BF-01)', $end, 'Running', 'End', 'op', '', $jo, "LOT-{$jo}", self::PART, $category, 'DAY', 100],
            ];
            $headings = ['Machine Group', 'Machine Name', 'Input Date', 'Status', 'Start/End', 'Input User', 'Operator', 'J/O No.', 'Lot No.', 'Part No.', 'Category', 'Shift', "Result Q'ty (Pcs)"];
            $spreadsheet = new Spreadsheet;
            $spreadsheet->getActiveSheet()->fromArray([$headings, ...$rows], null, 'A1', true);
            $path = tempnam(sys_get_temp_dir(), 'mr').'.xlsx';
            (new Xlsx($spreadsheet))->save($path);
            $this->files[] = $path;

            $this->post('/sync/usage-preview', ['start_date' => '2026-11-01', 'usage_file' => new UploadedFile($path, 'mr.xlsx', null, null, true)])
                ->assertSessionHasNoErrors();
            $this->post('/sync/usage-apply', ['token' => session('usage_preview')['token']])->assertSessionHasNoErrors();
            $this->travel(1)->minutes();
        };

        $upload('COLLAR', '02/11/2026 01:00', 'J1');
        $upload('BOLT', '02/11/2026 02:00', 'J2');
        $upload('Collar', '02/11/2026 03:00', 'J3');
        $this->apply($this->preview($this->job('J4', '02/11/2026 04:00', '02/11/2026 05:00', 100)))->assertSessionHasNoErrors();

        $labels = UsageImportBatch::query()->orderBy('id')->get()->map->label()->all();
        $this->assertSame(['Batch 1 Collar', 'Batch 1 Bolt', 'Batch 2 Collar', 'Batch 1'], $labels, 'File tanpa Category dihitung sendiri');

        $last = UsageImportBatch::query()->latest('id')->firstOrFail();
        $this->get('/tool-usages')->assertInertia(fn ($page) => $page
            ->where('batches.0.label', 'Batch 1')
            ->where('batches.1.label', 'Batch 2 Collar')
            ->where('logs.data.0.batch_label', 'Batch 1'));

        $this->get('/tool-usages?batch='.$last->batch_no)->assertInertia(fn ($page) => $page
            ->where('totals.qty', 200)
            ->where('filters.batch', $last->batch_no));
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
