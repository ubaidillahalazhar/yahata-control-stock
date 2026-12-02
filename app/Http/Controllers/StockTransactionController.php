<?php

namespace App\Http\Controllers;

use App\Enums\TransactionType;
use App\Exceptions\InsufficientStockException;
use App\Http\Requests\StoreStockTransactionRequest;
use App\Http\Resources\StockTransactionResource;
use App\Http\Resources\ToolingResource;
use App\Models\StockTransaction;
use App\Models\ToolsInventory;
use App\Services\StockMutationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class StockTransactionController extends Controller
{
    public function __construct(private readonly StockMutationService $mutations) {}

    /**
     * Module 2: Quick Stock Transaction (IN / OUT).
     */
    public function create(Request $request): Response
    {
        $tools = ToolsInventory::query()->ordered()->get();
        $recent = StockTransaction::query()->with('tool')->latest('id')->limit(15)->get();
        $type = strtoupper((string) $request->query('type', 'IN'));

        return Inertia::render('Transactions/Create', [
            'tools' => ToolingResource::collection($tools)->resolve(),
            'recentTransactions' => StockTransactionResource::collection($recent)->resolve(),
            'initialToolId' => $request->integer('tool_id') ?: null,
            'initialType' => in_array($type, ['IN', 'OUT'], true) ? $type : 'IN',
        ]);
    }

    /**
     * Form khusus Transaksi IN (Penerimaan Barang dari Supplier / Vendor).
     */
    public function createIn(Request $request): Response
    {
        $tools = ToolsInventory::query()->ordered()->get();

        return Inertia::render('Transactions/InCreate', [
            'tools' => ToolingResource::collection($tools)->resolve(),
            'initialToolId' => $request->integer('tool_id') ?: null,
            'today' => now()->toDateString(),
        ]);
    }

    /**
     * Simpan Transaksi IN dan tambah stok item tooling.
     */
    public function storeIn(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'transaction_date' => ['required', 'date'],
            'tool_id' => ['required', 'exists:tools_inventory,id'],
            'supplier' => ['required', 'string', 'max:150'],
            'qty' => ['required', 'integer', 'min:1'],
            'reference_no' => ['required', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:500'],
        ], [], [
            'transaction_date' => 'Tanggal',
            'tool_id' => 'Item Tooling',
            'supplier' => 'Supplier / Vendor',
            'qty' => 'Jumlah diterima (pcs)',
            'reference_no' => 'No. PO / Surat Jalan',
            'notes' => 'Catatan',
        ]);

        $transaction = DB::transaction(function () use ($validated, $request): StockTransaction {
            $trx = $this->mutations->record(
                toolId: (int) $validated['tool_id'],
                type: TransactionType::from('IN'),
                qtyChange: (int) $validated['qty'],
                attributes: [
                    'transaction_date' => $validated['transaction_date'],
                    'supplier' => trim($validated['supplier']),
                    'reference_no' => trim($validated['reference_no']),
                    'pic_name' => $request->user()->name,
                    'notes' => filled($validated['notes'] ?? null) ? trim($validated['notes']) : null,
                ],
            );

            // Pastikan kolom baru tersimpan meskipun service memfilter daftar atribut
            $trx->forceFill([
                'transaction_date' => $validated['transaction_date'],
                'supplier' => trim($validated['supplier']),
            ])->save();

            return $trx;
        });

        $transaction->load('tool');

        return back()->with('success', sprintf(
            'Transaksi IN tersimpan: %s (+%d pcs: %d → %d).',
            $transaction->tool->tools_name_yes,
            $transaction->qty_change,
            $transaction->stock_before,
            $transaction->stock_after,
        ));
    }

    /**
     * Ambil & rapikan parameter filter Riwayat Transaksi IN.
     *
     * @return array{date_from: ?string, date_to: ?string, tool_id: ?int, search: ?string}
     */
    private function extractHistoryFilters(Request $request): array
    {
        return [
            'date_from' => $request->string('date_from')->trim()->toString() ?: null,
            'date_to' => $request->string('date_to')->trim()->toString() ?: null,
            'tool_id' => $request->integer('tool_id') ?: null,
            'search' => $request->string('search')->trim()->toString() ?: null,
        ];
    }

    /**
     * Riwayat Transaksi IN (Penerimaan Barang) + akses Slip Cetak.
     */
    public function historyIn(Request $request): Response
    {
        $filters = $this->extractHistoryFilters($request);

        $baseQuery = StockTransaction::query()
            ->where('type', TransactionType::from('IN'))
            ->filter($filters);

        $summary = [
            'total_transactions' => (clone $baseQuery)->count(),
            'total_qty' => (int) (clone $baseQuery)->sum('qty_change'),
        ];

        $transactions = (clone $baseQuery)
            ->with('tool')
            ->orderByRaw('COALESCE(transaction_date, CAST(created_at AS DATE)) DESC')
            ->latest('id')
            ->paginate(20)
            ->withQueryString()
            ->through(fn (StockTransaction $trx): array => [
                'id' => $trx->id,
                'transaction_date' => ($trx->transaction_date ?? $trx->created_at)?->format('d/m/Y'),
                'reference_no' => $trx->reference_no ?: sprintf('TRX-%06d', $trx->id),
                'supplier' => $trx->supplier ?: '—',
                'qty_change' => (int) $trx->qty_change,
                'stock_before' => (int) $trx->stock_before,
                'stock_after' => (int) $trx->stock_after,
                'pic_name' => $trx->pic_name ?: '—',
                'notes' => $trx->notes,
                'tool' => [
                    'id' => $trx->tool?->id,
                    'tools_name_yes' => $trx->tool?->tools_name_yes ?? '—',
                    'machine_name' => $trx->tool?->machine_name ?? '—',
                    'rack_location' => $trx->tool?->rack_location ?? '—',
                ],
            ]);

        $tools = ToolsInventory::query()
            ->ordered()
            ->get(['id', 'tools_name_yes', 'machine_name', 'rack_location']);

        return Inertia::render('Transactions/InHistory', [
            'transactions' => $transactions,
            'tools' => $tools,
            'filters' => $filters,
            'summary' => $summary,
        ]);
    }

    /**
     * Export rekapitulasi Riwayat Transaksi IN ke format .xlsx sesuai filter aktif.
     */
    public function exportHistoryIn(Request $request): StreamedResponse
    {
        $filters = $this->extractHistoryFilters($request);

        $transactions = StockTransaction::query()
            ->where('type', TransactionType::from('IN'))
            ->filter($filters)
            ->with('tool')
            ->orderByRaw('COALESCE(transaction_date, CAST(created_at AS DATE)) DESC')
            ->latest('id')
            ->get();

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Riwayat Transaksi IN');

        // Kop / Judul Laporan
        $sheet->setCellValue('A1', 'PT. YAHATA FASTENER INDONESIA — PRODUCTION DEPARTMENT');
        $sheet->setCellValue('A2', 'REKAPITULASI RIWAYAT TRANSAKSI IN (PENERIMAAN BARANG TOOLING)');
        $sheet->mergeCells('A1:L1');
        $sheet->mergeCells('A2:L2');
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(12);
        $sheet->getStyle('A2')->getFont()->setBold(true)->setSize(11);

        // Keterangan Filter Aktif
        $selectedTool = $filters['tool_id']
            ? ToolsInventory::query()->find($filters['tool_id'])?->tools_name_yes
            : null;

        $filterSummary = sprintf(
            'Periode: %s s/d %s | Item Tooling: %s | Pencarian: %s | Dicetak: %s',
            $filters['date_from'] ?: 'Semua',
            $filters['date_to'] ?: 'Semua',
            $selectedTool ?: 'Semua Item',
            $filters['search'] ?: '—',
            now()->format('d/m/Y H:i'),
        );
        $sheet->setCellValue('A3', $filterSummary);
        $sheet->mergeCells('A3:L3');
        $sheet->getStyle('A3')->getFont()->setItalic(true)->setSize(9)->getColor()->setRGB('475569');

        // Header Tabel (Baris 5)
        $headerRow = 5;
        $headers = [
            'No',
            'Tanggal',
            'Item Tooling (Tools Name YES)',
            'Mesin',
            'Lokasi Rak',
            'Supplier / Vendor',
            'Jumlah Diterima (pcs)',
            'Stok Awal (pcs)',
            'Stok Akhir (pcs)',
            'No. PO / Surat Jalan',
            'PIC Penerima',
            'Catatan',
        ];

        foreach ($headers as $index => $heading) {
            $col = Coordinate::stringFromColumnIndex($index + 1);
            $sheet->setCellValue("{$col}{$headerRow}", $heading);
        }

        $sheet->getStyle("A{$headerRow}:L{$headerRow}")->applyFromArray([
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

        // Isi Data Transaksi
        $row = $headerRow + 1;
        $totalQty = 0;

        foreach ($transactions as $idx => $trx) {
            $qty = (int) $trx->qty_change;
            $totalQty += $qty;

            $sheet->setCellValue("A{$row}", $idx + 1);
            $sheet->setCellValue("B{$row}", ($trx->transaction_date ?? $trx->created_at)?->format('d/m/Y') ?? '—');
            $sheet->setCellValue("C{$row}", $trx->tool?->tools_name_yes ?? '—');
            $sheet->setCellValue("D{$row}", $trx->tool?->machine_name ?? '—');
            $sheet->setCellValue("E{$row}", $trx->tool?->rack_location ?? '—');
            $sheet->setCellValue("F{$row}", $trx->supplier ?: '—');
            $sheet->setCellValue("G{$row}", $qty);
            $sheet->setCellValue("H{$row}", (int) $trx->stock_before);
            $sheet->setCellValue("I{$row}", (int) $trx->stock_after);
            $sheet->setCellValue("J{$row}", $trx->reference_no ?: sprintf('TRX-%06d', $trx->id));
            $sheet->setCellValue("K{$row}", $trx->pic_name ?: '—');
            $sheet->setCellValue("L{$row}", $trx->notes ?: '—');

            $row++;
        }

        // Baris Total Rekapitulasi
        $lastDataRow = $row - 1;
        $sheet->setCellValue("A{$row}", 'TOTAL REKAPITULASI ('.$transactions->count().' TRANSAKSI)');
        $sheet->mergeCells("A{$row}:F{$row}");
        $sheet->setCellValue("G{$row}", $totalQty);

        $sheet->getStyle("A{$row}:L{$row}")->applyFromArray([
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
            $sheet->getStyle('A'.($headerRow + 1).":B{$lastDataRow}")
                ->getAlignment()
                ->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle('G'.($headerRow + 1).":I{$row}")
                ->getNumberFormat()
                ->setFormatCode('#,##0');
        } else {
            $sheet->getStyle("G{$row}")->getNumberFormat()->setFormatCode('#,##0');
        }

        // Border seluruh tabel
        $sheet->getStyle("A{$headerRow}:L{$row}")->applyFromArray([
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

        $filename = sprintf('rekapitulasi-transaksi-in-%s.xlsx', now()->format('Y-m-d'));

        return response()->streamDownload(function () use ($spreadsheet): void {
            $writer = new Xlsx($spreadsheet);
            $writer->save('php://output');
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    public function store(StoreStockTransactionRequest $request): RedirectResponse
    {
        try {
            $transaction = $this->mutations->record(
                toolId: (int) $request->validated('tool_id'),
                type: $request->transactionType(),
                qtyChange: $request->qtyChange(),
                attributes: $request->safe()->only(['reference_no', 'pic_name', 'notes']),
            );
        } catch (InsufficientStockException $exception) {
            throw $exception->toValidationException('qty');
        }

        $transaction->load('tool');

        return redirect()
            ->route('transactions.show', $transaction)
            ->with('success', sprintf(
                '%s %d pcs — %s. Stok: %d → %d. Slip bukti mutasi siap dicetak.',
                $transaction->type->value,
                abs($transaction->qty_change),
                $transaction->tool->tools_name_yes,
                $transaction->stock_before,
                $transaction->stock_after,
            ));
    }

    public function show(StockTransaction $stockTransaction): Response
    {
        $stockTransaction->load('tool');

        return Inertia::render('Transactions/Show', [
            'transaction' => [
                'id' => $stockTransaction->id,
                'reference_no' => $stockTransaction->reference_no ?: sprintf('TRX-%06d', $stockTransaction->id),
                'transaction_date' => $stockTransaction->transaction_date?->format('d/m/Y'),
                'supplier' => $stockTransaction->supplier,
                'type' => $stockTransaction->type->value,
                'qty_change' => $stockTransaction->qty_change,
                'stock_before' => $stockTransaction->stock_before,
                'stock_after' => $stockTransaction->stock_after,
                'pic_name' => $stockTransaction->pic_name,
                'notes' => $stockTransaction->notes,
                'created_at' => $stockTransaction->created_at?->format('d/m/Y H:i'),
                'tool' => [
                    'tools_name_yes' => $stockTransaction->tool?->tools_name_yes,
                    'item_name' => $stockTransaction->tool?->item_name ?? $stockTransaction->tool?->part_name,
                    'machine_name' => $stockTransaction->tool?->machine_name,
                    'rack_location' => $stockTransaction->tool?->rack_location,
                    'unit' => $stockTransaction->tool?->unit ?? 'PCS',
                ],
            ],
        ]);
    }
}