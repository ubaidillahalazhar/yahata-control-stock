<?php

namespace App\Services;

use App\Enums\ImportIssueStatus;
use App\Enums\TransactionType;
use App\Imports\ControlStockSheetImport;
use App\Imports\ToolingMasterImport;
use App\Imports\XlsxSheetStreamReader;
use App\Models\ToolsInventory;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use Throwable;

/**
 * Import master tooling dari file `yahata tools (1).xlsx` (sheet "control stock").
 *
 * - Dua format didukung (lihat detectLayout):
 *   a) lama : baris 1 = nama kolom, baris 2 = bulan forecast (M..Q), baris 3 dst = data.
 *   b) baru : "CONTROL STOCK TOOLING" (Des 2026) — kolom dicari dari NAMA header, tanpa kolom Step
 *      dan Yes Name. Step diambil dari kode `N#` di Tools Name dan harus sama dengan Tools Name YES;
 *      Rack Location boleh kosong ("Rak belum diisi"). Supplier & Price ikut tersimpan, dan Beginning
 *      Book + IN / OUT per tanggal masuk `tool_monthly_records` (catatan saja, stok tidak berubah).
 * - Bulk upsert berdasarkan "Tools Name YES" (kolom H).
 * - Baris yang kolom wajibnya kosong / tidak valid TIDAK masuk tabel utama, melainkan dicatat di
 *   `tool_import_issues` ("Excel Belum Lengkap"). Tool yang sudah ada tetap memakai data lama
 *   (update ditahan). Isi tabel issue diganti setiap import, jadi Excel tidak pernah ditolak mentah.
 * - Tools Name YES yang sama di lebih dari satu baris: semua barisnya ditahan (stok mana yang benar tidak diketahui).
 * - Current Stock item yang SUDAH ada tidak ditimpa, kecuali opsi "sync stock" aktif
 *   (selisihnya dicatat sebagai OPNAME_ADJUST). Item baru memakai stok dari Excel
 *   sebagai stok awal dan tercatat di audit log.
 */
final class ToolingMasterSyncService
{
    public const TARGET_SHEET = 'control stock';

    public const HEADER_ROW = 1;

    /** Header format baru dicari di beberapa baris pertama (di atasnya ada judul). */
    private const HEADER_SEARCH_ROWS = 15;

    public const DEFAULT_LEAD_TIME_DAYS = 30;

    private const MAX_MESSAGES = 100;

    // Indeks kolom (0-based) sesuai layout Excel.
    private const COL_NO = 0;            // A

    private const COL_CUSTOMER = 1;      // B

    private const COL_MACHINE = 2;       // C

    private const COL_STEP = 3;          // D

    private const COL_TOOLS_NAME = 4;    // E

    private const COL_YES_NAME = 5;      // F

    private const COL_PART_NAME = 6;     // G

    private const COL_TOOLS_NAME_YES = 7; // H

    private const COL_RACK = 8;          // I

    private const COL_PART_NO = 9;       // J

    private const COL_CURRENT_STOCK = 10; // K

    private const COL_LIFE_TIME = 11;    // L

    private const COL_FORECAST_FIRST = 12; // M (s.d. Q = 16)

    private const COL_LEAD_TIME = 39;    // AN

    /** Posisi kolom format lama. */
    private const LEGACY_COLUMNS = [
        'no' => self::COL_NO,
        'customer' => self::COL_CUSTOMER,
        'machine_name' => self::COL_MACHINE,
        'step' => self::COL_STEP,
        'tools_name' => self::COL_TOOLS_NAME,
        'yes_name' => self::COL_YES_NAME,
        'part_name' => self::COL_PART_NAME,
        'tools_name_yes' => self::COL_TOOLS_NAME_YES,
        'rack_location' => self::COL_RACK,
        'part_no' => self::COL_PART_NO,
        'current_stock' => self::COL_CURRENT_STOCK,
        'life_time' => self::COL_LIFE_TIME,
        'forecasts' => self::COL_FORECAST_FIRST,
        'lead_time_days' => self::COL_LEAD_TIME,
    ];

    /** Nama header format baru (huruf kecil, spasi dirapikan) => field. */
    private const HEADER_NAMES = [
        'no' => 'no',
        'no.' => 'no',
        'customer' => 'customer',
        'machine name' => 'machine_name',
        'step' => 'step',
        'tools name' => 'tools_name',
        'yes name' => 'yes_name',
        'part name' => 'part_name',
        'tools name yes' => 'tools_name_yes',
        'rack location' => 'rack_location',
        'part no' => 'part_no',
        'part no.' => 'part_no',
        'current stock' => 'current_stock',
        'life time' => 'life_time',
        'forecast' => 'forecasts',
        'lead time order (day)' => 'lead_time_days',
        'lead time order' => 'lead_time_days',
        'supplier' => 'supplier_name',
        'price' => 'price',
        'remark' => 'remark',
        'beginning book' => 'beginning_book',
        'in tooling' => 'in_daily',
    ];

