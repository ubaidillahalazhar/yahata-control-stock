<?php

namespace Tests;

use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/** File Production Report tiruan dengan susunan kolom seperti export asli. */
trait BuildsProductionReport
{
    /** @var list<string> */
    private array $reportFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->reportFiles as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    /** Satu baris: "04/Nov/2026 08:00" + Q'ty untuk mesin BF-01. */
    private function hour(string $at, mixed $qty, string $machine = 'BF-01 (CBP-136)', string $part = '983951-09011-C', string $operator = 'Saipul ', string $jo = '43422-1', string $comment = ''): array
    {
        [$date, $time] = explode(' ', $at);

        return [$machine, $date, $time, '1:Running Production', $qty, 0, $operator, $comment, 'AIA', $part, 'Collar', '19.9 x 14', 54, 'MA1', 'LOT1', $jo, 'FR'];
    }

    /** @param  list<list<mixed>>  $rows */
    private function reportFile(array $rows, array $above = []): UploadedFile
    {
        $headings = ['Machine', 'Date', 'Time', 'Function', "Q'ty(Pcs)", "Q'ty(Kg)", 'Operator', 'Comment', 'Customer', 'Part No.', 'Part Name', 'Size', 'RPM', 'Mat Lot No.', 'Lot No.', 'J/O No.', 'Process'];
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();

        foreach ([...$above, $headings, ...$rows] as $r => $row) {
            foreach (array_values($row) as $c => $value) {
                if ($value !== null && $value !== '') {
                    $sheet->getCell([$c + 1, $r + 1])->setValueExplicit($value, is_string($value) ? DataType::TYPE_STRING : DataType::TYPE_NUMERIC);
                }
            }
        }

        $path = tempnam(sys_get_temp_dir(), 'pr').'.xlsx';
        (new Xlsx($spreadsheet))->save($path);
        $this->reportFiles[] = $path;

        return new UploadedFile($path, 'Production_Report.xlsx', null, null, true);
    }

    /** @return array<string, mixed> */
    private function previewReport(array $rows, string $startDate = '2026-11-01', array $above = []): array
    {
        $this->post('/sync/usage-preview', ['usage_file' => $this->reportFile($rows, $above), 'start_date' => $startDate])
            ->assertSessionHasNoErrors();

        return session('usage_preview');
    }

    private function applyReport(array $preview, array $includeRows = []): TestResponse
    {
        return $this->post('/sync/usage-apply', ['token' => $preview['token'], 'include_rows' => $includeRows]);
    }

    private function importReport(array $rows, string $startDate = '2026-11-01'): void
    {
        $this->applyReport($this->previewReport($rows, $startDate))->assertSessionHasNoErrors();
        $this->travel(1)->seconds();
    }
}
