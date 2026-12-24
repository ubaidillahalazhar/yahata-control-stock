<?php

namespace Tests\Feature;

use App\Imports\ControlStockSheetImport;
use App\Imports\ToolingMasterImport;
use App\Imports\XlsxSheetStreamReader;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\RichText\RichText;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xls;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Pembaca streaming master harus menghasilkan array yang SAMA PERSIS (===) dengan pembaca
 * PhpSpreadsheet lama, hanya dengan memori jauh lebih kecil.
 */
class XlsxSheetStreamReaderTest extends TestCase
{
    /** @var list<string> */
    private array $tempFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    #[Test]
    public function it_matches_the_phpspreadsheet_reader_cell_for_cell(): void
    {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->setTitle('Lain')->setCellValue('A1', 'sheet yang salah');

        $sheet = $spreadsheet->createSheet()->setTitle(' Control Stock ');
        $sheet->setCellValue('A1', 'RECORD');
        $sheet->setCellValue('B1', 7054);
        $sheet->setCellValue('C1', 12.5);
        $sheet->setCellValue('D1', '=B1*2');            // formula angka → nilai cache (float)
        $sheet->setCellValue('E1', '="AB"&"CD"');       // formula teks (t="str")
        $sheet->setCellValue('F1', '=1/0');             // formula error (t="e")
        $sheet->setCellValue('G1', true);
        $sheet->setCellValueExplicit('H1', '0123', DataType::TYPE_STRING);
        $sheet->setCellValue('I1', "baris1\r\nbaris2");
        $sheet->setCellValue('J1', 46357);              // tanggal sebagai serial Excel

        $rich = new RichText;
        $rich->createText('Rich ');
        $rich->createTextRun('Text')->getFont()?->setBold(true);
        $sheet->setCellValue('K1', $rich);

        $sheet->setCellValue('DE2', 'kolom terakhir');
        $sheet->setCellValue('DF2', 'di luar batas');   // tidak boleh terbaca
        $sheet->setCellValue('A7', 'setelah baris kosong');
        $sheet->getStyle('A9')->getFont()->setBold(true); // sel kosong berformat

        $path = $this->save($spreadsheet, new Xlsx($spreadsheet), 'xlsx');

        $stream = XlsxSheetStreamReader::read($path, 'control stock', ControlStockSheetImport::LAST_COLUMN);

        $legacy = new ControlStockSheetImport;
        Excel::import(new ToolingMasterImport($legacy, ' Control Stock '), $path);

        $this->assertNotNull($stream);
        $this->assertSame($legacy->rows, $stream);
        $this->assertSame('RECORD', $stream[1][0]);
        $this->assertSame(14108.0, $stream[1][3]);
        $this->assertSame('Rich Text', $stream[1][10]);
        $this->assertCount(109, $stream[2]);
    }

    #[Test]
    public function it_falls_back_to_the_first_sheet_when_the_target_is_missing(): void
    {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->setTitle('Data')->setCellValue('A1', 'pertama');
        $spreadsheet->createSheet()->setTitle('Kedua')->setCellValue('A1', 'kedua');

        $rows = XlsxSheetStreamReader::read($this->save($spreadsheet, new Xlsx($spreadsheet), 'xlsx'), 'control stock', 'DE');

        $this->assertSame('pertama', $rows[1][0] ?? null);
    }

    #[Test]
    public function it_returns_null_for_non_xlsx_files_so_the_old_reader_is_used(): void
    {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->setCellValue('A1', 'xls lama');

        $this->assertNull(XlsxSheetStreamReader::read($this->save($spreadsheet, new Xls($spreadsheet), 'xls'), 'control stock', 'DE'));
    }

    private function save(Spreadsheet $spreadsheet, Xlsx|Xls $writer, string $extension): string
    {
        $path = tempnam(sys_get_temp_dir(), 'stream_test_').'.'.$extension;
        $writer->save($path);
        $spreadsheet->disconnectWorksheets();
        $this->tempFiles[] = $path;

        return $path;
    }
}