    /** Kolom teks: field => label. Semuanya wajib, kecuali yang dikecualikan layout (`optional`). */
    private const TEXT_FIELDS = [
        'machine_name' => 'Machine Name',
        'step' => 'Step',
        'tools_name' => 'Tools Name',
        'yes_name' => 'Yes Name',
        'part_name' => 'Part Name',
        'tools_name_yes' => 'Tools Name YES',
        'rack_location' => 'Rack Location',
        'part_no' => 'Part No',
    ];

    /** @var list<array{row: int, tools_name_yes: ?string, problems: list<array<string, string>>, row_data: array<string, mixed>}> */
    private array $issues = [];

    /** @var list<string> */
    private array $errors = [];

    /** @var list<string> */
    private array $warnings = [];

    public function __construct(private readonly StockMutationService $mutations) {}

    /**
     * @return array{
     *     reference_no: string, total_rows: int, created: int, updated: int, skipped: int,
     *     without_rack: int, monthly_records: int, stock_adjusted: int, initial_stock_logged: int, forecast_months: list<?string>,
     *     errors: list<string>, warnings: list<string>
     * }
     */
    public function import(UploadedFile|string $file, bool $syncStock = false, ?string $picName = null): array
    {
        $this->errors = [];
        $this->warnings = [];
        $this->issues = [];

        $path = $file instanceof UploadedFile ? (string) $file->getRealPath() : $file;
        $this->assertNotEncrypted($path);
        $rows = $this->readControlStockRows($file, $path);

        $layout = $this->detectLayout($rows);
        $subHeader = $rows[$layout['month_row']] ?? [];
        $months = $this->parseForecastMonths($subHeader, $layout);
        $layout['in_days'] = $this->dayColumns($subHeader, $layout['columns']['in_daily'] ?? null);
        $layout['out_days'] = $this->dayColumns($subHeader, $layout['columns']['out_daily'] ?? null);
        $layout['has_records'] = $layout['in_days'] !== [] || $layout['out_days'] !== [] || isset($layout['columns']['beginning_book']);
        $items = $this->parseItems($rows, $layout);

        if ($items === [] && $this->issues === []) {
            throw ValidationException::withMessages([
                'master_file' => 'Tidak ada baris data tooling yang valid mulai baris '.$layout['data_row'].'.',
            ]);
        }

        return $this->persist($items, $months, $syncStock, $picName ?: 'IMPORT MASTER');
    }

    /**
     * Baris mentah sheet "control stock" (kolom A..DE). File .xlsx dibaca streaming agar hemat memori
     * (master bisa berisi ratusan ribu sel berformat → ±200 MB RAM lewat PhpSpreadsheet);
     * .xls / format lain tetap lewat PhpSpreadsheet.
     *
     * @return array<int, array<int, mixed>>
     */
    private function readControlStockRows(UploadedFile|string $file, string $path): array
    {
        $rows = XlsxSheetStreamReader::read($path, self::TARGET_SHEET, ControlStockSheetImport::LAST_COLUMN);

        if ($rows !== null) {
            return $rows;
        }

        $sheet = new ControlStockSheetImport;
        Excel::import(new ToolingMasterImport($sheet, $this->resolveSheetKey($path)), $file);

        return $sheet->rows;
    }

    /**
     * Pilih sheet bernama "control stock" (case-insensitive). Jika tidak ada, gunakan sheet pertama.
     */
    private function resolveSheetKey(string $path): string|int
    {
        try {
            $reader = IOFactory::createReader(IOFactory::identify($path));

            foreach ($reader->listWorksheetNames($path) as $name) {
                if (mb_strtolower(trim($name)) === self::TARGET_SHEET) {
                    return $name;
                }
            }
        } catch (Throwable) {
            // Biarkan Maatwebsite yang melaporkan file rusak / format tidak dikenali.
        }

        return 0;
    }

    /**
     * File ber-password disimpan Excel sebagai kontainer OLE berisi stream "EncryptedPackage" (UTF-16).
     *
     * @throws ValidationException
     */
    private function assertNotEncrypted(string $path): void
    {
        if (! is_file($path) || file_get_contents($path, length: 4) !== "\xD0\xCF\x11\xE0") {
            return;
        }

        if (str_contains((string) file_get_contents($path), implode("\0", str_split('EncryptedPackage')))) {
            throw ValidationException::withMessages([
                'master_file' => 'File terkunci password. Simpan salinan tanpa password (File → Info → Protect Workbook → Encrypt with Password → kosongkan), lalu upload lagi.',
            ]);
        }
    }

