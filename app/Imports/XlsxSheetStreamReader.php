<?php

namespace App\Imports;

use DOMElement;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\StringHelper;
use RuntimeException;
use XMLReader;
use ZipArchive;

/**
 * Membaca SATU sheet .xlsx secara streaming (baris per baris) dengan pemakaian memori kecil.
 *
 * Kenapa: PhpSpreadsheet mem-parse seluruh XML sheet ke memori sebelum read filter bekerja.
 * Master "control stock" bisa berisi ratusan ribu sel berformat di kanan kolom DE (XML ±20 MB)
 * sehingga satu upload makan ±200 MB RAM — cukup untuk membuat instance kecil (Render 512 MB) restart.
 *
 * Hasilnya disamakan dengan ControlStockSheetImport lewat Maatwebsite:
 *  - kunci = nomor baris Excel 1..baris tertinggi, nilai = [indeks kolom 0-based => nilai] sepanjang kolom A..batas;
 *  - sel berformula → nilai cache terakhir dari Excel (tidak dihitung ulang);
 *  - konversi nilai mengikuti Reader\Xlsx + Cell::setValueExplicit + DefaultValueBinder.
 *
 * Mengembalikan null bila file bukan .xlsx biasa (mis. .xls, Strict OOXML, tipe sel "d"),
 * supaya pemanggil kembali ke pembaca PhpSpreadsheet.
 */
final class XlsxSheetStreamReader
{
    private const NS_REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    /**
     * @param  string  $targetSheet  nama sheet yang dicari (case-insensitive, di-trim); tidak ada → sheet pertama
     * @return array<int, array<int, mixed>>|null
     */
    public static function read(string $path, string $targetSheet, string $lastColumn): ?array
    {
        if (! is_file($path) || file_get_contents($path, length: 4) !== "PK\x03\x04") {
            return null;
        }

        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            return null;
        }

        $tempFile = null;

