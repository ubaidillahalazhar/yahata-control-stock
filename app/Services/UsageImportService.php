<?php

namespace App\Services;

use App\Enums\UsageSource;
use App\Enums\UsageType;
use App\Http\Requests\StoreToolUsageRequest;
use App\Imports\ProductionReportImport;
use App\Models\MachineReading;
use App\Models\ToolsInventory;
use App\Models\ToolUsageLog;
use App\Models\UsageImportBatch;
use App\Support\ProductionCycle;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use Throwable;

/**
 * Import Pemakaian Life Time (Day) dari export "Production Report" — Upload → Review → Terapkan.
 *
 *  - Yang dibaca: Machine, Date, Time, Q'ty (Pcs), Part No. (+ Operator sebagai PIC).
 *    J/O No. dan Comment tidak dipakai. Baris dengan Machine atau Q'ty kosong dilewati.
 *  - Cara hitung (cycle / per jam / per hari / Ganti Tool): lihat ProductionCycle.
 *  - Mesin + part → SEMUA tool di master dengan Machine Name + Part No. sama. Nama mesin dicocokkan
 *    tanpa peduli urutan & tanda baca, lalu lewat MACHINE_ALIASES. Di luar master → dilewati.
 *  - Angka per jam disimpan sekali per mesin + part (`machine_readings`), juga untuk tool yang life-nya
 *    belum aktif, supaya laporan ganti tool yang terlambat bisa dihitung ulang.
 *  - Upload ulang: untuk mesin di file, angka pada rentang jam file diganti isi file. Tidak pernah dobel.
 *  - Angka terakhir sebelum "Mulai tanggal" disimpan sebagai patokan cycle yang masih berjalan.
 *  - Baris salah untuk mesin yang ada di master → tidak ada yang dimasukkan (all-or-nothing).
 */
final class UsageImportService
{
    /** Batas baris data file. */
    public const MAX_ROWS = 40000;

    /** Nama mesin di Production Report → nama di master (dikonfirmasi user 28/12/2026). */
    private const MACHINE_ALIASES = [
        'NF-01 (NF-19B)' => 'NF-01 NF-19',
        'HD-05 (NP-12)' => 'HD-05 NP-121',
        'GR-01 (MY-7640)' => 'GD MY760',
        'GR-02 (NT-3B)' => 'GD NT3B',
    ];

    /** Mesin yang Q'ty-nya hasil per jam, bukan angka naik per cycle. */
    private const HOURLY_MACHINES = '/\b(GR|SL)-?0?[12]\b/i';

    private const CACHE_PREFIX = 'usage-import:';

    private const CACHE_TTL_HOURS = 2;

    private const PIC_MAX = 100;

    /** Baris judul dicari di N baris pertama. */
    private const HEADER_SCAN_ROWS = 20;

    /** Kolom yang dibaca (judul dinormalisasi: huruf kecil, tanpa spasi / tanda baca). */
    private const COLUMNS = [
        'machine' => 'machine',
        'date' => 'date',
        'time' => 'time',
        'qty' => 'qtypcs',
        'operator' => 'operator',
        'part_no' => 'partno',
    ];

    private const REQUIRED_LABELS = "Machine, Date, Time, Q'ty(Pcs), Operator, Part No.";

    public function __construct(
        private readonly ToolLifeService $life,
        private readonly ProductionUsageService $usage,
    ) {}

