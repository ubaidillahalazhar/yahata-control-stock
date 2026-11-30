<?php

namespace App\Services;

use App\Enums\UsageSource;
use App\Enums\UsageType;
use App\Models\ToolsInventory;
use App\Models\ToolStation;
use App\Models\ToolUsageLog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Pemakaian life time per tool (input harian dengan tanggal acak).
 *
 * - `tool_usage_logs` adalah sumber kebenaran (1 baris = 1 input, tidak pernah diedit).
 * - `tools_inventory.life_used` hanya cache: dihitung ulang dari log setiap kali ada
 *   input / pembatalan / reset, di dalam transaksi + row lock yang sama.
 * - Life baru DILACAK setelah tool diganti lewat form (RESET aktif pertama) atau diaktifkan manual
 *   oleh admin. Tanpa RESET aktif → "Belum dilacak": life_used 0, tanpa persen & tanpa ORDER
 *   (pemakaiannya tetap tersimpan sebagai riwayat & Actual).
 * - Life terpakai = total USAGE aktif SETELAH RESET aktif terakhir. Bila keduanya punya jam
 *   (usage_at), dibandingkan per jam; selain itu per tanggal (tanggal sama → input yang lebih baru).
 *   ADJUST (koreksi count siklus lama dari laporan kerusakan) tidak pernah menambah life,
 *   tetapi tetap masuk Actual bulanan.
 *
 * Batas warna & status bersifat tetap (bukan pengaturan client):
 *   hijau < 50% · kuning 50–79% · merah ≥ 80% (= Status Life ORDER).
 */
final class ToolLifeService
{
    public const YELLOW_FROM_PERCENT = 50;

    public const RED_FROM_PERCENT = 80;

    public const STATUS_ORDER = 'ORDER';

    public const STATUS_SECURE = 'SECURE';

    public const LEVEL_GREEN = 'green';

    public const LEVEL_YELLOW = 'yellow';

    public const LEVEL_RED = 'red';

    /** Tool belum dilacak (belum pernah diganti lewat form / diaktifkan). */
    public const LEVEL_NONE = 'none';

    public const STATUS_UNTRACKED = 'UNTRACKED';

    public function __construct(private readonly StockMutationService $stock) {}

    /**
     * Ringkasan life time untuk UI. Persentase dibulatkan ke bawah (1 desimal) agar
     * angka yang tampil selalu konsisten dengan warnanya (79,9% tetap kuning).
     *
     * @return array{life_tracked: bool, life_used: int, life_remaining: int, life_over: int, life_usage_percent: float, life_level: string, life_status: string}
     */
    public static function summary(int $lifeTime, int $lifeUsed, bool $tracked = true): array
    {
        $lifeUsed = max(0, $lifeUsed);

        if (! $tracked) {
            return [
                'life_tracked' => false,
                'life_used' => 0,
                'life_remaining' => 0,
                'life_over' => 0,
                'life_usage_percent' => 0.0,
                'life_level' => self::LEVEL_NONE,
                'life_status' => self::STATUS_UNTRACKED,
            ];
        }

        if ($lifeTime <= 0) {
            return [
                'life_tracked' => true,
                'life_used' => $lifeUsed,
                'life_remaining' => 0,
                'life_over' => 0,
                'life_usage_percent' => 0.0,
                'life_level' => self::LEVEL_GREEN,
                'life_status' => self::STATUS_SECURE,
            ];
        }

        // Perbandingan integer murni (tanpa pembulatan float) untuk batas warna.
        $level = match (true) {
            $lifeUsed * 100 >= self::RED_FROM_PERCENT * $lifeTime => self::LEVEL_RED,
            $lifeUsed * 100 >= self::YELLOW_FROM_PERCENT * $lifeTime => self::LEVEL_YELLOW,
            default => self::LEVEL_GREEN,
        };

        return [
            'life_tracked' => true,
            'life_used' => $lifeUsed,
            'life_remaining' => max(0, $lifeTime - $lifeUsed),
            'life_over' => max(0, $lifeUsed - $lifeTime),
            'life_usage_percent' => (float) (intdiv($lifeUsed * 1000, $lifeTime) / 10),
            'life_level' => $level,
            'life_status' => $level === self::LEVEL_RED ? self::STATUS_ORDER : self::STATUS_SECURE,
        ];
    }

    public function recordUsage(
        int $toolId,
        string $usageDate,
        int $qty,
        string $picName,
        ?string $notes = null,
        ?string $batchNo = null,
        UsageSource $source = UsageSource::Manual,
    ): ToolUsageLog {
        return $this->write($toolId, UsageType::Usage, $usageDate, $qty, $picName, $notes, $batchNo, $source);
    }