        try {
            [$sheetEntry, $sharedStringsEntry] = self::locateEntries($zip, $targetSheet);

            if ($sheetEntry === null) {
                return null;
            }

            $sharedStrings = $sharedStringsEntry === null ? [] : self::readSharedStrings($zip, $sharedStringsEntry);
            $tempFile = self::extractToTemp($zip, $sheetEntry);

            return self::readSheet($tempFile, $sharedStrings, self::columnIndex($lastColumn));
        } catch (UnsupportedXlsxException) {
            return null;
        } finally {
            $zip->close();

            if ($tempFile !== null && is_file($tempFile)) {
                @unlink($tempFile);
            }
        }
    }

    /**
     * @return array{0: string|null, 1: string|null} [entry sheet, entry sharedStrings]
     */
    private static function locateEntries(ZipArchive $zip, string $targetSheet): array
    {
        $workbookXml = self::entryContents($zip, 'xl/workbook.xml');
        $relsXml = self::entryContents($zip, 'xl/_rels/workbook.xml.rels');

        if ($workbookXml === null || $relsXml === null) {
            return [null, null];
        }

        $workbook = simplexml_load_string($workbookXml);
        $rels = simplexml_load_string($relsXml);

        if ($workbook === false || $rels === false || ! isset($workbook->sheets->sheet)) {
            return [null, null];
        }

        $targets = [];
        $sharedStringsEntry = null;

        foreach ($rels->Relationship as $relationship) {
            $target = self::resolveTarget((string) $relationship['Target']);
            $targets[(string) $relationship['Id']] = $target;

            if (str_ends_with((string) $relationship['Type'], '/sharedStrings')) {
                $sharedStringsEntry = $target;
            }
        }

        $chosen = null;
        $first = null;

        foreach ($workbook->sheets->sheet as $sheet) {
            $relId = (string) ($sheet->attributes(self::NS_REL)['id'] ?? '');
            $entry = $targets[$relId] ?? null;

            if ($entry === null) {
                return [null, null];
            }

            $first ??= $entry;

            if (mb_strtolower(trim((string) $sheet['name'])) === mb_strtolower(trim($targetSheet))) {
                $chosen = $entry;
                break;
            }
        }

        return [$chosen ?? $first, $sharedStringsEntry];
    }

    private static function resolveTarget(string $target): string
    {
        return str_starts_with($target, '/') ? ltrim($target, '/') : 'xl/'.$target;
    }

    private static function entryContents(ZipArchive $zip, string $entry): ?string
    {
        $index = $zip->locateName($entry, ZipArchive::FL_NOCASE);

        if ($index === false) {
            return null;
        }

        $contents = $zip->getFromIndex($index);

        return $contents === false ? null : $contents;
    }

    /** Salin entry zip ke file sementara agar XMLReader bisa membacanya secara streaming. */
    private static function extractToTemp(ZipArchive $zip, string $entry): string
    {
        $index = $zip->locateName($entry, ZipArchive::FL_NOCASE);
        $source = $index === false ? false : $zip->getStream((string) $zip->getNameIndex($index));

        if ($source === false) {
            throw new UnsupportedXlsxException("Entry {$entry} tidak ditemukan.");
        }

        $tempFile = (string) tempnam(sys_get_temp_dir(), 'xlsx_sheet_');
        $target = fopen($tempFile, 'wb');

        if ($target === false) {
            fclose($source);
            throw new RuntimeException('Tidak bisa membuat file sementara untuk membaca Excel.');
        }

        stream_copy_to_stream($source, $target);
        fclose($source);
        fclose($target);

        return $tempFile;
    }

    /**
     * Shared string → teks polos (sama dengan RichText::getPlainText(); fonetik <rPh> diabaikan).
     *
     * @return list<string>
     */
    private static function readSharedStrings(ZipArchive $zip, string $entry): array
    {
        $tempFile = self::extractToTemp($zip, $entry);
        $reader = new XMLReader;

        try {
            if (! $reader->open($tempFile, null, LIBXML_NONET | LIBXML_COMPACT)) {
                throw new UnsupportedXlsxException('sharedStrings tidak terbaca.');
            }

            $strings = [];
            $moved = $reader->read();

            while ($moved) {
                if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'si') {
                    $node = $reader->expand();
                    $strings[] = $node instanceof DOMElement ? self::stringItemText($node) : '';
                    $moved = $reader->next(); // sudah di elemen berikutnya: jangan read() lagi

                    continue;
                }

                $moved = $reader->read();
            }

            return $strings;
        } finally {
            $reader->close();
            @unlink($tempFile);
        }
    }

    /** Isi <si> / <is>: pakai <t> langsung bila ada, selain itu gabungan <r><t>. */
    private static function stringItemText(DOMElement $item): string
    {
        $text = null;
        $runs = '';

        foreach ($item->childNodes as $child) {
            if (! $child instanceof DOMElement) {
                continue;
            }

            if ($child->localName === 't' && $text === null) {
                $text = $child->textContent;
            } elseif ($child->localName === 'r') {
                foreach ($child->childNodes as $runChild) {
                    if ($runChild instanceof DOMElement && $runChild->localName === 't') {
                        $runs .= $runChild->textContent;
                    }
                }
            }
        }

        return StringHelper::controlCharacterOOXML2PHP($text ?? $runs);
    }

    /**
     * @param  list<string>  $sharedStrings
     * @return array<int, array<int, mixed>>
     */
    private static function readSheet(string $file, array $sharedStrings, int $lastIndex): array
    {
        $reader = new XMLReader;

        if (! $reader->open($file, null, LIBXML_NONET | LIBXML_COMPACT)) {
            throw new UnsupportedXlsxException('Sheet tidak terbaca.');
        }

        $values = [];
        $highestRow = 0;
        $rowNumber = 0;
        $column = 0;

        try {
            $moved = $reader->read();

            while ($moved) {
                if ($reader->nodeType !== XMLReader::ELEMENT) {
                    $moved = $reader->read();

                    continue;
                }

                if ($reader->localName === 'row') {
                    $attribute = $reader->getAttribute('r');
                    $rowNumber = $attribute !== null && $attribute !== '' ? (int) $attribute : $rowNumber + 1;
                    $column = 0;
                    $moved = $reader->read();

                    continue;
                }

                if ($reader->localName !== 'c') {
                    $moved = $reader->read();

                    continue;
                }

                $reference = (string) $reader->getAttribute('r');
                $column = $reference === '' ? $column + 1 : self::columnIndex($reference);

                if ($column > $lastIndex) {
                    $moved = $reader->next(); // sel di kanan batas kolom: lewati tanpa memuat isinya

                    continue;
                }

                $cell = $reader->expand();

                if (! $cell instanceof DOMElement) {
                    $moved = $reader->next();

                    continue;
                }

                $highestRow = max($highestRow, $rowNumber);
                $value = self::cellValue($cell, (string) $reader->getAttribute('t'), $sharedStrings);

                if ($value !== null) {
                    $values[$rowNumber][$column - 1] = $value;
                }

                $moved = $reader->next();
            }
        } finally {
            $reader->close();
        }

        $empty = array_fill(0, $lastIndex, null);
        $rows = [];

        for ($row = 1; $row <= $highestRow; $row++) {
            $rows[$row] = isset($values[$row]) ? array_replace($empty, $values[$row]) : $empty;
        }

        return $rows;
    }

    /**
     * Nilai sel persis seperti hasil getValue() / getOldCalculatedValue() PhpSpreadsheet (read data only).
     *
     * @param  list<string>  $sharedStrings
     */
    private static function cellValue(DOMElement $cell, string $type, array $sharedStrings): mixed
    {
        $v = null;
        $f = null;
        $inline = null;

        foreach ($cell->childNodes as $child) {
            if (! $child instanceof DOMElement) {
                continue;
            }

            match ($child->localName) {
                'v' => $v ??= $child->textContent,
                'f' => $f ??= $child,
                'is' => $inline ??= $child,
                default => null,
            };
        }

        $hasFormula = $f !== null;

        switch ($type) {
            case 's':
                if ($v === null || $v === '') {
                    return '';
                }

                return DataType::checkString($sharedStrings[(int) $v] ?? '');

            case 'b':
                if ($hasFormula) {
                    return self::toBoolean($v);
                }

                return $v === null ? null : self::toBoolean($v);

            case 'str':
                $useFormula = $hasFormula && ($f->textContent !== '' || strtolower($f->getAttribute('t')) === 'shared');

                return $useFormula ? self::cached($v) : DataType::checkString($v);

            case 'inlineStr':
                if ($hasFormula) {
                    return self::cached($v);
                }

                return DataType::checkString($inline === null ? '' : self::stringItemText($inline));

            case 'e':
                if ($hasFormula) {
                    return self::cached($v);
                }

                return DataType::checkErrorCode($v);

            case '':
            case 'n':
                if ($hasFormula) {
                    return self::cached($v);
                }

                if ($v === null || $v === '') {
                    return $type === 'n' ? null : $v;
                }

                return $type === 'n' ? 0 + $v : self::bindUntyped($v);

            default:
                // mis. "d" (tanggal ISO) — jarang; serahkan ke PhpSpreadsheet.
                throw new UnsupportedXlsxException("Tipe sel {$type} tidak didukung pembaca streaming.");
        }
    }

    /** Nilai cache formula: Cell::setCalculatedValue() menyimpan angka sebagai float. */
    private static function cached(?string $v): mixed
    {
        return is_numeric($v) ? (float) $v : $v;
    }

    private static function toBoolean(?string $v): bool
    {
        return match ($v) {
            '0' => false,
            '1' => true,
            default => (bool) $v,
        };
    }

    /** Sel tanpa atribut t: mengikuti DefaultValueBinder. */
    private static function bindUntyped(string $value): mixed
    {
        $value = StringHelper::sanitizeUTF8($value);

        if (strlen($value) > 1 && $value[0] === '=') {
            return null; // dianggap formula tanpa nilai cache
        }

        $dataType = \PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder::dataTypeForValue($value);

        return match ($dataType) {
            DataType::TYPE_NUMERIC => 0 + $value,
            DataType::TYPE_ERROR => DataType::checkErrorCode($value),
            default => DataType::checkString($value),
        };
    }

    private static function columnIndex(string $reference): int
    {
        $index = 0;
        $length = strlen($reference);

        for ($i = 0; $i < $length; $i++) {
            $char = ord($reference[$i]);

            if ($char >= 65 && $char <= 90) {
                $index = $index * 26 + ($char - 64);
            } elseif ($char >= 97 && $char <= 122) {
                $index = $index * 26 + ($char - 96);
            } else {
                break;
            }
        }

        return $index;
    }
}