    /**
     * Format lama dikenali dari posisi header di baris 1; format baru dari nama header di salah satu
     * dari HEADER_SEARCH_ROWS baris pertama.
     *
     * @param  array<int, array<int, mixed>>  $rows
     * @return array{month_row: int, data_row: int, columns: array<string, int>, optional: list<string>, by_name: bool}
     *
     * @throws ValidationException
     */
    private function detectLayout(array $rows): array
    {
        $normalize = static fn (mixed $value): string => mb_strtolower(trim(preg_replace('/[\s\x{00A0}]+/u', ' ', (string) $value) ?? ''));
        $first = array_map($normalize, $rows[self::HEADER_ROW] ?? []);

        if (str_contains($first[self::COL_TOOLS_NAME_YES] ?? '', 'tools name yes')
            && str_contains($first[self::COL_LIFE_TIME] ?? '', 'life time')
            && str_contains($first[self::COL_CURRENT_STOCK] ?? '', 'current stock')) {
            return ['month_row' => 2, 'data_row' => 3, 'columns' => self::LEGACY_COLUMNS, 'optional' => [], 'by_name' => false];
        }

        for ($row = 1; $row <= self::HEADER_SEARCH_ROWS; $row++) {
            $columns = [];

            foreach ($rows[$row] ?? [] as $index => $value) {
                $name = $normalize($value);
                // Header OUT diikuti keterangan kode alasan: "OUT TOOLING (DAMAGE TOOLING REASON) - (PATAH = P, …".
                $field = self::HEADER_NAMES[$name] ?? (str_starts_with($name, 'out tooling') ? 'out_daily' : null);

                if ($field !== null) {
                    $columns[$field] ??= $index;
                }
            }

            if (! isset($columns['tools_name_yes'])) {
                continue;
            }

            $required = ['machine_name', 'tools_name', 'part_name', 'part_no', 'rack_location', 'current_stock', 'life_time', 'forecasts'];
            $missing = array_filter($required, fn (string $field): bool => ! isset($columns[$field]));

            if ($missing !== []) {
                $labels = [...self::TEXT_FIELDS, 'current_stock' => 'Current Stock', 'life_time' => 'Life Time', 'forecasts' => 'FORECAST'];

                throw ValidationException::withMessages([
                    'master_file' => "Header di baris {$row} tidak lengkap. Kolom tidak ditemukan: "
                        .implode(', ', array_map(fn (string $field): string => $labels[$field], $missing)).'.',
                ]);
            }

            return [
                'month_row' => $row + 1,
                'data_row' => $row + 2,
                'columns' => $columns,
                'optional' => ['yes_name', 'step', 'rack_location'],
                'by_name' => true,
            ];
        }

        throw ValidationException::withMessages([
            'master_file' => 'Format file tidak dikenali. Sheet "control stock" harus punya baris header berisi '
                .'Machine Name, Tools Name, Tools Name YES, Rack Location, Part No., Part Name, Life Time, FORECAST, dan Current Stock.',
        ]);
    }

    /**
     * Ambil tanggal bulan forecast di baris bawah header (5 kolom). Jika tanggal tidak berurutan
     * (mis. Nov-2026, Des-2026, Jan-2026), tahunnya dinaikkan agar kronologis.
     *
     * @param  array<int, mixed>  $row
     * @param  array{month_row: int, columns: array<string, int>}  $layout
     * @return list<?string>
     */
    private function parseForecastMonths(array $row, array $layout): array
    {
        $months = [];
        $corrections = [];
        $previous = null;

        for ($i = 0; $i < ToolingCalculatorService::FORECAST_MONTHS; $i++) {
            $date = $this->toDate($row[$layout['columns']['forecasts'] + $i] ?? null);

            if ($date !== null && $previous !== null && $date->lessThanOrEqualTo($previous)) {
                $original = $date;

                while ($date->lessThanOrEqualTo($previous)) {
                    $date = $date->addYear();
                }

                $corrections[] = $original->format('d-M-Y').' → '.$date->format('d-M-Y');
            }

            $months[] = $date?->toDateString();
            $previous = $date ?? $previous;
        }

        if ($corrections !== []) {
            $this->warnings[] = 'Tanggal header forecast (baris '.$layout['month_row'].') tidak berurutan, tahun disesuaikan: '.implode(', ', $corrections).'.';
        }

        return $months;
    }

