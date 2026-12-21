<?php

namespace Tests\Feature;

use App\Models\ToolImportIssue;
use App\Models\ToolsInventory;
use App\Services\ToolingMasterSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Format master Desember 2026 ("CONTROL STOCK TOOLING"): header baris 5-6, data mulai baris 7,
 * tanpa kolom Step dan Yes Name.
 */
class NewMasterFormatTest extends TestCase
{
    use RefreshDatabase;

    private const HEADER = [
        'A' => 'No.', 'B' => 'Customer', 'C' => 'Machine Name', 'D' => 'Tools Name', 'E' => 'Tools Name YES',
        'F' => 'Rack Location', 'G' => 'Part No.', 'H' => 'Part Name', 'I' => ' Life Time ', 'J' => ' FORECAST ',
        'O' => ' Forecast Average ', 'P' => 'Current Stock', 'AM' => "Lead time Order \n(Day)",
    ];

    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        array_map(fn (string $file): bool => @unlink($file), $this->files);

        parent::tearDown();
    }

    /** @param  array<string, mixed>  $overrides */
    private function row(string $name, array $overrides = []): array
    {
        return [
            'A' => 1, 'B' => 'PT. MEIDOH', 'C' => 'BF-02 BP-450', 'D' => '2# 3# CHUCK FINGER', 'E' => $name,
            'F' => 'C7', 'G' => '87493-60M00', 'H' => 'BOLT M00', 'I' => 100000,
            'J' => 9990, 'K' => 14060, 'L' => 14060, 'M' => 14060, 'N' => '0', 'P' => 1, 'AM' => 30,
            ...$overrides,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, string>  $header
     */
    private function import(array $rows, array $header = self::HEADER): array
    {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->setTitle('ACC')->setCellValue('A1', 'sheet lain');
        $sheet = $spreadsheet->createSheet()->setTitle('CONTROL STOCK');
        $sheet->setCellValue('A1', 'RECORD')->setCellValue('C1', 'CONTROL STOCK TOOL PRODUCTION DEPARTMENT');

        foreach ($header as $column => $label) {
            $sheet->setCellValue("{$column}5", $label);
        }

        // 1 Des 2026 s.d. 4 Apr 2027 (di file asli: =J6+31).
        foreach (['J' => 46357, 'K' => 46388, 'L' => 46419, 'M' => 46450, 'N' => 46481] as $column => $date) {
            $sheet->setCellValue("{$column}6", $date);
        }

        // Kolom tanggal 1..31 di bawah IN (AT..BX) dan OUT (CA..DE).
        if (isset($header['AT'])) {
            $sheet->fromArray(range(1, 31), null, 'AT6')->fromArray(range(1, 31), null, 'CA6');
        }

        foreach ($rows as $index => $row) {
            foreach (array_filter($row, fn (mixed $value): bool => $value !== null) as $column => $value) {
                $sheet->setCellValue($column.($index + 7), $value);
            }
        }

        $path = $this->files[] = tempnam(sys_get_temp_dir(), 'yht').'.xlsx';
        (new Xlsx($spreadsheet))->save($path);

        return app(ToolingMasterSyncService::class)->import($path);
    }

    private function tool(string $name): ToolsInventory
    {
        return ToolsInventory::query()->where('tools_name_yes', $name)->firstOrFail();
    }

    #[Test]
    public function columns_are_found_by_header_name(): void
    {
        $result = $this->import([$this->row('BP450 2# 3# CUK BOLT')]);
        $tool = $this->tool('BP450 2# 3# CUK BOLT');

        $this->assertSame(1, $result['created']);
        $this->assertSame(0, $result['skipped']);
        $this->assertSame(['2026-12-01', '2027-01-01', '2027-02-01', '2027-03-04', '2027-04-04'], $tool->forecast_months);
        $this->assertSame(
            ['PT. MEIDOH', 'BF-02 BP-450', '2# 3#', '2# 3# CHUCK FINGER', null, 'BOLT M00', 'C7', '87493-60M00', 1, 100000, 30],
            [$tool->customer, $tool->machine_name, $tool->step, $tool->tools_name, $tool->yes_name, $tool->part_name,
                $tool->rack_location, $tool->part_no, $tool->current_stock, $tool->life_time, $tool->lead_time_days],
        );
        $this->assertSame(['2#', '3#'], $tool->stations()->orderBy('position')->pluck('code')->all());

        $calc = $tool->calculation();
        $this->assertSame([0.9, 0.76, 0.62, 0.48, 0.48], $calc['monthly_balance'], 'Balance kumulatif');
        $this->assertSame([2, 'ORDER'], [$calc['min_stock_e'], $calc['status_info']]);
    }

    private const RECORD_HEADER = [
        ...self::HEADER, 'AL' => 'Supplier', 'AN' => ' Price ', 'AR' => ' Remark ', 'AS' => "Beginning \nBook",
        'AT' => 'IN TOOLING', 'CA' => 'OUT TOOLING (DAMAGE TOOLING REASON) - (PATAH = P, GOMPAL = G)',
    ];

    #[Test]
    public function supplier_price_and_monthly_in_out_are_stored_without_touching_stock(): void
    {
        $row = $this->row('A 2# 3#', [
            'P' => 4, 'AL' => ' PT. ABRASIVE ', 'AN' => 1250000, 'AR' => 'cek', 'AS' => 3, 'AT' => 2, 'BX' => 1, 'CB' => 1, 'DE' => 1,
        ]);
        $result = $this->import([$row], self::RECORD_HEADER);
        $tool = $this->tool('A 2# 3#');
        $record = $tool->monthlyRecords()->sole();

        $this->assertSame([1, []], [$result['monthly_records'], $result['warnings']]);
        $this->assertSame(['PT. ABRASIVE', 1250000.0, 4], [$tool->supplier_name, $tool->price, $tool->current_stock]);
        $this->assertSame('2026-12-01', $record->period->toDateString());
        $this->assertSame([[1 => 2, 31 => 1], [2 => 1, 31 => 1], 'cek'], [$record->in_daily, $record->out_daily, $record->remark]);
        $this->assertSame([3, 2, 4, 0], [$record->totalIn(), $record->totalOut(), $record->endingBook(), $record->diff()]);

        // Upload ulang: rekap diganti, stok tetap; supplier #N/A dan harga 0 tidak menghapus data lama.
        $this->import([[...$row, 'P' => 9, 'AL' => '#N/A', 'AN' => 0, 'BX' => null]], self::RECORD_HEADER);
        $tool->refresh();

        $this->assertSame(['PT. ABRASIVE', 1250000.0, 4], [$tool->supplier_name, $tool->price, $tool->current_stock]);
        $this->assertSame([1 => 2], $tool->monthlyRecords()->sole()->in_daily);
        $this->assertSame(1, \App\Models\StockTransaction::query()->count(), 'Hanya stok awal; IN/OUT Excel bukan transaksi');
    }

    #[Test]
    public function price_is_only_sent_to_admins(): void
    {
        $this->import([$this->row('A 2# 3#', ['AN' => 1250000])], self::RECORD_HEADER);

        $this->get('/control-stock')->assertInertia(fn ($page) => $page->where('tools.0.price', 1250000));

        $this->actingAs($this->createPic());
        $this->get('/damage-reports/create')->assertInertia(fn ($page) => $page->has('tools', 1)->missing('tools.0.price'));
    }

    #[Test]
    public function invalid_daily_quantity_is_skipped_with_a_warning(): void
    {
        $result = $this->import([$this->row('A 2# 3#', ['AL' => '#N/A', 'CA' => 'P', 'CB' => 1])], self::RECORD_HEADER);

        $this->assertSame(['Baris 7 (A 2# 3#): OUT tanggal 1 bukan angka, tidak dicatat di rekap.'], $result['warnings']);
        $this->assertSame([[2 => 1], null], [$this->tool('A 2# 3#')->monthlyRecords()->sole()->out_daily, $this->tool('A 2# 3#')->supplier_name]);
    }

    #[Test]
    public function different_stages_between_both_names_are_held(): void
    {
        $result = $this->import([
            $this->row('BP450 2# 3# 4# CUK'),
            $this->row('BP450 3# 2# CUK'),
            $this->row('BP450 5# DIE', ['D' => 'DIE']),
            $this->row('FEED ROLL A', ['D' => 'FEED ROLL']),
        ]);

        $this->assertSame([3, 1], [$result['created'], $result['held_new']]);
        $this->assertSame([[
            'field' => 'step', 'column' => 'D/E', 'label' => 'Step',
            'reason' => 'beda: Tools Name 2# 3#, Tools Name YES 2# 3# 4#',
        ]], ToolImportIssue::query()->sole()->problems);
        $this->assertSame('5#', $this->tool('BP450 5# DIE')->step);
        $this->assertNull($this->tool('FEED ROLL A')->step);
    }

    #[Test]
    public function empty_rack_is_imported_and_never_erases_the_existing_rack(): void
    {
        $this->assertSame(1, $this->import([$this->row('A 2# 3#', ['F' => null])])['without_rack']);
        $this->assertNull($this->tool('A 2# 3#')->rack_location);

        $this->tool('A 2# 3#')->update(['rack_location' => 'D9', 'yes_name' => 'CUK']);
        $this->assertSame(0, $this->import([$this->row('A 2# 3#', ['F' => null])])['without_rack']);
        $this->assertSame(['D9', 'CUK'], [$this->tool('A 2# 3#')->rack_location, $this->tool('A 2# 3#')->yes_name]);
    }

    #[Test]
    public function zero_forecast_is_held(): void
    {
        $result = $this->import([$this->row('Z 2# 3#', ['J' => '0', 'K' => '0', 'L' => '0', 'M' => '0', 'N' => '0'])]);

        $this->assertSame([0, 1], [$result['created'], $result['held_new']]);
        $this->assertSame(
            [['field' => 'forecasts', 'column' => 'J–N', 'label' => 'Forecast', 'reason' => 'belum ada (0 semua, 5 bulan)']],
            ToolImportIssue::query()->sole()->problems,
        );
    }

    #[Test]
    public function excel_errors_are_held_instead_of_read_as_zero(): void
    {
        $result = $this->import([
            $this->row('F 2# 3#', ['K' => '#REF!']),
            $this->row('P 2# 3#', ['G' => '#N/A']),
            $this->row('S 2# 3#', ['P' => '#DIV/0!']),
        ]);

        $this->assertSame([0, 3], [$result['created'], $result['held_new']]);
        $this->assertSame(
            [['J–N', 'error Excel #REF!'], ['G', 'error Excel #N/A'], ['P', 'error Excel #DIV/0!']],
            ToolImportIssue::query()->orderBy('excel_row')->get()
                ->map(fn (ToolImportIssue $issue): array => [$issue->problems[0]['column'], $issue->problems[0]['reason']])->all(),
        );
    }

    #[Test]
    public function rows_with_only_dragged_formulas_are_ignored(): void
    {
        $result = $this->import([$this->row('A 2# 3#'), ['A' => 2, 'J' => '0', 'K' => '0', 'AM' => 30]]);

        $this->assertSame([1, 0], [$result['created'], $result['skipped']]);
    }

    #[Test]
    public function missing_header_is_reported_by_name(): void
    {
        $header = self::HEADER;
        unset($header['P']);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Kolom tidak ditemukan: Current Stock.');
        $this->import([$this->row('A 2# 3#')], $header);
    }

    #[Test]
    public function password_protected_file_gets_a_clear_message(): void
    {
        $path = $this->files[] = tempnam(sys_get_temp_dir(), 'yht').'.xlsx';
        file_put_contents($path, "\xD0\xCF\x11\xE0".str_repeat("\0", 508).mb_convert_encoding('EncryptedPackage', 'UTF-16LE'));

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('File terkunci password');
        app(ToolingMasterSyncService::class)->import($path);
    }
}