    /**
     * @param  string  $startDate  Y-m-d — angka sebelum tanggal ini tidak dihitung
     * @return array<string, mixed>
     */
    public function preview(UploadedFile|string $file, string $startDate): array
    {
        $import = new ProductionReportImport;
        Excel::import($import, $file);

        $parsed = self::parse($import->rows, $startDate);
        $startLabel = CarbonImmutable::parse($startDate)->format('d/m/Y');

        if ($parsed['readings'] === [] && $parsed['errors'] === []) {
            throw ValidationException::withMessages([
                'usage_file' => "Tidak ada Q'ty untuk mesin di master sejak {$startLabel}. Cek mulai tanggal yang dipilih.",
            ]);
        }

        $merge = self::merge($parsed['readings'], $parsed['anchors']);
        $scopes = self::scopes($merge);
        $plan = $this->usage->plan($scopes);
        $rows = self::reviewRows($scopes, $plan['details']);
        $recordedIds = array_values(array_unique(array_column($plan['details'], 'tool_id')));
        $matchedIds = array_values(array_unique(array_merge([], ...array_column($scopes, 'tool_ids'))));
        $projection = $this->life->projectUsage($recordedIds, $plan['entries'], array_values($plan['cancel']));
        $tools = ToolsInventory::query()->whereIn('id', $recordedIds)->get(['id', 'tools_name_yes', 'tools_name', 'machine_name', 'life_time'])->keyBy('id');
        $hasErrors = $parsed['errors'] !== [];
        $token = (string) Str::uuid();
        $fileName = $file instanceof UploadedFile ? $file->getClientOriginalName() : basename($file);
        $status = fn (string $name): int => count(array_filter($rows, fn (array $row): bool => $row['status'] === $name));

        if (! $hasErrors) {
            Cache::put(self::CACHE_PREFIX.$token, [
                'file_name' => $fileName,
                'start_date' => $startDate,
                'readings' => $parsed['readings'],
                'anchors' => $parsed['anchors'],
                'row_keys' => array_column($rows, 'include_key', 'row'),
                'held' => self::heldKeys($plan),
            ], now()->addHours(self::CACHE_TTL_HOURS));
        }

        return [
            'token' => $hasErrors ? null : $token,
            'file_name' => $fileName,
            'start_date' => $startDate,
            'start_label' => $startLabel,
            'errors' => $parsed['errors'],
            'rows' => array_map(function (array $row): array {
                unset($row['include_key']);

                return $row;
            }, $rows),
            'skipped' => $parsed['skipped'],
            'other_inputs' => self::otherInputs($startDate, $scopes, $recordedIds),
            'tools' => $tools->map(fn (ToolsInventory $tool): array => [
                'tool_id' => $tool->id,
                'tools_name_yes' => $tool->tools_name_yes,
                'tools_name' => $tool->tools_name,
                'machine_name' => $tool->machine_name,
                'life_time' => (int) $tool->life_time,
                'life_used_before' => $projection[$tool->id]['life_used_before'],
                'life_used_after' => $projection[$tool->id]['life_used_after'],
                'tracked' => $projection[$tool->id]['tracked'],
                'cycle_start_at' => self::cycleStartAt($projection[$tool->id]['cycle_start']),
                'cycle_start_display' => self::cycleStartDisplay($projection[$tool->id]['cycle_start']),
            ])->values()->all(),
            'summary' => [
                'rows' => count($rows),
                'readings' => count($parsed['readings']),
                'new_readings' => count($merge['insert']),
                'error_rows' => count($parsed['errors']),
                'new_rows' => $status('new'),
                'changed_rows' => $status('changed'),
                'same_rows' => $status('same'),
                'held_rows' => count(array_filter($rows, fn (array $row): bool => $row['held_tools'] !== [])),
                'locked_rows' => count(array_filter($rows, fn (array $row): bool => $row['locked_tools'] > 0)),
                'flagged' => count($plan['flags']),
                'inactive_rows' => $status('inactive'),
                'replaced_logs' => count($plan['cancel']),
                'tools' => count($recordedIds),
                // Tool mesin + part di file yang tidak dicatat sama sekali (life belum aktif).
                'inactive_tools' => count(array_diff($matchedIds, $recordedIds)),
                'before_start_rows' => $parsed['before_start'],
                'blank_machine_rows' => $parsed['blank_machine'],
                'skipped_rows' => array_sum(array_column($parsed['skipped'], 'rows')),
            ],
        ];
    }

