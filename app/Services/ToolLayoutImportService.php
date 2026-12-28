<?php

namespace App\Services;

use App\Models\RackRelayoutLog;
use App\Models\RackSlot;
use App\Models\StorageBox;
use App\Models\ToolsInventory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use RuntimeException;

class ToolLayoutImportService
{
    /** @var array<string, int> */
    private const ROW_START_SHEET3 = [
        'A' => 2,
        'B' => 9,
        'C' => 17,
        'D' => 24,
    ];

    /** @var list<int> Kolom awal RAK di Sheet4 (1-based: A, D, G, J) */
    private const BLOCK_COLS_SHEET4 = [1, 4, 7, 10];

    /**
     * @return array{slots: int, free_slots: int, boxes: int, total_physical_boxes: int, linked_tools: int}
     */
    public function importFromPath(
        string $filePath,
        string $zoneName = 'Ruang Tooling Utama',
        bool $resetOldData = false,
        ?int $userId = null,
    ): array {
        $spreadsheet = IOFactory::load($filePath);
        $sheet3 = $spreadsheet->getSheetByName('Sheet3');
        $sheet4 = $spreadsheet->getSheetByName('Sheet4');

        if (! $sheet3 || ! $sheet4) {
            throw new RuntimeException('File Excel harus memiliki sheet "Sheet3" dan "Sheet4" sesuai format LAYOUT TOOL STOCK NEW.xlsx.');
        }

        // 1. Parse Sheet4 (slot -> nama singkat & QTY BOX)
        $sheet4Map = [];
        $maxRow4 = $sheet4->getHighestRow();
        foreach (self::BLOCK_COLS_SHEET4 as $startCol) {
            for ($row = 2; $row <= $maxRow4; $row++) {
                $slotCode = $this->clean($sheet4->getCell([$startCol, $row])->getValue());
                if ($slotCode === null) {
                    continue;
                }
                $slotCode = strtoupper($slotCode);
                $sheet4Map[$slotCode] = [
                    'short' => $this->clean($sheet4->getCell([$startCol + 1, $row])->getValue()) ?? '',
                    'qty_box' => $this->clean($sheet4->getCell([$startCol + 2, $row])->getValue()) ?? '',
                ];
            }
        }

        // 2. Gabungkan dengan Sheet3 (nama lengkap & pemecahan sub-kolom)
        $parsedSlots = [];
        foreach (self::ROW_START_SHEET3 as $rowGroup => $startRow) {
            for ($slotNumber = 1; $slotNumber <= 18; $slotNumber++) {
                $slotCode = $rowGroup.$slotNumber;
                $rowIndex = $startRow + (($slotNumber - 1) % 6);
                $bayGroup = match (true) {
                    $slotNumber <= 6 => "{$rowGroup}1-{$rowGroup}6",
                    $slotNumber <= 12 => "{$rowGroup}7-{$rowGroup}12",
                    default => "{$rowGroup}13-{$rowGroup}18",
                };

                [$col1, $col2] = match (true) {
                    $slotNumber <= 6 => [1, null],
                    $slotNumber <= 12 => [6, 9],
                    default => [11, 14],
                };

                $v1 = $this->clean($sheet3->getCell([$col1, $rowIndex])->getValue());
                $v2 = $col2 ? $this->clean($sheet3->getCell([$col2, $rowIndex])->getValue()) : null;

                $info4 = $sheet4Map[$slotCode] ?? ['short' => '', 'qty_box' => ''];
                $qtySpec = $info4['qty_box'];
                $shortRaw = $info4['short'];

                $boxes = [];
                if ($qtySpec !== '' && strtoupper($v1 ?? '') !== 'FREE') {
                    if (str_contains($qtySpec, '.')) {
                        $qtys = array_map('intval', explode('.', $qtySpec));
                        $shortParts = array_values(array_filter(array_map('trim', explode('/', $shortRaw)), fn ($s) => $s !== ''));
                        $s3Parts = $this->splitSheet3($v1, $v2, count($qtys));

                        foreach ($qtys as $idx => $qty) {
                            $subIndex = $idx + 1;
                            $shortLabel = $shortParts[$idx] ?? ($s3Parts[$idx] ?? $slotCode);
                            $fullLabel = $s3Parts[$idx] ?? $shortLabel;
                            $boxes[] = [
                                'sub_index' => $subIndex,
                                'qr_token' => sprintf('BX-%s%02d-%d', $rowGroup, $slotNumber, $subIndex),
                                'layout_key' => $slotCode.'-'.$subIndex,
                                'part_label' => $fullLabel,
                                'short_label' => $shortLabel,
                                'qty_box' => max(1, $qty),
                                'slot_qty_spec' => $qtySpec,
                            ];
                        }
                    } else {
                        $fullLabel = trim(implode(' / ', array_filter([$v1, $v2])));
                        $boxes[] = [
                            'sub_index' => 1,
                            'qr_token' => sprintf('BX-%s%02d-1', $rowGroup, $slotNumber),
                            'layout_key' => $slotCode.'-1',
                            'part_label' => $fullLabel !== '' ? $fullLabel : $shortRaw,
                            'short_label' => $shortRaw !== '' ? $shortRaw : $fullLabel,
                            'qty_box' => max(1, (int) $qtySpec),
                            'slot_qty_spec' => $qtySpec,
                        ];
                    }
                }

                $parsedSlots[] = [
                    'slot_code' => $slotCode,
                    'row_group' => $rowGroup,
                    'bay_group' => $bayGroup,
                    'slot_number' => $slotNumber,
                    'boxes' => $boxes,
                ];
            }
        }

        // 3. Simpan dalam 1 transaksi DB (aman untuk PostgreSQL)
        return DB::transaction(function () use ($parsedSlots, $zoneName, $resetOldData, $userId): array {
            if ($resetOldData) {
                DB::table('rack_relayout_logs')->delete();
                DB::table('storage_box_tool')->delete();
                DB::table('storage_boxes')->delete();
                DB::table('rack_slots')->delete();
                // Bersihkan rack_location lama tanpa menghapus master tooling / histori transaksi
                ToolsInventory::query()->update(['rack_location' => null]);
            }

            $allTools = ToolsInventory::query()->get();
            $normalizedTools = $allTools->map(fn (ToolsInventory $tool) => [
                'model' => $tool,
                'keys' => array_filter([
                    $this->normalize($tool->part_name),
                    $this->normalize($tool->tools_name),
                ]),
            ]);

            $freeSlots = 0;
            $boxCount = 0;
            $physicalBoxes = 0;
            $linkedToolIds = [];

            foreach ($parsedSlots as $slotData) {
                $slot = RackSlot::query()->firstOrNew(['slot_code' => $slotData['slot_code']]);
                if (! $slot->exists || $resetOldData) {
                    $slot->zone_name = $zoneName;
                }
                $slot->row_group = $slotData['row_group'];
                $slot->bay_group = $slotData['bay_group'];
                $slot->slot_number = $slotData['slot_number'];
                $slot->status = count($slotData['boxes']) > 0 ? 'occupied' : 'free';
                $slot->save();

                if (count($slotData['boxes']) === 0) {
                    $freeSlots++;
                    continue;
                }

                foreach ($slotData['boxes'] as $b) {
                    $existing = StorageBox::query()->where('layout_key', $b['layout_key'])->first();

                    if ($existing && ! $resetOldData) {
                        // Pertahankan qr_token dan posisi relayout (rack_slot_id) saat update rutin
                        $existing->update([
                            'part_label' => $b['part_label'],
                            'short_label' => $b['short_label'],
                            'qty_box' => $b['qty_box'],
                            'slot_qty_spec' => $b['slot_qty_spec'],
                            'status' => 'active',
                        ]);
                        $box = $existing;
                    } else {
                        $box = StorageBox::query()->create([
                            'qr_token' => $b['qr_token'],
                            'layout_key' => $b['layout_key'],
                            'rack_slot_id' => $slot->id,
                            'sub_index' => $b['sub_index'],
                            'part_label' => $b['part_label'],
                            'short_label' => $b['short_label'],
                            'qty_box' => $b['qty_box'],
                            'slot_qty_spec' => $b['slot_qty_spec'],
                            'status' => 'active',
                        ]);
                    }

                    $boxCount++;
                    $physicalBoxes += $b['qty_box'];

                    // Auto-link awal yang ketat (hanya kecocokan persis setelah normalisasi)
                    if ($resetOldData || $box->tools()->count() === 0) {
                        $targets = array_unique(array_filter([
                            $this->normalize($b['part_label']),
                            $this->normalize($b['short_label']),
                        ]));

                        $matchedIds = [];
                        foreach ($normalizedTools as $entry) {
                            foreach ($targets as $target) {
                                if (strlen($target) >= 3 && in_array($target, $entry['keys'], true)) {
                                    $matchedIds[] = $entry['model']->id;
                                    break;
                                }
                            }
                        }

                        if (! empty($matchedIds)) {
                            $box->tools()->syncWithoutDetaching($matchedIds);
                            $slotCode = $box->rackSlot?->slot_code ?? $slot->slot_code;
                            ToolsInventory::query()
                                ->whereIn('id', $matchedIds)
                                ->update(['rack_location' => $slotCode]);
                            $linkedToolIds = array_merge($linkedToolIds, $matchedIds);
                        }
                    }
                }
            }

            // Rekalkulasi status hunian seluruh slot & pastikan token Per Item Tooling tersedia
            RackSlot::query()->get()->each->refreshOccupancy();
            ToolsInventory::query()->whereNull('qr_token')->get()->each->ensureQrToken();

            RackRelayoutLog::query()->create([
                'storage_box_id' => null,
                'action' => $resetOldData ? 'reset_layout' : 'import_layout',
                'to_zone' => $zoneName,
                'reason' => sprintf(
                    '%s dari Excel (%d slot, %d box group, %d box fisik)',
                    $resetOldData ? 'Reset & import ulang layout' : 'Update layout',
                    count($parsedSlots),
                    $boxCount,
                    $physicalBoxes,
                ),
                'user_id' => $userId,
            ]);

            return [
                'slots' => count($parsedSlots),
                'free_slots' => $freeSlots,
                'boxes' => $boxCount,
                'total_physical_boxes' => $physicalBoxes,
                'linked_tools' => count(array_unique($linkedToolIds)),
            ];
        });
    }

    /** @return list<string>|null */
    private function splitSheet3(?string $v1, ?string $v2, int $expectedCount): ?array
    {
        $parts = [];
        foreach ([$v1, $v2] as $value) {
            if ($value === null || $value === '') {
                continue;
            }
            if (str_contains($value, '/')) {
                foreach (explode('/', $value) as $chunk) {
                    $chunk = trim($chunk);
                    if ($chunk !== '') {
                        $parts[] = $chunk;
                    }
                }
            } else {
                $parts[] = $value;
            }
        }

        return count($parts) === $expectedCount ? $parts : null;
    }

    private function clean(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $trimmed = trim(preg_replace('/\s+/', ' ', (string) $value) ?? '');

        return $trimmed === '' ? null : $trimmed;
    }

    private function normalize(?string $value): string
    {
        if (! $value) {
            return '';
        }

        return (string) preg_replace('/[^A-Z0-9]+/', '', Str::upper($value));
    }
}