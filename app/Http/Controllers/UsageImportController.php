<?php

namespace App\Http\Controllers;

use App\Http\Requests\ApplyUsageImportRequest;
use App\Http\Requests\UploadUsageImportRequest;
use App\Services\UsageImportService;
use Illuminate\Http\RedirectResponse;
use Maatwebsite\Excel\Exceptions\NoTypeDetectedException;
use PhpOffice\PhpSpreadsheet\Exception as SpreadsheetException;

/**
 * Import Pemakaian Life Time (Day) dari export Production Report: upload (+ mulai tanggal) → review → terapkan.
 */
class UsageImportController extends Controller
{
    public function __construct(private readonly UsageImportService $import) {}

    /**
     * Baca & validasi file (belum menulis data pemakaian).
     */
    public function preview(UploadUsageImportRequest $request): RedirectResponse
    {
        ini_set('memory_limit', '512M');

        try {
            $preview = $this->import->preview($request->file('usage_file'), $request->validated('start_date'));
        } catch (SpreadsheetException|NoTypeDetectedException $exception) {
            return back()->with('error', 'File Excel tidak dapat dibaca: '.$exception->getMessage());
        }

        $summary = $preview['summary'];
        $message = $summary['error_rows'] > 0
            ? sprintf('%d baris bermasalah. Tidak ada yang dimasukkan — perbaiki file lalu upload ulang.', $summary['error_rows'])
            : sprintf('Preview sejak %s siap: %d baris cycle (%d baru, %d berubah, %d sama), %d tool. Periksa lalu klik "Terapkan".',
                $preview['start_label'], $summary['rows'], $summary['new_rows'], $summary['changed_rows'], $summary['same_rows'], $summary['tools']);

        return back()
            ->with($summary['error_rows'] > 0 ? 'error' : 'success', $message)
            ->with('usage_preview', $preview);
    }

    /**
     * Masukkan baris baru / berubah dalam satu transaksi (batch PLT-...); baris yang sama persis dilewati.
     */
    public function apply(ApplyUsageImportRequest $request): RedirectResponse
    {
        $result = $this->import->apply(
            token: $request->validated('token'),
            includeRows: $request->validated('include_rows') ?? [],
            appliedBy: (string) $request->user()?->name,
        );

        $number = fn (int $value): string => number_format($value, 0, ',', '.');
        $message = match (true) {
            ! $result['changed'] => 'Tidak ada perubahan: isi file sama persis dengan import sebelumnya.',
            $result['inserted'] === 0 && $result['updated'] === 0 => sprintf(
                '%s disimpan: %s angka mesin. Belum ada pemakaian tool yang berubah; pemakaian masuk otomatis saat life tool diaktifkan.',
                $result['batch_label'],
                $number($result['readings']),
            ),
            default => sprintf(
                '%s diterapkan: %s baris pemakaian, %d tool, total %s pcs%s%s.',
                $result['batch_label'],
                $number($result['inserted']),
                $result['tools'],
                $number($result['total_qty']),
                $result['updated'] > 0 ? sprintf(' · %d baris lama diupdate', $result['updated']) : '',
                $result['flagged'] > 0 ? sprintf(' · %d koreksi admin perlu dicek', $result['flagged']) : '',
            ),
        };

        return back()
            ->with('success', $message)
            ->with('usage_result', $result);
    }
}