    /**
     * @param  list<int>  $includeRows  nomor baris review yang ditahan tetapi tetap dimasukkan
     * @return array<string, mixed>
     */
    public function apply(string $token, array $includeRows, string $appliedBy): array
    {
        $lock = Cache::lock(self::CACHE_PREFIX.'lock:'.$token, 120);

        if (! $lock->get()) {
            throw ValidationException::withMessages(['usage_import' => 'Import ini sedang diproses. Tunggu sebentar.']);
        }

        try {
            $cached = Cache::get(self::CACHE_PREFIX.$token);

            if ($cached === null) {
                throw ValidationException::withMessages([
                    'usage_import' => 'Preview sudah diterapkan atau kedaluwarsa ('.self::CACHE_TTL_HOURS.' jam). Upload ulang file.',
                ]);
            }

            $include = [];

            foreach ($includeRows as $row) {
                if (isset($cached['row_keys'][(int) $row])) {
                    $include[$cached['row_keys'][(int) $row]] = true;
                }
            }

            $result = DB::transaction(
                fn (): array => $this->store($cached, $include, $appliedBy),
                StockMutationService::TRANSACTION_ATTEMPTS,
            );
            Cache::forget(self::CACHE_PREFIX.$token);

            return $result;
        } finally {
            $lock->release();
        }
    }

    /**
     * @param  array<string, mixed>  $cached
     * @param  array<string, true>  $include
     * @return array<string, mixed>
     */
    private function store(array $cached, array $include, string $appliedBy): array
    {
        // Kunci tool dulu (urut ID), baru baca angka & baris yang ada: input lain menunggu.
        $keys = array_values(array_unique(array_column($cached['readings'], 'reading_key')));
        $toolIds = array_merge([], ...array_values(array_intersect_key(self::toolsByKey(), array_flip($keys))));
        sort($toolIds);

        foreach (array_chunk($toolIds, 500) as $chunk) {
            ToolsInventory::query()->whereIn('id', $chunk)->orderBy('id')->lockForUpdate()->get(['id']);
        }

        $batchNo = $this->batchNo();
        $merge = self::merge($cached['readings'], $cached['anchors'], $batchNo);
        $plan = $this->usage->plan(self::scopes($merge), $include);
        $held = self::heldKeys($plan);

        // Ada laporan Ganti Baru baru sejak preview dibuat → admin harus melihat reviewnya lagi.
        if (array_diff($held, $cached['held']) !== []) {
            throw ValidationException::withMessages([
                'usage_import' => 'Sejak preview dibuat, ada laporan kerusakan Ganti Baru baru untuk tool di file ini. Upload ulang file untuk review ulang.',
            ]);
        }

        foreach (array_chunk($merge['delete'], 500) as $chunk) {
            MachineReading::query()->whereIn('id', $chunk)->delete();
        }

        $now = now();

        foreach (array_chunk($merge['insert'], 500) as $chunk) {
            MachineReading::query()->insert(array_map(fn (array $reading): array => [
                'machine_key' => $reading['machine_key'],
                'reading_key' => $reading['reading_key'],
                'read_at' => $reading['at'],
                'qty' => $reading['qty'],
                'is_hourly' => $reading['hourly'],
                'is_anchor' => $reading['anchor'],
                'machine_name' => mb_substr($reading['machine_name'], 0, 150),
                'part_no' => mb_substr($reading['part_no'], 0, 100),
                'operator' => $reading['operator'],
                'batch_no' => $batchNo,
                'created_at' => $now,
                'updated_at' => $now,
            ], $chunk));
        }

        $written = $this->usage->write($plan, $appliedBy, "Diupdate import {$batchNo}");
        $changed = $merge['insert'] !== [] || $merge['delete'] !== [] || $written['inserted'] > 0 || $written['updated'] > 0;
        $batch = null;

        if ($changed) {
            $batch = UsageImportBatch::query()->create([
                'batch_no' => $batchNo,
                'seq' => UsageImportBatch::nextSeq(UsageImportBatch::PRODUCTION_REPORT),
                'category' => UsageImportBatch::PRODUCTION_REPORT,
                'file_name' => mb_substr((string) $cached['file_name'], 0, 255),
                'start_date' => $cached['start_date'],
                'created_by' => mb_substr($appliedBy, 0, 100),
            ]);
        }

        ProductionUsageService::purgeOldReadings();

        return [
            ...$written,
            'changed' => $changed,
            'batch_no' => $batch?->batch_no ?? '—',
            'batch_label' => $batch?->label() ?? '—',
            'readings' => count($merge['insert']),
            'unchanged' => count(array_filter($plan['details'], fn (array $item): bool => $item['status'] === 'same')),
            'skipped_held' => count(array_filter($plan['details'], fn (array $item): bool => $item['status'] === 'held')),
            'start_date' => $cached['start_date'],
            'file_name' => $cached['file_name'],
        ];
    }

