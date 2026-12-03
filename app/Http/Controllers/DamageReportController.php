<?php

namespace App\Http\Controllers;

use App\Enums\DamageAction;
use App\Enums\DamageReason;
use App\Exceptions\InsufficientStockException;
use App\Http\Requests\ListFilterRequest;
use App\Http\Requests\StoreDamageReportRequest;
use App\Http\Resources\DamageReportResource;
use App\Http\Resources\ToolingResource;
use App\Models\DamageReport;
use App\Models\ToolsInventory;
use App\Notifications\AdminAlert;
use App\Notifications\DamageReportNeedsReview;
use App\Notifications\DamageReportSubmitted;
use App\Services\DamageReportService;
use App\Services\ShotCountService;
use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DamageReportController extends Controller
{
    private const FILTER_KEYS = ['date_from', 'date_to', 'shift', 'damage_reason', 'action', 'operator', 'search', 'count', 'review'];

    public function __construct(
        private readonly DamageReportService $reports,
        private readonly ShotCountService $shotCount,
    ) {}

    /**
     * Ambil parameter filter yang valid dari request.
     *
     * @return array<string, mixed>
     */
    private function extractFilters(ListFilterRequest $request): array
    {
        return array_intersect_key($request->filters(), array_flip(self::FILTER_KEYS));
    }

    /**
     * Query terpadu untuk tampilan Riwayat Kerusakan & Export Excel.
     */
    private function buildFilteredQuery(ListFilterRequest $request): Builder
    {
        $filters = $this->extractFilters($request);
        $toolId = $request->integer('tool_id') > 0 ? $request->integer('tool_id') : null;

        return DamageReport::query()
            ->with('tool')
            ->visibleTo($request->user())
            ->filter($filters)
            ->when($toolId, fn (Builder $query) => $query->where('tool_id', $toolId))
            ->latest('reported_at')
            ->latest('id');
    }

    /**
     * Riwayat seluruh laporan kerusakan.
     */
    public function index(ListFilterRequest $request): Response
    {
        $filters = $this->extractFilters($request);
        $toolId = $request->integer('tool_id') > 0 ? $request->integer('tool_id') : null;
        $user = $request->user();

        $reports = $this->buildFilteredQuery($request)
            ->paginate(20)
            ->withQueryString();

        // Jumlah yang butuh perhatian (tanpa filter) → tombol filter cepat di atas tabel.
        $attention = [
            'count_pending' => DamageReport::query()->visibleTo($user)->filter(['count' => 'pending'])->count(),
            'count_overdue' => DamageReport::query()->visibleTo($user)->filter(['count' => 'overdue'])->count(),
            'needs_review' => DamageReport::query()->visibleTo($user)->filter(['review' => 'needed'])->count(),
        ];

        $tools = ToolsInventory::query()
            ->ordered()
            ->get(['id', 'tools_name_yes', 'machine_name', 'rack_location']);

        $responseFilters = $toolId ? [...$filters, 'tool_id' => (string) $toolId] : $filters;

        return Inertia::render('DamageReports/Index', [
            'reports' => DamageReportResource::collection($reports)->response()->getData(true),
            'attention' => $attention,
            'filters' => (object) $responseFilters,
            'reasons' => DamageReason::options(),
            'actions' => DamageAction::options(),
            'tools' => $tools,
        ]);
    }

    /**
     * Export rekapitulasi Riwayat Kerusakan ke format .xlsx sesuai filter aktif.
     */
    public function export(ListFilterRequest $request): StreamedResponse
    {
        $filters = $this->extractFilters($request);
        $toolId = $request->integer('tool_id') > 0 ? $request->integer('tool_id') : null;
        $reports = $this->buildFilteredQuery($request)->get();

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Riwayat Kerusakan');

        // Kop / Judul Laporan
        $sheet->setCellValue('A1', 'PT. YAHATA FASTENER INDONESIA — PRODUCTION DEPARTMENT');
        $sheet->setCellValue('A2', 'REKAPITULASI RIWAYAT LAPORAN KERUSAKAN & PENGGANTIAN PART TOOLING');
        $sheet->mergeCells('A1:O1');
        $sheet->mergeCells('A2:O2');
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(12);
        $sheet->getStyle('A2')->getFont()->setBold(true)->setSize(11);

        // Keterangan Filter Aktif
        $selectedTool = $toolId
            ? ToolsInventory::query()->find($toolId)?->tools_name_yes
            : null;

        $filterInfo = sprintf(
            'Periode: %s s/d %s | Shift: %s | Item: %s | Operator: %s | Pencarian: %s | Dicetak: %s',
            $filters['date_from'] ?? 'Semua',
            $filters['date_to'] ?? 'Semua',
            $filters['shift'] ?? 'Semua',
            $selectedTool ?? 'Semua Item',
            $filters['operator'] ?? 'Semua',
            $filters['search'] ?? '—',
            now()->format('d/m/Y H:i'),
        );
        $sheet->setCellValue('A3', $filterInfo);
        $sheet->mergeCells('A3:O3');
        $sheet->getStyle('A3')->getFont()->setItalic(true)->setSize(9)->getColor()->setRGB('475569');

        // Header Tabel (Baris 5)
        $headerRow = 5;
        $headers = [
            'No',
            'No. Laporan',
            'Waktu Laporan',
            'Item Tooling (Tools Name YES)',
            'Mesin',
            'Lokasi Rak',
            'Operator',
            'Shift',
            'Alasan Kerusakan',
            'Tindakan',
            'Qty (pcs)',
            'Shot Count',
            'Stok Awal (pcs)',
            'Stok Akhir (pcs)',
            'Catatan',
        ];

        foreach ($headers as $index => $heading) {
            $col = Coordinate::stringFromColumnIndex($index + 1);
            $sheet->setCellValue("{$col}{$headerRow}", $heading);
        }

        $sheet->getStyle("A{$headerRow}:O{$headerRow}")->applyFromArray([
            'font' => [
                'bold' => true,
                'color' => ['rgb' => 'FFFFFF'],
                'size' => 10,
            ],
            'fill' => [
                'fillType' => Fill::FILL_SOLID,
                'startColor' => ['rgb' => '1E293B'],
            ],
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_CENTER,
                'vertical' => Alignment::VERTICAL_CENTER,
            ],
        ]);
        $sheet->getRowDimension($headerRow)->setRowHeight(24);

        // Isi Data Laporan Kerusakan
        $row = $headerRow + 1;
        $totalQty = 0;

        foreach ($reports as $idx => $report) {
            $qty = (int) ($report->qty_replaced ?? 0);
            $totalQty += $qty;

            $reasonLabel = $this->resolveEnumLabel($report->damage_reason);
            $actionLabel = $this->resolveEnumLabel($report->action);

            $sheet->setCellValue("A{$row}", $idx + 1);
            $sheet->setCellValue("B{$row}", $report->report_no ?? sprintf('DR-%06d', $report->id));
            $sheet->setCellValue("C{$row}", ($report->reported_at ?? $report->created_at)?->format('d/m/Y H:i') ?? '—');
            $sheet->setCellValue("D{$row}", $report->tool?->tools_name_yes ?? '—');
            $sheet->setCellValue("E{$row}", $report->tool?->machine_name ?? '—');
            $sheet->setCellValue("F{$row}", $report->tool?->rack_location ?? '—');
            $sheet->setCellValue("G{$row}", $report->operator_name ?? '—');
            $sheet->setCellValue("H{$row}", $report->shift ?? '—');
            $sheet->setCellValue("I{$row}", $reasonLabel);
            $sheet->setCellValue("J{$row}", $actionLabel);
            $sheet->setCellValue("K{$row}", $qty);
            $sheet->setCellValue("L{$row}", $report->actual_shot_count !== null ? (int) $report->actual_shot_count : 'Menunggu');
            $sheet->setCellValue("M{$row}", $report->stock_before !== null ? (int) $report->stock_before : '—');
            $sheet->setCellValue("N{$row}", $report->stock_after !== null ? (int) $report->stock_after : '—');
            $sheet->setCellValue("O{$row}", $report->notes ?: '—');

            $row++;
        }

        // Baris Total Rekapitulasi
        $lastDataRow = $row - 1;
        $sheet->setCellValue("A{$row}", 'TOTAL REKAPITULASI ('.$reports->count().' LAPORAN)');
        $sheet->mergeCells("A{$row}:J{$row}");
        $sheet->setCellValue("K{$row}", $totalQty);

        $sheet->getStyle("A{$row}:O{$row}")->applyFromArray([
            'font' => [
                'bold' => true,
                'size' => 10,
            ],
            'fill' => [
                'fillType' => Fill::FILL_SOLID,
                'startColor' => ['rgb' => 'F1F5F9'],
            ],
        ]);

        // Format Angka & Alignment
        if ($lastDataRow >= $headerRow + 1) {
            $sheet->getStyle('A'.($headerRow + 1).":C{$lastDataRow}")
                ->getAlignment()
                ->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle('K'.($headerRow + 1).":N{$row}")
                ->getNumberFormat()
                ->setFormatCode('#,##0');
        } else {
            $sheet->getStyle("K{$row}")->getNumberFormat()->setFormatCode('#,##0');
        }

        // Border seluruh tabel
        $sheet->getStyle("A{$headerRow}:O{$row}")->applyFromArray([
            'borders' => [
                'allBorders' => [
                    'borderStyle' => Border::BORDER_THIN,
                    'color' => ['rgb' => 'CBD5E1'],
                ],
            ],
        ]);

        // Lebar kolom otomatis
        foreach (range(1, count($headers)) as $colIdx) {
            $colLetter = Coordinate::stringFromColumnIndex($colIdx);
            $sheet->getColumnDimension($colLetter)->setAutoSize(true);
        }

        $filename = sprintf('rekapitulasi-riwayat-kerusakan-%s.xlsx', now()->format('Y-m-d'));

        return response()->streamDownload(function () use ($spreadsheet): void {
            $writer = new Xlsx($spreadsheet);
            $writer->save('php://output');
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /**
     * Module 3: Form mobile yang dibuka via scan QR (?tool_id=… atau ?machine=…&rack=…).
     */
    public function create(Request $request): Response
    {
        $tools = ToolsInventory::query()->with('stations')->ordered()->get();
        $toolId = $request->integer('tool_id');

        return Inertia::render('DamageReports/Create', [
            'tools' => ToolingResource::collection($tools)->resolve(),
            'selectedToolId' => $toolId && $tools->contains('id', $toolId) ? $toolId : null,
            'scope' => [
                'machine' => $request->string('machine')->trim()->toString() ?: null,
                'rack' => $request->string('rack')->trim()->toString() ?: null,
            ],
            'reasons' => DamageReason::options(),
            'actions' => DamageAction::options(),
        ]);
    }

    public function store(StoreDamageReportRequest $request): RedirectResponse
    {
        try {
            $report = $this->reports->submit([...$request->validated(), 'user_id' => $request->user()->id]);
        } catch (InsufficientStockException $exception) {
            throw $exception->toValidationException('qty_replaced');
        }

        $report->loadMissing('tool');

        // Admin pelapor tidak perlu diberi tahu tentang laporannya sendiri.
        // Selisih negatif → satu notifikasi "perlu ditinjau" (sudah memuat info laporannya).
        rescue(fn () => AdminAlert::toAdmins(
            $report->needs_review ? new DamageReportNeedsReview($report) : new DamageReportSubmitted($report),
            except: $request->user(),
        ));

        $message = $report->action->cutsStock()
            ? sprintf('Laporan %s tersimpan. Stok dipotong %d pcs (%d → %d). Life tool di-reset.', $report->report_no, $report->qty_replaced, $report->stock_before, $report->stock_after)
            : sprintf('Laporan %s tersimpan (Regrind / Repair — stok & life tidak berubah).', $report->report_no);

        if ($report->count_pending) {
            $message .= ' Shot count belum diisi — lengkapi dari halaman ini setelah angka counter dibawa.';
        }

        return to_route('damage-reports.show', $report)->with('success', $message);
    }

    /**
     * Lengkapi shot count laporan yang dibuat dengan "count belum dibawa" (pelapor atau admin).
     */
    public function fillCount(Request $request, DamageReport $damageReport): RedirectResponse
    {
        $this->authorizeView($request, $damageReport);

        $validated = $request->validate([
            'actual_shot_count' => ['required', 'integer', 'min:0', 'max:'.StoreDamageReportRequest::MAX_SHOT_COUNT],
        ], [], ['actual_shot_count' => 'Aktual shot count']);

        $report = $this->shotCount->fillPendingCount($damageReport, (int) $validated['actual_shot_count'])->load('tool');

        if ($report->needs_review) {
            rescue(fn () => AdminAlert::toAdmins(new DamageReportNeedsReview($report), except: $request->user()));
        }

        return back()->with('success', sprintf(
            'Shot count %s disimpan (%s pcs, selisih %s dari sistem).',
            $report->report_no,
            number_format((int) $report->actual_shot_count, 0, ',', '.'),
            ($report->shot_variance >= 0 ? '+' : '').number_format((int) $report->shot_variance, 0, ',', '.'),
        ));
    }

    /**
     * Admin menandai laporan "perlu ditinjau" sudah diperiksa (data tidak diubah otomatis).
     */
    public function review(Request $request, DamageReport $damageReport): RedirectResponse
    {
        $validated = $request->validate(['review_note' => ['nullable', 'string', 'max:255']]);

        if (! $damageReport->isAwaitingReview()) {
            return back()->with('error', 'Laporan ini tidak sedang menunggu tinjauan.');
        }

        $damageReport->forceFill([
            'reviewed_by' => $request->user()->id,
            'reviewed_at' => now(),
            'review_note' => filled($validated['review_note'] ?? null) ? trim($validated['review_note']) : null,
        ])->save();

        return back()->with('success', sprintf('Laporan %s ditandai sudah ditinjau.', $damageReport->report_no));
    }

    private function authorizeView(Request $request, DamageReport $report): void
    {
        $user = $request->user();
        abort_unless($user->isAdmin() || $report->user_id === $user->id, 403, 'Laporan ini bukan milik akun Anda.');
    }

    private function resolveEnumLabel(mixed $value): string
    {
        if ($value === null) {
            return '—';
        }

        if (is_object($value) && method_exists($value, 'label')) {
            return (string) $value->label();
        }

        if ($value instanceof BackedEnum) {
            return (string) $value->value;
        }

        return (string) $value ?: '—';
    }

    /**
     * Slip / formulir resmi siap cetak.
     */
    public function show(Request $request, DamageReport $damageReport): Response
    {
        $this->authorizeView($request, $damageReport);

        $damageReport->load(['tool', 'stockTransaction', 'reviewer:id,name']);

        return Inertia::render('DamageReports/Show', [
            'report' => (new DamageReportResource($damageReport))->resolve(),
        ]);
    }
}