    /**
     * @param  array<int, array<int, mixed>>  $rows
     * @param  array{data_row: int, columns: array<string, int>, optional: list<string>, by_name: bool, in_days: array<int, int>, out_days: array<int, int>, has_records: bool}  $layout
     * @return array<string, array<string, mixed>> keyed by tools_name_yes
     */
    private function parseItems(array $rows, array $layout): array
    {
        $items = [];
        $columns = $layout['columns'];
        $at = static fn (array $cells, string $field): mixed => isset($columns[$field]) ? ($cells[$columns[$field]] ?? null) : null;
        $letter = static fn (string $field): string => isset($columns[$field]) ? Coordinate::stringFromColumnIndex($columns[$field] + 1) : '—';
        $forecastLetters = $letter('forecasts').'–'.Coordinate::stringFromColumnIndex($columns['forecasts'] + ToolingCalculatorService::FORECAST_MONTHS);

        // Format baru: rumus sering ditarik sampai baris kosong, jadi baris kosong dinilai dari kolom isian saja.
        $inputs = array_flip(array_intersect_key($columns, [...self::TEXT_FIELDS, 'current_stock' => 1, 'life_time' => 1]));
        ksort($rows);

        $rows = array_filter($rows, fn (array $cells, int $rowNumber): bool => $rowNumber >= $layout['data_row']
            && ! $this->isBlankRow($layout['by_name'] ? array_intersect_key($cells, $inputs) : $cells), ARRAY_FILTER_USE_BOTH);

        // Baris tanpa Tools Name dan Tools Name YES bukan data tool (mis. sisa Part No) → diabaikan, jumlahnya dilaporkan.
        $filled = count($rows);
        $rows = array_filter($rows, fn (array $cells): bool => $this->text($at($cells, 'tools_name')) !== null
            || $this->text($at($cells, 'tools_name_yes')) !== null);

        if ($filled > count($rows)) {
            $this->warnings[] = ($filled - count($rows)).' baris tanpa Tools Name dan Tools Name YES diabaikan (bukan data tool).';
        }

        /** @var array<string, list<int>> $rowsByName nama yang dipakai lebih dari satu baris → semua barisnya ditahan */
        $rowsByName = [];

        foreach ($rows as $rowNumber => $cells) {
            $rowsByName[(string) $this->text($at($cells, 'tools_name_yes'))][] = $rowNumber;
        }

        foreach ($rows as $rowNumber => $cells) {
            $text = [];
            $problems = [];

            foreach (self::TEXT_FIELDS as $field => $label) {
                $text[$field] = $this->text($at($cells, $field));

                if (self::isExcelError($text[$field])) {
                    $problems[] = self::problem($field, $letter($field), $label, "error Excel {$text[$field]}");
                } elseif ($text[$field] === null && ! in_array($field, $layout['optional'], true)) {
                    $problems[] = self::problem($field, $letter($field), $label, 'kosong');
                }
            }

            // Tanpa kolom Step: kode station diambil dari nama tool, dan kedua nama harus menyebut kode yang sama.
            if (! isset($columns['step'])) {
                $nameCodes = self::stationCodes($text['tools_name']);
                $yesCodes = self::stationCodes($text['tools_name_yes']);
                $text['step'] = implode(' ', $nameCodes ?: $yesCodes) ?: null;

                if ($nameCodes !== [] && $yesCodes !== [] && (array_diff($nameCodes, $yesCodes) !== [] || array_diff($yesCodes, $nameCodes) !== [])) {
                    $problems[] = self::problem('step', $letter('tools_name').'/'.$letter('tools_name_yes'), 'Step', sprintf(
                        'beda: Tools Name %s, Tools Name YES %s',
                        implode(' ', $nameCodes),
                        implode(' ', $yesCodes),
                    ));
                }
            }

            $toolsNameYes = $text['tools_name_yes'];
            $toolsName = $text['tools_name'];
            $sameName = $toolsNameYes === null ? [] : array_diff($rowsByName[$toolsNameYes], [$rowNumber]);

            if ($sameName !== []) {
                $problems[] = self::problem('tools_name_yes', $letter('tools_name_yes'), 'Tools Name YES', 'dobel dengan baris '.implode(', ', $sameName));
            }

            // Kosong ≠ 0: stok 0 adalah data valid, sel kosong berarti belum diisi.
            [$currentStock, $stockProblem] = $this->wholeNumber($at($cells, 'current_stock'));

            if ($stockProblem === null && $currentStock < 0) {
                $stockProblem = 'tidak boleh negatif';
            }

            if ($stockProblem !== null) {
                $problems[] = self::problem('current_stock', $letter('current_stock'), 'Current Stock', $stockProblem);
            }

            [$lifeTime, $lifeProblem] = $this->wholeNumber($at($cells, 'life_time'));

            if ($lifeProblem === null && $lifeTime <= 0) {
                $lifeProblem = 'harus lebih dari 0';
            }

            if ($lifeProblem !== null) {
                $problems[] = self::problem('life_time', $letter('life_time'), 'Life Time', $lifeProblem);
            }

            $forecastCells = array_slice($cells, $columns['forecasts'], ToolingCalculatorService::FORECAST_MONTHS);

            $forecastErrors = array_values(array_filter(
                array_map(fn (mixed $value): ?string => $this->text($value), $forecastCells),
                self::isExcelError(...),
            ));

            // Forecast dianggap belum diisi bila kelima bulan kosong atau 0 semua:
            // tanpa forecast, Min Stock dan status stok tidak bisa dihitung.
            if ($forecastErrors !== []) {
                $problems[] = self::problem('forecasts', $forecastLetters, 'Forecast', "error Excel {$forecastErrors[0]}");
            } elseif (array_filter($forecastCells, fn (mixed $value): bool => $this->text($value) !== null) === []) {
                $problems[] = self::problem('forecasts', $forecastLetters, 'Forecast', 'kosong semua (5 bulan)');
            } elseif (max(ToolingCalculatorService::normalizeForecasts($forecastCells)) <= 0) {
                $problems[] = self::problem('forecasts', $forecastLetters, 'Forecast', 'belum ada (0 semua, 5 bulan)');
            }

            if ($problems !== []) {
                $this->issues[] = [
                    'row' => $rowNumber,
                    'tools_name_yes' => $toolsNameYes,
                    'problems' => $problems,
                    'row_data' => [
                        'no' => $this->text($at($cells, 'no')),
                        ...$text,
                        'current_stock' => $this->text($at($cells, 'current_stock')),
                        'life_time' => $this->text($at($cells, 'life_time')),
                        'forecasts' => array_map(fn (mixed $value): ?string => $this->text($value), array_values($forecastCells)),
                    ],
                ];

                continue;
            }

            $leadTime = (int) round(ToolingCalculatorService::toNumber($at($cells, 'lead_time_days')));

            if ($leadTime <= 0) {
                $leadTime = self::DEFAULT_LEAD_TIME_DAYS;
                $this->warnings[] = "Baris {$rowNumber} ({$toolsNameYes}): Lead time ({$letter('lead_time_days')}) kosong, dipakai default {$leadTime} hari.";
            }

            $forecasts = ToolingCalculatorService::normalizeForecasts($forecastCells);

            $no = ToolingCalculatorService::toNumber($at($cells, 'no'));

            $customer = $this->text($at($cells, 'customer'));
            $supplier = $this->text($at($cells, 'supplier_name'));
            $price = round(ToolingCalculatorService::toNumber($at($cells, 'price')), 2);

            $items[$toolsNameYes] = [
                'row' => $rowNumber,
                'no' => $no > 0 ? (int) $no : null,
                'customer' => self::isExcelError($customer) ? null : $customer,
                'machine_name' => $text['machine_name'],
                'step' => $text['step'],
                'tools_name' => $toolsName,
                'yes_name' => $text['yes_name'],
                'part_name' => $text['part_name'],
                'tools_name_yes' => $toolsNameYes,
                'rack_location' => $text['rack_location'],
                'part_no' => $text['part_no'],
                'current_stock' => $currentStock,
                'life_time' => $lifeTime,
                'forecasts' => $forecasts,
                'lead_time_days' => $leadTime,
                // Error rumus / harga 0 di Excel = belum diketahui.
                'supplier_name' => self::isExcelError($supplier) ? null : $supplier,
                'price' => $price > 0 ? $price : null,
                'record' => $layout['has_records'] ? $this->parseRecord($cells, $layout, $rowNumber, $toolsNameYes) : null,
            ];
        }

        return $items;
    }