    /**
     * Baca baris file menjadi angka per jam (hanya mesin + part yang ada di master).
     *
     * @param  list<list<mixed>>  $rows
     * @return array{readings: list<array<string, mixed>>, anchors: list<array<string, mixed>>, errors: list<array<string, mixed>>, skipped: list<array<string, mixed>>, before_start: int, blank_machine: int}
     */
    private static function parse(array $rows, string $startDate): array
    {
        [$headerIndex, $columns] = self::findHeader($rows);
        $data = array_slice($rows, $headerIndex + 1, null, true);

        if (count($data) > self::MAX_ROWS) {
            throw ValidationException::withMessages([
                'usage_file' => 'Maksimal '.number_format(self::MAX_ROWS, 0, ',', '.').' baris per file.',
            ]);
        }

        $toolsByKey = self::toolsByKey();
        $masterMachines = [];

        foreach (array_keys($toolsByKey) as $key) {
            $masterMachines[explode('|', $key)[0]] = true;
        }

        $tomorrow = CarbonImmutable::tomorrow();
        $readings = [];
        $anchors = [];
        $errors = [];
        $outside = [];
        $beforeStart = 0;
        $blankMachine = 0;
        $machineKeys = [];

        foreach ($data as $index => $raw) {
            $machine = self::text($raw[$columns['machine']] ?? null);
            $qtyCell = $raw[$columns['qty']] ?? null;

            if ($machine === null) {
                $blankMachine += self::text(implode('', array_map(strval(...), array_filter($raw, is_scalar(...))))) === null ? 0 : 1;

                continue;
            }

            if (self::text($qtyCell) === null) {
                continue; // mesin stop / dandori / baru mulai
            }

            $machineKeys[$machine] ??= self::masterMachineKey($machine, $masterMachines);
            $machineKey = $machineKeys[$machine];
            $partNo = self::text($raw[$columns['part_no']] ?? null);
            $readingKey = $machineKey.'|'.self::partKey($partNo);
            $inMaster = isset($toolsByKey[$readingKey]);
            [$at, $dateReason] = self::dateTime($raw[$columns['date']] ?? null, $raw[$columns['time']] ?? null);
            [$qty, $qtyReason] = self::quantity($qtyCell);
            $before = $at !== null && $at->toDateString() < $startDate;

            if ($before && $inMaster) {
                $beforeStart++;
            }

            if (! $inMaster && ($before || $at === null || $qty === null)) {
                continue;
            }

            $reasons = array_filter([
                'Date / Time' => $dateReason ?? ($at->greaterThanOrEqualTo($tomorrow) ? 'tidak boleh tanggal yang akan datang' : null),
                "Q'ty (Pcs)" => $qtyReason,
            ]);

            if ($reasons !== []) {
                if ($inMaster && ! $before) {
                    $errors[] = [
                        'row' => $index + 1,
                        'machine_name' => $machine,
                        'part_no' => $partNo,
                        'reasons' => array_map(fn (string $label, string $reason): string => "{$label}: {$reason}", array_keys($reasons), $reasons),
                    ];
                }

                continue;
            }

            $operator = self::text($raw[$columns['operator']] ?? null);
            $reading = [
                'reading_key' => $readingKey,
                'machine_key' => $machineKey,
                'machine_name' => $machine,
                'part_no' => $partNo ?? '(kosong)',
                'at' => $at->format('Y-m-d H:i:s'),
                'qty' => $qty,
                'hourly' => preg_match(self::HOURLY_MACHINES, $machine) === 1,
                'anchor' => $before,
                'operator' => $operator === null ? null : mb_substr($operator, 0, self::PIC_MAX),
                'batch_no' => null,
            ];

            if (! $inMaster) {
                $outside[$machine.'|'.$partNo][] = $reading;
            } elseif (! $before) {
                $readings[] = $reading;
            } elseif (! isset($anchors[$readingKey]) || [$reading['at'], $qty] > [$anchors[$readingKey]['at'], $anchors[$readingKey]['qty']]) {
                $anchors[$readingKey] = $reading;
            }
        }

        // Patokan hanya perlu untuk mesin + part yang punya angka sejak mulai tanggal.
        $anchors = array_intersect_key($anchors, array_flip(array_column($readings, 'reading_key')));

        return [
            'readings' => $readings,
            'anchors' => array_values($anchors),
            'errors' => $errors,
            'skipped' => array_values(array_map(fn (array $list): array => [
                'machine_name' => $list[0]['machine_name'],
                'part_no' => $list[0]['part_no'],
                'reason' => isset($masterMachines[$list[0]['machine_key']]) ? 'Part No. tidak ada di master untuk mesin ini' : 'Mesin tidak ada di master',
                'rows' => count($list),
                'qty' => array_sum(array_column(ProductionCycle::increments($list), 'inc')),
            ], $outside)),
            'before_start' => $beforeStart,
            'blank_machine' => $blankMachine,
        ];
    }