    /**
     * Koreksi count untuk siklus tool yang sudah ditutup laporan kerusakan.
     * Masuk Actual bulanan, tetapi tidak menambah life tool yang sedang berjalan (recalculate() hanya USAGE).
     */
    public function adjust(int $toolId, string $usageDate, int $qty, string $picName, ?string $notes, int $damageReportId): ToolUsageLog
    {
        return $this->write($toolId, UsageType::Adjust, $usageDate, $qty, $picName, $notes, null, UsageSource::Damage, $damageReportId);
    }

    /**
     * Import Machine Result — satu transaksi, semua atau tidak sama sekali.
     *
     * Kunci update: tool (= mesin + part) + usage_at (tanggal + jam baris End). Bila kunci itu sudah
     * pernah diimport dengan jumlah berbeda, baris lama DIBATALKAN (bukan dihapus) lalu diganti;
     * bila jumlahnya sama, tidak ada yang ditulis. Upload ulang tidak pernah terhitung dobel.
     * Tool dikunci berurutan berdasarkan ID agar tidak deadlock dengan input lain.
     *
     * @param  list<array{tool_id: int, usage_date: string, usage_at: string, qty: int, pic_name: string, notes: ?string}>  $entries
     * @return array{batch_no: string, inserted: int, updated: int, unchanged: int, tools: int, total_qty: int}
     */
    public function importMachineResult(array $entries, string $batchNo, string $cancelledBy): array
    {
        return DB::transaction(function () use ($entries, $batchNo, $cancelledBy): array {
            $toolIds = array_values(array_unique(array_map(fn (array $row): int => (int) $row['tool_id'], $entries)));
            sort($toolIds);

            $tools = ToolsInventory::query()->whereIn('id', $toolIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            if (count($tools) !== count($toolIds)) {
                throw ValidationException::withMessages([
                    'usage_import' => 'Sebagian tool sudah tidak ada di master sejak preview dibuat. Upload ulang file.',
                ]);
            }

            $groups = [];

            foreach ($entries as $entry) {
                $groups[self::usageKey((int) $entry['tool_id'], $entry['usage_at'])][] = $entry;
            }

            $existing = self::existingMachineResult($toolIds, array_column($entries, 'usage_at'));
            $cancelIds = [];
            $write = [];
            $unchanged = 0;

            foreach ($groups as $key => $rows) {
                $old = $existing[$key] ?? null;

                if ($old !== null && $old['qty'] === array_sum(array_column($rows, 'qty'))) {
                    $unchanged += count($rows);

                    continue;
                }

                array_push($cancelIds, ...($old['ids'] ?? []));
                array_push($write, ...$rows);
            }

            foreach (array_chunk($cancelIds, 500) as $chunk) {
                ToolUsageLog::query()->whereIn('id', $chunk)->update([
                    'cancelled_at' => now(),
                    'cancelled_by' => self::clean($cancelledBy),
                    'cancel_reason' => "Diupdate import {$batchNo}",
                    'updated_at' => now(),
                ]);
            }

            $byTool = [];

            foreach ($write as $entry) {
                $byTool[(int) $entry['tool_id']][] = $entry;
            }

            $now = now();
            $userId = auth()->id();
            $insert = [];
            // Format tanggal sama persis dengan simpanan Eloquent (recalculate() membandingkan nilai mentah).
            $model = new ToolUsageLog;

            foreach ($byTool as $toolId => $rows) {
                // life_used_before/after per baris = simulasi berurutan waktu (snapshot, bukan sumber kebenaran).
                // Multi-station: tiap station aktif bertambah sendiri; snapshot = station terburuk.
                usort($rows, fn (array $a, array $b): int => strcmp($a['usage_at'], $b['usage_at']));
                $this->recalculate($tools[$toolId]);
                $cycles = $this->stationCycles($toolId);
                $stationLife = array_map(fn (array $cycle): int => $cycle['life_used'], $cycles);

                foreach ($rows as $row) {
                    $before = $stationLife === [] ? 0 : max($stationLife);

                    foreach ($cycles as $key => $cycle) {
                        if (self::countsInCycle($cycle, $row['usage_date'], $row['usage_at'])) {
                            $stationLife[$key] += (int) $row['qty'];
                        }
                    }

                    $running = $stationLife === [] ? 0 : max($stationLife);

                    $insert[] = [
                        'tool_id' => $toolId,
                        'type' => UsageType::Usage->value,
                        'source' => UsageSource::MachineResult->value,
                        'usage_date' => $model->fromDateTime(Carbon::parse($row['usage_date'])->startOfDay()),
                        'usage_at' => $model->fromDateTime(Carbon::parse($row['usage_at'])),
                        'qty' => (int) $row['qty'],
                        'life_used_before' => $before,
                        'life_used_after' => $running,
                        'pic_name' => self::clean($row['pic_name']),
                        'notes' => self::clean($row['notes'] ?? null),
                        'batch_no' => $batchNo,
                        'user_id' => $userId,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
            }

            foreach (array_chunk($insert, 500) as $chunk) {
                ToolUsageLog::query()->insert($chunk);
            }

            foreach ($tools as $tool) {
                $tool->forceFill(['life_used' => $this->recalculate($tool)])->save();
            }

            return [
                'batch_no' => $batchNo,
                'inserted' => count($insert),
                'updated' => count($cancelIds),
                'unchanged' => $unchanged,
                'tools' => count($byTool),
                'total_qty' => array_sum(array_column($insert, 'qty')),
            ];
        }, StockMutationService::TRANSACTION_ATTEMPTS);
    }

    /**
     * Baris Machine Result aktif per kunci tool + usage_at (untuk update & preview).
     *
     * @param  list<int>  $toolIds
     * @param  list<string>  $usageAts  "Y-m-d H:i:s"
     * @return array<string, array{ids: list<int>, qty: int, usage_date: string}>
     */
    public static function existingMachineResult(array $toolIds, array $usageAts): array
    {
        if ($toolIds === [] || $usageAts === []) {
            return [];
        }

        $wanted = array_flip($usageAts);
        $result = [];

        ToolUsageLog::query()->active()
            ->where('source', UsageSource::MachineResult->value)
            ->whereIn('tool_id', $toolIds)
            ->where('usage_at', '>=', min($usageAts))
            ->where('usage_at', '<=', max($usageAts))
            ->select(['id', 'tool_id', 'usage_date', 'usage_at', 'qty'])
            ->lazyById(1000)
            ->each(function (ToolUsageLog $log) use (&$result, $wanted): void {
                $at = $log->usage_at?->format('Y-m-d H:i:s');

                if ($at === null || ! isset($wanted[$at])) {
                    return;
                }

                $key = self::usageKey($log->tool_id, $at);
                $result[$key] ??= ['ids' => [], 'qty' => 0, 'usage_date' => $log->usage_date->toDateString()];
                $result[$key]['ids'][] = $log->id;
                $result[$key]['qty'] += (int) $log->qty;
            });

        return $result;
    }

    public static function usageKey(int $toolId, string $usageAt): string
    {
        return $toolId.'|'.$usageAt;
    }

    /**
     * Simulasi import Machine Result (preview, tidak menulis DB):
     * setelah = sekarang − baris lama yang akan diganti + baris baru. Hanya baris SETELAH awal
     * siklus (Ganti Tool terakhir) yang dihitung; tool belum dilacak tidak bertambah life.
     *
     * @param  array<int, list<array{usage_date: string, usage_at: string, qty: int}>>  $newRowsByTool  keyed by tool_id
     * @param  array<string, array{ids: list<int>, qty: int, usage_date: string}>  $existing  dari existingMachineResult()
     *                                                                                        Multi-station: dihitung per station aktif; hasil tool = station terburuk.
     * @return array<int, array{life_used_before: int, life_used_after: int, tracked: bool, cycle_start: ?array<string, mixed>, cycles: list<array<string, mixed>>}>
     */
    public function projectMachineResult(array $newRowsByTool, array $existing): array
    {
        $result = [];

        foreach (ToolsInventory::query()->whereIn('id', array_keys($newRowsByTool))->get(['id', 'life_used']) as $tool) {
            $cycles = $this->stationCycles($tool->id);
            $after = [];

            foreach ($cycles as $s => $cycle) {
                $after[$s] = $cycle['life_used'];
                $replaced = [];

                foreach ($newRowsByTool[$tool->id] as $row) {
                    $key = self::usageKey($tool->id, $row['usage_at']);

                    if (isset($existing[$key]) && ! isset($replaced[$key])) {
                        $replaced[$key] = true;
                        $after[$s] -= self::countsInCycle($cycle, $existing[$key]['usage_date'], $row['usage_at']) ? $existing[$key]['qty'] : 0;
                    }

                    $after[$s] += self::countsInCycle($cycle, $row['usage_date'], $row['usage_at']) ? (int) $row['qty'] : 0;
                }
            }

            $worst = $after === [] ? null : array_search(max($after), $after, true);

            $result[$tool->id] = [
                'life_used_before' => (int) $tool->life_used,
                'life_used_after' => $worst === null ? 0 : $after[$worst],
                'tracked' => $cycles !== [],
                // Awal siklus station terburuk (untuk tampilan "dilacak sejak").
                'cycle_start' => $worst === null ? null : $cycles[$worst],
                'cycles' => array_values($cycles),
            ];
        }

        return $result;
    }

    /**
     * Siklus berjalan setiap station yang SUDAH dilacak (RESET aktif terakhir station itu),
     * beserta life terpakainya (cache). Station belum dilacak tidak ada di hasil.
     *
     * @return array<int, array{date: string, at: ?string, id: int, station_id: int, code: string, life_used: int}> keyed by station_id
     */
    public function stationCycles(int $toolId): array
    {
        $stations = ToolStation::query()->where('tool_id', $toolId)->orderBy('position')->orderBy('id')->get()->keyBy('id');
        $cycles = [];

        foreach (self::lastResetsByStation($toolId, $stations->keys()->all()) as $stationId => $reset) {
            $cycles[$stationId] = [
                'date' => $reset->usage_date->toDateString(),
                'at' => $reset->usage_at?->format('Y-m-d H:i:s'),
                'id' => $reset->id,
                'station_id' => $stationId,
                'code' => $stations[$stationId]->code,
                'life_used' => (int) $stations[$stationId]->life_used,
            ];
        }

        return $cycles;
    }

    /** Pemakaian ini menambah life minimal satu station (siklus) yang sedang berjalan. */
    public static function countsInAnyCycle(array $cycles, string $usageDate, ?string $usageAt): bool
    {
        foreach ($cycles as $cycle) {
            if (self::countsInCycle($cycle, $usageDate, $usageAt)) {
                return true;
            }
        }

        return false;
    }

    /**
     * RESET aktif terakhir per station. RESET lama tanpa station (sebelum multi-station) berlaku
     * untuk semua station tool itu.
     *
     * @param  list<int>  $stationIds
     * @return array<int, ToolUsageLog> keyed by station_id
     */
    private static function lastResetsByStation(int $toolId, array $stationIds): array
    {
        $last = [];

        ToolUsageLog::query()->active()
            ->where('tool_id', $toolId)
            ->where('type', UsageType::Reset->value)
            ->orderBy('usage_date')->orderBy('id')
            ->get()
            ->each(function (ToolUsageLog $reset) use (&$last, $stationIds): void {
                foreach ($reset->station_id === null ? $stationIds : [$reset->station_id] as $stationId) {
                    $last[$stationId] = $reset;
                }
            });

        return array_intersect_key($last, array_flip($stationIds));
    }

    /**
     * Awal pelacakan life = aktivasi PERTAMA (RESET aktif paling awal) per tool. Pemakaian hanya
     * dicatat setelah titik ini; tool tanpa RESET aktif (belum dilacak) tidak ada di hasil.
     *
     * @param  list<int>  $toolIds
     * @return array<int, array{date: string, at: ?string, id: int}>
     */
    public static function trackingStarts(array $toolIds): array
    {
        $starts = [];

        foreach (array_chunk(array_values(array_unique($toolIds)), 500) as $chunk) {
            ToolUsageLog::query()->active()
                ->whereIn('tool_id', $chunk)
                ->where('type', UsageType::Reset->value)
                ->orderBy('usage_date')->orderBy('id')
                ->get(['id', 'tool_id', 'usage_date', 'usage_at'])
                ->each(function (ToolUsageLog $reset) use (&$starts): void {
                    $starts[$reset->tool_id] ??= [
                        'date' => $reset->usage_date->toDateString(),
                        'at' => $reset->usage_at?->format('Y-m-d H:i:s'),
                        'id' => $reset->id,
                    ];
                });
        }

        return $starts;
    }

    /**
     * Input pemakaian manual hanya untuk tool yang life-nya sudah aktif, dan tidak sebelum tanggal aktivasi.
     *
     * @throws ValidationException
     */
    public static function assertCanRecord(int $toolId, string $usageDate, string $field = 'tool_id'): void
    {
        $start = self::trackingStarts([$toolId])[$toolId] ?? null;

        if ($start === null) {
            throw ValidationException::withMessages([
                $field => 'Life tool ini belum aktif, jadi pemakaiannya belum dicatat. Aktifkan dulu lewat form kerusakan (Ganti Baru).',
            ]);
        }

        if ($usageDate < $start['date']) {
            throw ValidationException::withMessages([
                'usage_date' => sprintf(
                    'Life tool ini baru aktif sejak %s. Pemakaian sebelum tanggal itu tidak dicatat.',
                    Carbon::parse($start['date'])->format('d/m/Y'),
                ),
            ]);
        }
    }

    /**
     * Apakah pemakaian ini menambah life siklus sekarang (aturan yang sama dengan recalculate()).
     * Baris tanpa id (preview) dianggap lebih baru dari RESET bertanggal sama.
     *
     * @param  array{date: string, at: ?string, id: int}|null  $cycle
     */
    public static function countsInCycle(?array $cycle, string $usageDate, ?string $usageAt, ?int $logId = null): bool
    {
        if ($cycle === null) {
            return false; // belum dilacak
        }

        if ($cycle['at'] !== null && $usageAt !== null) {
            return $usageAt > $cycle['at'];
        }

        return $usageDate > $cycle['date'] || ($usageDate === $cycle['date'] && ($logId === null || $logId > $cycle['id']));
    }

    /**
     * Batalkan seluruh input aktif dari satu batch import Excel. Baris tetap tercatat (dicoret).
     *
     * @return int jumlah baris yang dibatalkan
     */
    public function cancelBatch(string $batchNo, string $picName, ?string $reason = null): int
    {
        return DB::transaction(function () use ($batchNo, $picName, $reason): int {
            $toolIds = ToolUsageLog::query()->active()->where('batch_no', $batchNo)
                ->distinct()->orderBy('tool_id')->pluck('tool_id')->all();

            if ($toolIds === []) {
                throw ValidationException::withMessages(['usage' => "Batch {$batchNo} tidak punya input aktif (sudah dibatalkan / tidak ada)."]);
            }

            $tools = ToolsInventory::query()->whereIn('id', $toolIds)->orderBy('id')->lockForUpdate()->get();

            $cancelled = ToolUsageLog::query()->active()->where('batch_no', $batchNo)->update([
                'cancelled_at' => now(),
                'cancelled_by' => self::clean($picName),
                'cancel_reason' => self::clean($reason) ?? "Batal batch {$batchNo}",
                'updated_at' => now(),
            ]);

            foreach ($tools as $tool) {
                $tool->forceFill(['life_used' => $this->recalculate($tool)])->save();
            }

            return $cancelled;
        }, StockMutationService::TRANSACTION_ATTEMPTS);
    }

    /**
     * Tool diganti baru / diaktifkan: life mulai 0 pada waktu ini (siklus baru).
     * Tool yang belum dilacak menjadi dilacak. Stok tidak diubah di sini.
     *
     * Multi-station: satu baris RESET per station yang diganti (qty = life station itu saat diganti).
     *
     * @param  ?string  $usageAt  "Y-m-d H:i:s" jam penggantian; null = hanya tanggal diketahui
     * @param  ?list<int>  $stationIds  station yang diganti; null = semua station tool itu
     * @return ToolUsageLog RESET pertama (station paling awal)
     */
    public function reset(int $toolId, string $usageDate, string $picName, ?string $notes = null, ?int $damageReportId = null, ?string $usageAt = null, ?array $stationIds = null): ToolUsageLog
    {
        $source = $damageReportId !== null ? UsageSource::Damage : UsageSource::Manual;

        return DB::transaction(function () use ($toolId, $usageDate, $picName, $notes, $damageReportId, $usageAt, $stationIds, $source): ToolUsageLog {
            $tool = $this->stock->lockTool($toolId);
            ToolStationService::ensure($tool);
            $this->recalculate($tool); // cache station segar sebelum dicatat sebagai qty siklus lama

            $stations = ToolStation::query()->where('tool_id', $tool->id)
                ->when($stationIds !== null, fn ($query) => $query->whereIn('id', $stationIds))
                ->orderBy('position')->orderBy('id')
                ->get();

            if ($stations->isEmpty()) {
                throw ValidationException::withMessages(['station_ids' => 'Pilih minimal 1 station yang diganti.']);
            }

            $logs = $stations->map(fn (ToolStation $station): ToolUsageLog => ToolUsageLog::query()->create([
                'tool_id' => $tool->id,
                'station_id' => $station->id,
                'type' => UsageType::Reset,
                'usage_date' => Carbon::parse($usageDate)->startOfDay(),
                'usage_at' => $usageAt !== null ? Carbon::parse($usageAt) : null,
                'qty' => (int) $station->life_used,
                'life_used_before' => (int) $station->life_used,
                'life_used_after' => 0,
                'pic_name' => self::clean($picName),
                'notes' => self::clean($notes),
                'source' => $source,
                'damage_report_id' => $damageReportId,
                'user_id' => auth()->id(),
            ]));

            $tool->forceFill(['life_used' => $this->recalculate($tool)])->save();

            return $logs->first();
        }, StockMutationService::TRANSACTION_ATTEMPTS);
    }

    public function cancel(ToolUsageLog $log, string $picName, ?string $reason = null): ToolUsageLog
    {
        return DB::transaction(function () use ($log, $picName, $reason): ToolUsageLog {
            $tool = $this->stock->lockTool($log->tool_id);
            $log = ToolUsageLog::query()->whereKey($log->id)->lockForUpdate()->firstOrFail();

            if ($log->isCancelled()) {
                throw ValidationException::withMessages(['usage' => 'Input ini sudah dibatalkan sebelumnya.']);
            }

            $log->forceFill([
                'cancelled_at' => now(),
                'cancelled_by' => self::clean($picName),
                'cancel_reason' => self::clean($reason),
            ])->save();

            $tool->forceFill(['life_used' => $this->recalculate($tool)])->save();

            return $log;
        }, StockMutationService::TRANSACTION_ATTEMPTS);
    }

    /**
     * Koreksi satu input Pemakaian (salah jumlah / tanggal): baris lama dibatalkan dengan alasan,
     * baris baru dibuat & menunjuk baris lama (`corrects_id`). Batch, sumber, dan catatan ikut
     * baris lama, sehingga "Batalkan seluruh batch" tetap mencakup hasil koreksinya.
     */
    public function correct(ToolUsageLog $log, string $usageDate, int $qty, string $picName, string $reason): ToolUsageLog
    {
        return DB::transaction(function () use ($log, $usageDate, $qty, $picName, $reason): ToolUsageLog {
            $tool = $this->stock->lockTool($log->tool_id);
            $log = ToolUsageLog::query()->whereKey($log->id)->lockForUpdate()->firstOrFail();

            if ($log->isCancelled()) {
                throw ValidationException::withMessages(['usage' => 'Input ini sudah dibatalkan / dikoreksi sebelumnya.']);
            }

            if (! $log->isCorrectable()) {
                throw ValidationException::withMessages(['usage' => 'Hanya input Pemakaian yang bisa dikoreksi.']);
            }

            if ($log->usage_date->toDateString() === $usageDate && (int) $log->qty === $qty) {
                throw ValidationException::withMessages(['qty' => 'Tidak ada perubahan: tanggal & jumlah sama dengan input lama.']);
            }

            $reason = self::clean($reason);

            $log->forceFill([
                'cancelled_at' => now(),
                'cancelled_by' => self::clean($picName),
                'cancel_reason' => 'Dikoreksi: '.$reason,
            ])->save();

            $tool->forceFill(['life_used' => $this->recalculate($tool)])->save();

            $notes = trim(sprintf(
                'Koreksi dari %s · %s pcs (%s). %s',
                $log->usage_date->format('d/m/Y'),
                number_format((int) $log->qty, 0, ',', '.'),
                $reason,
                $log->notes ?? '',
            ));

            $corrected = $this->write(
                toolId: $tool->id,
                type: UsageType::Usage,
                usageDate: $usageDate,
                qty: $qty,
                picName: $picName,
                notes: $notes,
                batchNo: $log->batch_no,
                source: $log->source,
                corrects: $log,
            );

            // Hasil koreksi baris Machine Result tetap memakai jam baris End aslinya →
            // ikut diganti bila baris End itu diupload ulang dengan jumlah berbeda.
            if ($log->usage_at !== null) {
                $corrected->forceFill(['usage_at' => $log->usage_at])->save();
            }

            return $corrected;
        }, StockMutationService::TRANSACTION_ATTEMPTS);
    }

    /**
     * Hitung ulang life terpakai dari log (dipakai juga untuk perbaikan data).
     *
     * Multi-station: life dihitung PER STATION (sejak RESET aktif terakhir station itu) dan disimpan
     * di cache tool_stations. Nilai tool = station terburuk (life terbesar) di antara station yang
     * dilacak; `$tool->life_started_at` = awal siklus station itu (belum disimpan — pemanggil
     * menyimpan bersama life_used). Tanpa station yang dilacak → belum dilacak → 0.
     */
    public function recalculate(ToolsInventory $tool): int
    {
        ToolStationService::ensure($tool);
        $stations = ToolStation::query()->where('tool_id', $tool->id)->orderBy('position')->orderBy('id')->get();
        $resets = self::lastResetsByStation($tool->id, $stations->pluck('id')->all());
        $worstLife = null;
        $worstStart = null;

        foreach ($stations as $station) {
            $reset = $resets[$station->id] ?? null;
            $life = $reset === null ? 0 : $this->usageSince($tool->id, $reset);
            $start = $reset?->usage_at ?? $reset?->usage_date;

            $station->forceFill(['life_used' => $life, 'life_started_at' => $start]);
            $station->isDirty() && $station->save();

            if ($reset !== null && ($worstLife === null || $life > $worstLife)) {
                $worstLife = $life;
                $worstStart = $start;
            }
        }

        $tool->life_started_at = $worstStart;

        return $worstLife ?? 0;
    }

    /** Total USAGE aktif tool ini SETELAH RESET ini (aturan per jam / per tanggal). */
    private function usageSince(int $toolId, ToolUsageLog $lastReset): int
    {
        // Bandingkan dengan nilai mentah kolom agar format tanggal sama persis dengan yang tersimpan.
        $resetDate = $lastReset->getRawOriginal('usage_date');
        $resetAt = $lastReset->getRawOriginal('usage_at');
        $byDate = fn ($query) => $query->where('usage_date', '>', $resetDate)
            ->orWhere(fn ($same) => $same->where('usage_date', $resetDate)->where('id', '>', $lastReset->id));

        $usage = ToolUsageLog::query()
            ->active()
            ->where('tool_id', $toolId)
            ->where('type', UsageType::Usage->value)
            ->where(function ($query) use ($resetAt, $byDate): void {
                if ($resetAt === null) {
                    $byDate($query);

                    return;
                }

                // Baris Machine Result punya jam → dibandingkan per jam; input aplikasi → per tanggal.
                $query->where(fn ($timed) => $timed->whereNotNull('usage_at')->where('usage_at', '>', $resetAt))
                    ->orWhere(fn ($untimed) => $untimed->whereNull('usage_at')->where($byDate));
            });

        return (int) $usage->sum('qty');
    }

    /**
     * Riwayat life satu tool untuk halaman detail: siklus (tiap Ganti Tool / aktivasi), life aktual
     * per siklus, terakhir dipakai, dan total pemakaian sepanjang masa (semua dari log aktif).
     *
     * Multi-station: siklus per station; `cycles` / `cycle_no` = station terburuk.
     *
     * @return array{tracked: bool, cycle_no: int, cycles: list<array<string, mixed>>, stations: list<array<string, mixed>>, last_used_display: ?string, total_used: int}
     */
    public function history(ToolsInventory $tool): array
    {
        ToolStationService::ensure($tool);
        $stations = ToolStation::query()->where('tool_id', $tool->id)->orderBy('position')->orderBy('id')->get();
        $resets = ToolUsageLog::query()->active()
            ->with('damageReport:id,report_no')
            ->where('tool_id', $tool->id)
            ->where('type', UsageType::Reset->value)
            ->orderBy('usage_date')->orderBy('id')
            ->get();

        $lifeTime = (int) $tool->life_time;
        $perStation = [];

        foreach ($stations as $station) {
            // RESET lama tanpa station berlaku untuk semua station.
            $own = $resets->filter(fn (ToolUsageLog $reset): bool => $reset->station_id === null || $reset->station_id === $station->id)->values();
            $cycles = [];

            foreach ($own as $i => $reset) {
                $next = $own[$i + 1] ?? null;

                $cycles[] = [
                    'no' => $i + 1,
                    'started_display' => self::moment($reset),
                    'source' => $reset->damageReport?->report_no
                        ? 'Laporan '.$reset->damageReport->report_no
                        : 'Aktivasi manual · '.$reset->pic_name,
                    'ended_display' => $next !== null ? self::moment($next) : null,
                    // Siklus selesai: life saat diganti (qty RESET berikutnya). Siklus berjalan: life sekarang.
                    'life_used' => $next !== null ? (int) $next->qty : (int) $station->life_used,
                    'is_current' => $next === null,
                ];
            }

            $perStation[] = [
                'id' => $station->id,
                'code' => $station->code,
                ...$station->lifeSummary($lifeTime),
                'life_started_display' => $station->life_started_at?->format('d/m/Y H:i'),
                'has_history' => $own->isNotEmpty(),
                'cycle_no' => count($cycles),
                'cycles' => array_reverse($cycles),
            ];
        }

        $tracked = array_values(array_filter($perStation, fn (array $station): bool => $station['life_tracked']));
        usort($tracked, fn (array $a, array $b): int => $b['life_used'] <=> $a['life_used']);
        $worst = $tracked[0] ?? $perStation[0] ?? ['cycle_no' => 0, 'cycles' => []];

        $lastUsage = ToolUsageLog::query()->active()
            ->where('tool_id', $tool->id)
            ->where('type', UsageType::Usage->value)
            ->orderByDesc('usage_date')->orderByRaw('CASE WHEN usage_at IS NULL THEN 1 ELSE 0 END')->orderByDesc('usage_at')->orderByDesc('id')
            ->first(['id', 'usage_date', 'usage_at']);

        return [
            'tracked' => $tool->isLifeTracked(),
            'cycle_no' => $worst['cycle_no'],
            'cycles' => $worst['cycles'],
            'stations' => $perStation,
            'last_used_display' => $lastUsage !== null ? self::moment($lastUsage) : null,
            'total_used' => (int) ToolUsageLog::query()->active()
                ->where('tool_id', $tool->id)
                ->where('type', UsageType::Usage->value)
                ->sum('qty'),
        ];
    }

    private static function moment(ToolUsageLog $log): string
    {
        return $log->usage_at?->format('d/m/Y H:i') ?? $log->usage_date->format('d/m/Y');
    }

    /**
     * Actual per bulan dari log aktif (yang dibatalkan tidak dihitung).
     *
     * - actual_qty     = total pcs input Pemakaian di bulan itu (dibandingkan dengan Forecast).
     * - tools_replaced = jumlah "Ganti Tool" di bulan itu (= tool yang habis / diganti).
     *
     * @param  list<?string>  $months  Format Y-m; null / duplikat diabaikan
     * @return array<string, array{actual_qty: int, usage_inputs: int, tools_replaced: int}>
     */
    public static function monthlyActuals(int $toolId, array $months): array
    {
        $empty = array_fill_keys(self::normalizeMonths($months), self::EMPTY_ACTUAL);

        return self::monthlyActualsByTool($months, [$toolId])[$toolId] ?? $empty;
    }

    /**
     * Sama seperti monthlyActuals(), untuk banyak tool sekaligus (1 query — dipakai export).
     * Tool tanpa log tidak ada di hasil; pakai EMPTY_ACTUAL sebagai default.
     *
     * @param  list<?string>  $months  Format Y-m
     * @param  list<int>|null  $toolIds  null = semua tool
     * @return array<int, array<string, array{actual_qty: int, usage_inputs: int, tools_replaced: int}>>
     */
    public static function monthlyActualsByTool(array $months, ?array $toolIds = null): array
    {
        $months = self::normalizeMonths($months);

        if ($months === [] || $toolIds === []) {
            return [];
        }

        $template = array_fill_keys($months, self::EMPTY_ACTUAL);
        $from = Carbon::createFromFormat('!Y-m', $months[0])->startOfMonth();
        $until = Carbon::createFromFormat('!Y-m', end($months))->startOfMonth()->addMonth();
        $result = [];

        ToolUsageLog::query()
            ->active()
            ->when($toolIds !== null, fn ($query) => $query->whereIn('tool_id', $toolIds))
            // Batas atas eksklusif: kolom date bisa tersimpan sebagai "Y-m-d 00:00:00".
            ->where('usage_date', '>=', $from->toDateString())
            ->where('usage_date', '<', $until->toDateString())
            ->select(['id', 'tool_id', 'type', 'usage_date', 'qty'])
            ->lazyById(1000)
            ->each(function (ToolUsageLog $log) use (&$result, $template): void {
                $key = $log->usage_date->format('Y-m');

                if (! isset($template[$key])) {
                    return;
                }

                $result[$log->tool_id] ??= $template;

                if ($log->type === UsageType::Usage) {
                    $result[$log->tool_id][$key]['actual_qty'] += $log->qty;
                    $result[$log->tool_id][$key]['usage_inputs']++;
                } elseif ($log->type === UsageType::Adjust) {
                    // Koreksi dari counter mesin: menambah Actual, bukan jumlah input / ganti tool.
                    $result[$log->tool_id][$key]['actual_qty'] += $log->qty;
                } elseif ($log->type === UsageType::Reset) {
                    $result[$log->tool_id][$key]['tools_replaced']++;
                }
            });

        return $result;
    }

    public const EMPTY_ACTUAL = ['actual_qty' => 0, 'usage_inputs' => 0, 'tools_replaced' => 0];

    /**
     * @param  list<?string>  $months
     * @return list<string>
     */
    private static function normalizeMonths(array $months): array
    {
        $months = array_values(array_unique(array_filter($months)));
        sort($months);

        return $months;
    }

    private function write(
        int $toolId,
        UsageType $type,
        string $usageDate,
        int $qty,
        string $picName,
        ?string $notes,
        ?string $batchNo = null,
        UsageSource $source = UsageSource::Manual,
        ?int $damageReportId = null,
        ?ToolUsageLog $corrects = null,
        ?string $usageAt = null,
    ): ToolUsageLog {
        return DB::transaction(function () use ($toolId, $type, $usageDate, $qty, $picName, $notes, $batchNo, $source, $damageReportId, $corrects, $usageAt): ToolUsageLog {
            $tool = $this->stock->lockTool($toolId);
            $before = (int) $tool->life_used;

            $log = ToolUsageLog::query()->create([
                'tool_id' => $tool->id,
                'type' => $type,
                'usage_date' => Carbon::parse($usageDate)->startOfDay(),
                'usage_at' => $usageAt !== null ? Carbon::parse($usageAt) : null,
                'qty' => $type === UsageType::Reset ? $before : $qty,
                'life_used_before' => $before,
                'life_used_after' => $before,
                'pic_name' => self::clean($picName),
                'notes' => self::clean($notes),
                'batch_no' => $batchNo,
                'source' => $source,
                'damage_report_id' => $damageReportId,
                // Akun penginput (dasar aturan 24 jam PIC). Null bila dari console / job.
                'user_id' => auth()->id(),
                'corrects_id' => $corrects?->id,
                'first_input_at' => $corrects !== null ? ($corrects->first_input_at ?? $corrects->created_at) : null,
            ]);

            $after = $this->recalculate($tool);

            $log->forceFill(['life_used_after' => $after])->save();
            $tool->forceFill(['life_used' => $after])->save();

            return $log;
        }, StockMutationService::TRANSACTION_ATTEMPTS);
    }

    private static function clean(?string $value): ?string
    {
        $value = $value === null ? null : trim($value);

        return $value === '' ? null : $value;
    }
}