    /**
     * Kolom tanggal 1, 2, 3, … di bawah header IN / OUT TOOLING.
     *
     * @param  array<int, mixed>  $subHeader
     * @return array<int, int> tanggal => indeks kolom
     */
    private function dayColumns(array $subHeader, ?int $first): array
    {
        $days = [];

        for ($day = 1; $first !== null && $day <= 31; $day++) {
            if ((int) ToolingCalculatorService::toNumber($subHeader[$first + $day - 1] ?? null) !== $day) {
                break;
            }

            $days[$day] = $first + $day - 1;
        }

        return $days;
    }

    /**
     * Rekap bulanan satu baris. Hanya catatan: tidak pernah mengubah stok.
     *
     * @param  array<int, mixed>  $cells
     * @param  array{columns: array<string, int>, in_days: array<int, int>, out_days: array<int, int>}  $layout
     * @return array{beginning_book: ?int, in_daily: array<int, int>, out_daily: array<int, int>, remark: ?string}
     */
    private function parseRecord(array $cells, array $layout, int $rowNumber, string $toolsNameYes): array
    {
        $daily = [];

        foreach (['IN' => $layout['in_days'], 'OUT' => $layout['out_days']] as $type => $days) {
            $daily[$type] = [];

            foreach ($days as $day => $index) {
                [$qty, $problem] = $this->wholeNumber($cells[$index] ?? null);

                if ($problem === 'kosong' || ($problem === null && $qty === 0)) {
                    continue;
                }

                if ($problem !== null || $qty < 0) {
                    $this->warnings[] = "Baris {$rowNumber} ({$toolsNameYes}): {$type} tanggal {$day} ".($problem ?? 'negatif').', tidak dicatat di rekap.';

                    continue;
                }

                $daily[$type][$day] = $qty;
            }
        }

        [$beginning, $beginningProblem] = $this->wholeNumber($cells[$layout['columns']['beginning_book'] ?? -1] ?? null);
        $remark = $this->text($cells[$layout['columns']['remark'] ?? -1] ?? null);

        return [
            'beginning_book' => $beginningProblem === null ? $beginning : null,
            'in_daily' => $daily['IN'],
            'out_daily' => $daily['OUT'],
            'remark' => self::isExcelError($remark) ? null : $remark,
        ];
    }