    /**
     * Gabungkan angka file dengan angka yang sudah tersimpan. Per mesin, angka tersimpan pada rentang
     * jam file diganti isi file; angka yang sama persis dibiarkan. Mesin + part yang sudah tidak ada
     * di master tidak disentuh (riwayat lama tetap).
     *
     * @param  list<array<string, mixed>>  $readings
     * @param  list<array<string, mixed>>  $anchors
     * @return array{keys: array<string, array{readings: list<array<string, mixed>>, days: array<string, true>}>, insert: list<array<string, mixed>>, delete: list<int>}
     */
    private static function merge(array $readings, array $anchors, ?string $batchNo = null): array
    {
        $spans = [];

        foreach ($readings as $reading) {
            $span = $spans[$reading['machine_key']] ?? [$reading['at'], $reading['at']];
            $spans[$reading['machine_key']] = [min($span[0], $reading['at']), max($span[1], $reading['at'])];
        }

        $toolsByKey = self::toolsByKey();
        $stored = MachineReading::query()->whereIn('machine_key', array_map(strval(...), array_keys($spans)))
            ->orderBy('read_at')->orderBy('qty')->get()
            ->map->toReading()
            ->filter(fn (array $reading): bool => isset($toolsByKey[$reading['reading_key']]));

        $fingerprint = fn (array $reading): string => $reading['reading_key'].'|'.$reading['at'].'|'.$reading['qty'];
        $pool = [];
        $merged = [];
        $removed = [];

        foreach ($stored as $reading) {
            [$from, $to] = $spans[$reading['machine_key']];

            if ($reading['at'] >= $from && $reading['at'] <= $to) {
                $reading['anchor'] ? $removed[$reading['id']] = $reading : $pool[$fingerprint($reading)][] = $reading;
            } else {
                $merged[$reading['reading_key']][] = $reading;
            }
        }

        $insert = [];

        foreach ($readings as $reading) {
            $print = $fingerprint($reading);
            $match = isset($pool[$print]) ? array_pop($pool[$print]) : null;

            if ($match === null) {
                $reading['batch_no'] = $batchNo;
                $insert[] = $reading;
            }

            $merged[$reading['reading_key']][] = $match ?? $reading;
        }

        foreach ($pool as $left) {
            foreach ($left as $reading) {
                $removed[$reading['id']] = $reading;
            }
        }

        // Patokan dari file hanya dipakai bila belum ada angka tersimpan yang lebih dekat ke mulai tanggal.
        foreach ($anchors as $anchor) {
            $first = $spans[$anchor['machine_key']][0];
            $closer = array_filter(
                $merged[$anchor['reading_key']] ?? [],
                fn (array $reading): bool => $reading['at'] >= $anchor['at'] && $reading['at'] < $first,
            );

            if ($closer === []) {
                $anchor['batch_no'] = $batchNo;
                $insert[] = $anchor;
                $merged[$anchor['reading_key']][] = $anchor;
            }
        }

        $touched = [];

        foreach ([...$readings, ...array_values($removed)] as $reading) {
            $touched[$reading['reading_key']][] = $reading;
        }

        $keys = [];

        foreach ($touched as $key => $changed) {
            $keys[$key] = [
                'readings' => $merged[$key] ?? [],
                'days' => ProductionUsageService::affectedDays($changed, $merged[$key] ?? []),
                'machine_name' => $changed[0]['machine_name'],
                'part_no' => $changed[0]['part_no'],
            ];
        }

        return ['keys' => $keys, 'insert' => $insert, 'delete' => array_keys($removed)];
    }

    /** @return list<array{key: string, machine_name: string, part_no: string, tool_ids: list<int>, days: array<string, true>, readings: list<array<string, mixed>>}> */
    private static function scopes(array $merge): array
    {
        $toolsByKey = self::toolsByKey();
        $scopes = [];

        foreach ($merge['keys'] as $key => $item) {
            $scopes[] = [...$item, 'key' => $key, 'tool_ids' => $toolsByKey[$key] ?? []];
        }

        return $scopes;
    }

    /**
     * Baris review: satu per mesin + part, cycle, dan hari.
     *
     * @return list<array<string, mixed>>
     */
    private static function reviewRows(array $scopes, array $details): array
    {
        $byRow = [];

        foreach ($details as $detail) {
            $byRow[$detail['key'].'|'.$detail['row_key']][$detail['tool_id']][] = $detail;
        }

        $rows = [];

        foreach ($scopes as $scope) {
            foreach (ProductionCycle::segments(ProductionCycle::increments($scope['readings']), $scope['days']) as $segment) {
                $includeKey = $scope['key'].'|'.$segment['row_key'];
                $tools = $byRow[$includeKey] ?? [];
                $items = array_merge([], ...array_values($tools));
                $statuses = array_unique(array_column($items, 'status'));
                $old = array_filter(array_column($items, 'old_qty'), fn (?int $qty): bool => $qty !== null);
                $held = [];

                foreach ($items as $item) {
                    if ($item['status'] === 'held') {
                        $held[$item['tool_id']] = [
                            'until' => CarbonImmutable::parse($item['held_until'])->format('d/m/Y H:i'),
                            'to' => $item['to'],
                            'qty' => ($held[$item['tool_id']]['qty'] ?? 0) + $item['qty'],
                        ];
                    }
                }

                $rows[] = [
                    'include_key' => $includeKey,
                    'machine_name' => $scope['machine_name'],
                    'part_no' => $scope['part_no'],
                    'date' => $segment['date'],
                    'from' => $segment['from'],
                    'date_display' => CarbonImmutable::parse($segment['date'])->format('d/m/Y'),
                    'time_display' => $segment['from'] === $segment['to']
                        ? substr($segment['to'], 11, 5)
                        : substr($segment['from'], 11, 5).'–'.substr($segment['to'], 11, 5),
                    'readings' => $segment['readings'],
                    'qty' => $segment['qty'],
                    'pic_name' => $segment['operator'],
                    'tools_count' => count($scope['tool_ids']),
                    'recorded_tools' => count($tools),
                    // Hanya sebagian Q'ty yang dihitung: tool diganti / diaktifkan di tengah baris ini.
                    'partial_tools' => count(array_filter($tools, fn (array $list): bool => array_sum(array_column($list, 'qty')) < $segment['qty'])),
                    'locked_tools' => count(array_filter($tools, fn (array $list): bool => in_array('locked', array_column($list, 'status'), true))),
                    'held_tools' => $held,
                    'writes' => count(array_filter($items, fn (array $item): bool => in_array($item['status'], ['new', 'changed'], true))),
                    'old_qty' => $old === [] ? null : max($old),
                    'status' => match (true) {
                        $items === [] => 'inactive',
                        in_array('changed', $statuses, true) => 'changed',
                        in_array('new', $statuses, true) => 'new',
                        in_array('held', $statuses, true) => 'held',
                        in_array('same', $statuses, true) => 'same',
                        default => 'locked',
                    },
                ];
            }
        }

        usort($rows, fn (array $a, array $b): int => [$a['machine_name'], $a['from'], $a['part_no']] <=> [$b['machine_name'], $b['from'], $b['part_no']]);

        return array_map(fn (array $row, int $i): array => ['row' => $i + 1, ...$row], $rows, array_keys($rows));
    }

    /** @return list<string> "tool|key|row_key" yang ditahan */
    private static function heldKeys(array $plan): array
    {
        return array_values(array_map(
            fn (array $item): string => $item['tool_id'].'|'.$item['key'].'|'.$item['row_key'],
            array_filter($plan['details'], fn (array $item): bool => $item['status'] === 'held'),
        ));
    }