    /**
     * Satu catatan per tool per bulan (bulan pertama forecast); upload ulang bulan yang sama menggantinya.
     *
     * @param  array<string, array<string, mixed>>  $items
     */
    private function storeRecords(string $referenceNo, array $items, ?string $firstMonth, DateTimeInterface $now): int
    {
        $items = array_filter($items, fn (array $item): bool => $item['record'] !== null);

        if ($items === [] || $firstMonth === null) {
            return 0;
        }

        $period = CarbonImmutable::parse($firstMonth)->startOfMonth()->toDateString();

        foreach (array_chunk($items, 500, true) as $chunk) {
            $ids = ToolsInventory::query()->whereIn('tools_name_yes', array_map(strval(...), array_keys($chunk)))->pluck('id', 'tools_name_yes');
            $records = [];

            foreach ($chunk as $name => $item) {
                $records[] = [
                    'tool_id' => $ids[$name],
                    'period' => $period,
                    'beginning_book' => $item['record']['beginning_book'],
                    'in_daily' => json_encode((object) $item['record']['in_daily']),
                    'out_daily' => json_encode((object) $item['record']['out_daily']),
                    'ending_actual' => $item['current_stock'],
                    'remark' => $item['record']['remark'],
                    'reference_no' => $referenceNo,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            DB::table('tool_monthly_records')->upsert($records, ['tool_id', 'period'], [
                'beginning_book', 'in_daily', 'out_daily', 'ending_actual', 'remark', 'reference_no', 'updated_at',
            ]);
        }

        return count($items);
    }

    /**
     * @param  array<string, array<string, mixed>>  $items
     * @param  list<?string>  $months
     */
    private function persist(array $items, array $months, bool $syncStock, string $picName): array
    {
        $referenceNo = 'IMP-'.now()->format('Ymd-His');

        return DB::transaction(function () use ($items, $months, $syncStock, $picName, $referenceNo): array {
            $names = array_keys($items);

            /** @var Collection<string, ToolsInventory> $existing */
            $existing = collect();

            foreach (array_chunk($names, 1000) as $chunk) {
                $existing = $existing->union(
                    ToolsInventory::query()->whereIn('tools_name_yes', $chunk)->orderBy('id')->lockForUpdate()->get()->keyBy('tools_name_yes'),
                );
            }

            $now = now();
            $issueSummary = $this->storeIssues($referenceNo, $now);
            $monthsJson = json_encode($months);
            $records = [];
            $withoutRack = 0;

            foreach ($items as $name => $item) {
                // Kolom opsional yang kosong di Excel tidak menghapus data yang sudah ada di sistem.
                foreach (['step', 'yes_name', 'rack_location', 'supplier_name', 'price'] as $field) {
                    $item[$field] ??= $existing->get($name)?->{$field};
                }

                $withoutRack += $item['rack_location'] === null ? 1 : 0;

                $records[] = [
                    'no' => $item['no'],
                    'customer' => $item['customer'],
                    'machine_name' => $item['machine_name'],
                    'step' => $item['step'],
                    'tools_name' => $item['tools_name'],
                    'yes_name' => $item['yes_name'],
                    'part_name' => $item['part_name'],
                    'tools_name_yes' => $name,
                    'rack_location' => $item['rack_location'],
                    'part_no' => $item['part_no'],
                    // Hanya dipakai saat INSERT (item baru); kolom ini tidak ikut di-update.
                    'current_stock' => $existing->has($name) ? (int) $existing[$name]->current_stock : $item['current_stock'],
                    'life_time' => $item['life_time'],
                    'forecasts' => json_encode($item['forecasts']),
                    'forecast_months' => $monthsJson,
                    'lead_time_days' => $item['lead_time_days'],
                    'supplier_name' => $item['supplier_name'],
                    'price' => $item['price'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            $updateColumns = [
                'no', 'customer', 'machine_name', 'step', 'tools_name', 'yes_name', 'part_name',
                'rack_location', 'part_no', 'life_time', 'forecasts', 'forecast_months', 'lead_time_days',
                'supplier_name', 'price', 'updated_at',
            ];

            foreach (array_chunk($records, 500) as $chunk) {
                DB::table('tools_inventory')->upsert($chunk, ['tools_name_yes'], $updateColumns);
            }

            $monthlyRecords = $this->storeRecords($referenceNo, $items, $months[0], $now);

            // Station mengikuti kolom Step (kecuali yang sudah diatur admin).
            foreach (array_chunk($names, 1000) as $chunk) {
                ToolStationService::sync(ToolsInventory::query()->whereIn('tools_name_yes', $chunk)->pluck('id')->all());
            }

            // Stok awal item baru → audit log.
            $newNames = array_values(array_diff($names, $existing->keys()->all()));
            $initialLogged = 0;

            foreach (array_chunk($newNames, 1000) as $chunk) {
                $logs = ToolsInventory::query()
                    ->whereIn('tools_name_yes', $chunk)
                    ->where('current_stock', '>', 0)
                    ->get(['id', 'current_stock'])
                    ->map(fn (ToolsInventory $tool): array => [
                        'tool_id' => $tool->id,
                        'type' => TransactionType::OpnameAdjust->value,
                        'qty_change' => $tool->current_stock,
                        'stock_before' => 0,
                        'stock_after' => $tool->current_stock,
                        'reference_no' => $referenceNo,
                        'pic_name' => $picName,
                        'notes' => 'Stok awal dari import master Excel',
                        'created_at' => $now,
                        'updated_at' => $now,
                    ])
                    ->all();

                if ($logs !== []) {
                    DB::table('stock_transactions')->insert($logs);
                    $initialLogged += count($logs);
                }
            }

            // Opsional: samakan stok item lama dengan kolom K Excel.
            $stockAdjusted = 0;

            if ($syncStock) {
                foreach ($existing as $name => $tool) {
                    $target = (int) $items[$name]['current_stock'];
                    $delta = $target - (int) $tool->current_stock;

                    if ($delta === 0) {
                        continue;
                    }

                    $this->mutations->applyToLockedTool($tool, TransactionType::OpnameAdjust, $delta, [
                        'reference_no' => $referenceNo,
                        'pic_name' => $picName,
                        'notes' => sprintf('Sinkronisasi stok dari import master: sistem %d → Excel %d', $tool->current_stock, $target),
                    ]);

                    $stockAdjusted++;
                }
            }

            return [
                'reference_no' => $referenceNo,
                'total_rows' => count($items) + count($this->issues),
                'created' => count($newNames),
                'updated' => $existing->count(),
                'skipped' => count($this->issues),
                'held_new' => $issueSummary[ImportIssueStatus::NewHeld->value],
                'held_update' => $issueSummary[ImportIssueStatus::UpdateHeld->value],
                'without_rack' => $withoutRack,
                'monthly_records' => $monthlyRecords,
                'stock_adjusted' => $stockAdjusted,
                'initial_stock_logged' => $initialLogged,
                'forecast_months' => $months,
                'errors' => array_slice($this->errors, 0, self::MAX_MESSAGES),
                'warnings' => array_slice($this->warnings, 0, self::MAX_MESSAGES),
            ];
        }, StockMutationService::TRANSACTION_ATTEMPTS);
    }

    /**
     * Ganti seluruh isi `tool_import_issues` dengan hasil import ini (dipanggil di dalam transaksi).
     *
     * @return array<string, int> jumlah per status
     */
    private function storeIssues(string $referenceNo, DateTimeInterface $now): array
    {
        $summary = array_fill_keys(array_map(fn (ImportIssueStatus $status): string => $status->value, ImportIssueStatus::cases()), 0);
        $names = array_values(array_unique(array_filter(array_column($this->issues, 'tools_name_yes'))));
        $known = collect();

        foreach (array_chunk($names, 1000) as $chunk) {
            $known = $known->union(ToolsInventory::query()->whereIn('tools_name_yes', $chunk)->pluck('id', 'tools_name_yes'));
        }

        DB::table('tool_import_issues')->delete();
        $records = [];

        foreach ($this->issues as $issue) {
            $name = $issue['tools_name_yes'];
            $status = $name !== null && $known->has($name) ? ImportIssueStatus::UpdateHeld : ImportIssueStatus::NewHeld;

            $summary[$status->value]++;
            $this->errors[] = sprintf(
                'Baris %d (%s): %s — %s.',
                $issue['row'],
                $name ?? 'tanpa Tools Name YES',
                implode(', ', array_map(fn (array $problem): string => "{$problem['column']} {$problem['label']} {$problem['reason']}", $issue['problems'])),
                mb_strtolower($status->label()),
            );

            $records[] = [
                'reference_no' => $referenceNo,
                'excel_row' => $issue['row'],
                'tools_name_yes' => $name,
                'tool_id' => $name !== null ? $known->get($name) : null,
                'status' => $status->value,
                'problems' => json_encode($issue['problems']),
                'row_data' => json_encode($issue['row_data']),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk($records, 500) as $chunk) {
            DB::table('tool_import_issues')->insert($chunk);
        }

        return $summary;
    }

    /**
     * @return array{field: string, column: string, label: string, reason: string}
     */
    private static function problem(string $field, string $column, string $label, string $reason): array
    {
        return ['field' => $field, 'column' => $column, 'label' => $label, 'reason' => $reason];
    }

    /** Nilai error Excel, mis. #REF! / #N/A / #DIV/0!. */
    private static function isExcelError(?string $value): bool
    {
        return $value !== null && preg_match('~^#(REF!|N/A|DIV/0!|VALUE!|NAME\?|NULL!|NUM!)~i', $value) === 1;
    }

    /** @return list<string> kode `N#` di dalam nama tool; kosong bila tidak ada */
    private static function stationCodes(?string $name): array
    {
        return preg_match('/\d+\s*#/', (string) $name) === 1 ? ToolStationService::codesFromStep($name) : [];
    }

    /**
     * Angka bulat dari sel Excel. Sel kosong → [null, 'kosong']; teks bukan angka → [null, 'bukan angka'].
     *
     * @return array{0: int, 1: ?string}
     */
    private function wholeNumber(mixed $value): array
    {
        $text = $this->text($value);

        if ($text === null) {
            return [0, 'kosong'];
        }

        if (self::isExcelError($text)) {
            return [0, "error Excel {$text}"];
        }

        $clean = str_replace([' ', "\u{00A0}"], '', $text);

        if (! is_numeric($clean)) {
            return [0, 'bukan angka'];
        }

        return [(int) round((float) $clean), null];
    }

    /**
     * @param  array<int, mixed>  $cells
     */
    private function isBlankRow(array $cells): bool
    {
        foreach ($cells as $value) {
            if ($value !== null && trim((string) $value) !== '') {
                return false;
            }
        }

        return true;
    }

    /**
     * Trim teks (termasuk non-breaking space). Angka bulat dikonversi tanpa ".0".
     */
    private function text(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_float($value) && floor($value) === $value) {
            $value = (string) (int) $value;
        }

        $value = (string) $value;
        $text = preg_replace('/^[\s\x{00A0}]+|[\s\x{00A0}]+$/u', '', $value) ?? trim($value);

        return $text === '' ? null : $text;
    }

    private function toDate(mixed $value): ?CarbonImmutable
    {
        try {
            if ($value instanceof DateTimeInterface) {
                return CarbonImmutable::instance($value)->startOfDay();
            }

            if (is_numeric($value) && (float) $value > 0) {
                return CarbonImmutable::instance(ExcelDate::excelToDateTimeObject((float) $value))->startOfDay();
            }

            if (is_string($value) && trim($value) !== '') {
                return CarbonImmutable::parse($value)->startOfDay();
            }
        } catch (Throwable) {
            // Header bulan tidak valid → null (UI akan menampilkan "Bulan n").
        }

        return null;
    }
}