    /** Awal siklus sebagai "Y-m-d H:i:s" untuk perbandingan di browser (RESET tanpa jam → awal hari). */
    private static function cycleStartAt(?array $cycle): ?string
    {
        return $cycle === null ? null : ($cycle['at'] ?? $cycle['date'].' 00:00:00');
    }

    private static function cycleStartDisplay(?array $cycle): ?string
    {
        if ($cycle === null) {
            return null;
        }

        return $cycle['at'] !== null
            ? CarbonImmutable::parse($cycle['at'])->format('d/m/Y H:i')
            : CarbonImmutable::parse($cycle['date'])->format('d/m/Y');
    }

    /**
     * Pemakaian lain sejak mulai tanggal untuk tool di file yang tidak ikut diganti: input manual,
     * import lama (Machine Result), atau Production Report dari nama mesin / part sebelum master diubah.
     *
     * @param  list<int>  $toolIds
     * @return array{rows: int, tools: int, total_qty: int}|null
     */
    private static function otherInputs(string $startDate, array $scopes, array $toolIds): ?array
    {
        if ($toolIds === []) {
            return null;
        }

        $query = ToolUsageLog::query()->active()
            ->where('type', UsageType::Usage->value)
            ->where(fn ($other) => $other
                ->where('source', '<>', UsageSource::ProductionReport->value)
                ->orWhereNotIn('reading_key', array_column($scopes, 'key')))
            ->whereIn('tool_id', $toolIds)
            ->where('usage_date', '>=', $startDate);

        $rows = (clone $query)->count();

        return $rows === 0 ? null : [
            'rows' => $rows,
            'tools' => (clone $query)->distinct()->count('tool_id'),
            'total_qty' => (int) (clone $query)->sum('qty'),
        ];
    }

    /**
     * Cari baris judul (posisinya bisa bergeser) & indeks kolom yang dibaca.
     *
     * @param  list<list<mixed>>  $rows
     * @return array{0: int, 1: array<string, int>}
     */
    private static function findHeader(array $rows): array
    {
        foreach (array_slice($rows, 0, self::HEADER_SCAN_ROWS, true) as $index => $row) {
            $headings = [];

            foreach ($row as $col => $value) {
                $key = self::headingKey($value);

                if ($key !== '' && ! isset($headings[$key])) {
                    $headings[$key] = $col;
                }
            }

            $columns = array_filter(
                array_map(fn (string $heading): ?int => $headings[$heading] ?? null, self::COLUMNS),
                fn (?int $col): bool => $col !== null,
            );

            if (count($columns) === count(self::COLUMNS)) {
                return [$index, $columns];
            }
        }

        throw ValidationException::withMessages([
            'usage_file' => 'Format tidak sesuai. Upload export "Production Report" apa adanya (kolom wajib: '.self::REQUIRED_LABELS.').',
        ]);
    }

    private static function headingKey(mixed $value): string
    {
        return preg_replace('/[^a-z0-9]/', '', mb_strtolower((string) $value));
    }

    /**
     * Machine Name tanpa peduli urutan & tanda baca: "CBP-136 (BF-01)" = "BF-01 CBP-136".
     */
    public static function machineKey(?string $name): string
    {
        $tokens = preg_split('/[^A-Z0-9]+/', mb_strtoupper((string) $name), -1, PREG_SPLIT_NO_EMPTY);
        sort($tokens, SORT_STRING);

        return implode(' ', $tokens);
    }

    /** Kunci mesin di master: nama persis dulu, lalu alias. */
    private static function masterMachineKey(string $machine, array $masterMachines): string
    {
        $key = self::machineKey($machine);

        if (isset($masterMachines[$key])) {
            return $key;
        }

        foreach (self::MACHINE_ALIASES as $report => $master) {
            if (self::machineKey($report) === $key) {
                return self::machineKey($master);
            }
        }

        return $key;
    }

    public static function readingKey(?string $machineName, ?string $partNo): string
    {
        return self::machineKey($machineName).'|'.self::partKey($partNo);
    }

    /**
     * Tool di master per mesin + part.
     *
     * @return array<string, list<int>>
     */
    public static function toolsByKey(): array
    {
        $result = [];

        foreach (ToolsInventory::query()->orderBy('id')->toBase()->get(['id', 'machine_name', 'part_no']) as $tool) {
            if (self::text($tool->part_no) !== null) {
                $result[self::readingKey($tool->machine_name, $tool->part_no)][] = (int) $tool->id;
            }
        }

        return $result;
    }

    private static function partKey(?string $partNo): string
    {
        return preg_replace('/\s+/u', '', mb_strtoupper(trim((string) $partNo)));
    }

    private function batchNo(): string
    {
        $base = 'PLT-'.now()->format('Ymd-His');
        $batchNo = $base;
        $suffix = 2;

        while (ToolUsageLog::query()->where('batch_no', $batchNo)->exists()) {
            $batchNo = $base.'-'.$suffix++;
        }

        return $batchNo;
    }

    /**
     * Date "04/Dec/2026" + Time "07:00" (teks), atau sel tanggal / jam Excel (angka serial).
     *
     * @return array{0: ?CarbonImmutable, 1: ?string}
     */
    private static function dateTime(mixed $date, mixed $time): array
    {
        $day = self::day($date);

        if ($day === null) {
            return [null, self::text($date) === null ? 'tanggal kosong' : 'format tanggal tidak dikenali (contoh: 04/Dec/2026)'];
        }

        if (is_int($time) || is_float($time) || (is_string($time) && is_numeric(trim($time)))) {
            $minutes = (int) round(fmod((float) $time, 1) * 1440);
        } elseif (preg_match('/^(\d{1,2}):(\d{2})(:\d{2})?$/', (string) self::text($time), $part) === 1 && $part[1] < 24 && $part[2] < 60) {
            $minutes = $part[1] * 60 + (int) $part[2];
        } else {
            return [null, self::text($time) === null ? 'jam kosong' : 'format jam tidak dikenali (contoh: 07:00)'];
        }

        return [$day->addMinutes($minutes), null];
    }

    private static function day(mixed $value): ?CarbonImmutable
    {
        if (is_int($value) || is_float($value) || (is_string($value) && is_numeric(trim($value)))) {
            try {
                return $value < 1 || $value > 2958465 ? null : CarbonImmutable::instance(ExcelDate::excelToDateTimeObject(floor((float) $value)));
            } catch (Throwable) {
                return null;
            }
        }

        // Excel berbahasa Indonesia menulis ulang nama bulan (Mei, Agu, Okt, Des).
        $text = str_ireplace(['Mei', 'Agu', 'Okt', 'Des'], ['May', 'Aug', 'Oct', 'Dec'], str_ireplace('Aug', 'Agu', (string) self::text($value)));

        foreach (['d/M/Y', 'd-M-Y', 'd/m/Y', 'Y-m-d'] as $format) {
            try {
                $day = CarbonImmutable::createFromFormat('!'.$format, $text);
            } catch (Throwable) {
                continue;
            }

            // Bandingkan balik agar tanggal tidak valid (31/02) tidak "meluber" ke bulan berikutnya.
            if ($day instanceof CarbonImmutable && strcasecmp($day->format($format), $text) === 0) {
                return $day;
            }
        }

        return null;
    }

    /**
     * Bilangan bulat ≥ 0. Teks "22.400" / "22,400" dibaca sebagai 22400 (pemisah ribuan).
     *
     * @return array{0: ?int, 1: ?string}
     */
    private static function quantity(mixed $value): array
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return [null, 'kosong'];
        }

        if (is_string($value)) {
            $clean = str_replace([' ', "\u{00A0}"], '', trim($value));

            if (preg_match('/^\d{1,3}([.,]\d{3})+$/', $clean) === 1) {
                $clean = str_replace(['.', ','], '', $clean);
            }

            $value = $clean;
        }

        if (! is_numeric($value)) {
            return [null, 'bukan angka'];
        }

        $number = (float) $value;

        if (floor($number) != $number) {
            return [null, 'harus bilangan bulat'];
        }

        if ($number < 0) {
            return [null, 'tidak boleh minus'];
        }

        if ($number > StoreToolUsageRequest::MAX_QTY) {
            return [null, 'terlalu besar (maks. '.number_format(StoreToolUsageRequest::MAX_QTY, 0, ',', '.').')'];
        }

        return [(int) $number, null];
    }

    private static function text(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }
}
