<?php

namespace App\Services;

use App\Enums\UsageSource;
use App\Enums\UsageType;
use App\Models\MachineReading;
use App\Models\ToolsInventory;
use App\Models\ToolUsageLog;
use App\Support\ProductionCycle;
use Carbon\CarbonImmutable;

/**
 * Menyamakan baris pemakaian per tool (`tool_usage_logs`) dengan angka per jam mesin (`machine_readings`).
 *
 * Satu "scope" = satu mesin + part, daftar tool, dan tanggal yang dihitung ulang. Baris di luar
 * tanggal itu, dan baris dari mesin / part lain (mis. sebelum master diubah), tidak pernah disentuh.
 * Baris yang diubah manual (`reading_locked`) tidak ditimpa: hanya ditandai `needs_check`.
 */
final class ProductionUsageService
{
    public function __construct(private readonly ToolLifeService $life) {}

    /**
     * Bandingkan hitungan dari angka mesin dengan baris yang sudah tercatat (tidak menulis apa pun).
     *
     * @param  list<array{key: string, machine_name: string, tool_ids: list<int>, days: array<string, true>, readings: list<array<string, mixed>>}>  $scopes
     * @param  array<string, true>  $include  "key|row_key" baris ditahan yang tetap dimasukkan
     * @param  bool  $upload  true = dari upload file (baris yang dulu dibatalkan boleh masuk lagi)
     * @param  ?string  $extraBoundary  jam Ganti Tool yang akan dicatat
     * @return array{entries: list<array<string, mixed>>, cancel: array<int, ToolUsageLog>, flags: array<int, int>, revived: list<int>, details: list<array<string, mixed>>}
     */
    public function plan(array $scopes, array $include = [], bool $upload = true, ?string $extraBoundary = null): array
    {
        $plan = ['entries' => [], 'cancel' => [], 'flags' => [], 'revived' => [], 'details' => []];
        $toolIds = array_values(array_unique(array_merge([], ...array_column($scopes, 'tool_ids'))));
        $days = array_keys(array_merge([], ...array_column($scopes, 'days')));

        if ($toolIds === [] || $days === []) {
            return $plan;
        }

        $boundaries = self::boundaries($toolIds);
        $checkpoints = ShotCountService::latestCheckpoints($toolIds);
        $logs = self::logs($toolIds, min($days), max($days));

        foreach ($scopes as $scope) {
            $increments = ProductionCycle::increments($scope['readings']);

            foreach ($scope['tool_ids'] as $toolId) {
                $own = $boundaries[$toolId] ?? [];

                if ($extraBoundary !== null && ! in_array($extraBoundary, $own, true)) {
                    $own[] = $extraBoundary;
                    sort($own);
                }

                // Periode 0 = sebelum aktivasi pertama → life belum aktif, tidak dicatat.
                // Dengan extraBoundary, tool pasti sudah punya aktivasi lebih awal (lihat split()).
                $segments = array_values(array_filter(
                    ProductionCycle::segments($increments, $scope['days'], $own),
                    fn (array $segment): bool => $segment['period'] > 0,
                ));
                $existing = array_values(array_filter(
                    $logs[$toolId.'|'.$scope['key']] ?? [],
                    fn (ToolUsageLog $log): bool => isset($scope['days'][$log->usage_at->toDateString()]),
                ));

                $this->reconcile($plan, $scope, $toolId, $segments, $existing, $include, $upload, $checkpoints[$toolId]['at'] ?? null);
            }
        }

        return $plan;
    }

    /**
     * @param  list<array<string, mixed>>  $segments
     * @param  list<ToolUsageLog>  $existing
     */
    private function reconcile(array &$plan, array $scope, int $toolId, array $segments, array $existing, array $include, bool $upload, ?string $checkpoint): void
    {
        $active = array_filter($existing, fn (ToolUsageLog $log): bool => ! $log->isCancelled() && ! $log->reading_locked);
        $locked = array_filter($existing, fn (ToolUsageLog $log): bool => ! $log->isCancelled() && $log->reading_locked);
        $dropped = array_filter($existing, fn (ToolUsageLog $log): bool => $log->isCancelled());
        $kept = [];

        foreach ($segments as $segment) {
            $detail = [
                'tool_id' => $toolId, 'key' => $scope['key'], 'row_key' => $segment['row_key'],
                'qty' => $segment['qty'], 'to' => $segment['to'], 'old_qty' => null, 'held_until' => null, 'status' => 'new',
            ];

            // Dikoreksi admin → angka admin dipertahankan.
            if (self::overlapping($locked, $segment) !== []) {
                $plan['details'][] = [...$detail, 'status' => 'locked'];

                continue;
            }

            $cancelled = self::overlapping($dropped, $segment);

            if ($cancelled !== [] && ! $upload) {
                continue; // dibatalkan admin → hitung ulang otomatis tidak menghidupkannya lagi
            }

            $old = self::overlapping($active, $segment);
            $same = array_filter($old, fn (ToolUsageLog $log): bool => self::to($log) === $segment['to'] && (int) $log->qty === $segment['qty']);

            if ($same !== []) {
                $kept[reset($same)->id] = true;
                $plan['details'][] = [...$detail, 'status' => 'same'];

                continue;
            }

            $detail['old_qty'] = $old === [] ? null : (int) array_sum(array_map(fn (ToolUsageLog $log): int => $log->qty, $old));

            // Sudah tercakup counter di laporan Ganti Baru → ditahan supaya tidak terhitung dobel.
            // Baris lama yang hanya dipecah (total tetap) bukan pemakaian baru, jadi tidak ditahan.
            if ($checkpoint !== null && $segment['to'] <= $checkpoint
                && ! isset($include[$scope['key'].'|'.$segment['row_key']])
                && array_filter($old, fn (ToolUsageLog $log): bool => self::to($log) > $checkpoint) === []
                && ! self::isSplit($old, $segments)) {
                foreach ($old as $log) {
                    $kept[$log->id] = true;
                }

                $plan['details'][] = [...$detail, 'status' => 'held', 'held_until' => $checkpoint];

                continue;
            }

            $plan['details'][] = [...$detail, 'status' => $old === [] ? 'new' : 'changed'];
            array_push($plan['revived'], ...array_map(fn (ToolUsageLog $log): int => $log->id, array_values($cancelled)));
            $plan['entries'][] = [
                'tool_id' => $toolId,
                'usage_date' => $segment['date'],
                'usage_at' => $segment['to'],
                'reading_from' => $segment['from'],
                'reading_key' => $scope['key'],
                'qty' => $segment['qty'],
                'pic_name' => $segment['operator'] ?? 'Production Report',
                'notes' => sprintf('Production Report · %s · %s–%s', $scope['machine_name'], substr($segment['from'], 11, 5), substr($segment['to'], 11, 5)),
                'batch_no' => $segment['batch_no'],
            ];
        }

        foreach ($active as $log) {
            if (! isset($kept[$log->id])) {
                $plan['cancel'][$log->id] = $log;
            }
        }

        foreach ($locked as $log) {
            $now = array_sum(array_map(
                fn (array $segment): int => self::overlapping([$log], $segment) === [] ? 0 : $segment['qty'],
                $segments,
            ));

            if ($now !== (int) $log->source_qty) {
                $plan['flags'][$log->id] = $now;
            }
        }
    }

    /**
     * Tulis hasil plan(). Dipanggil di dalam transaksi pemanggil.
     *
     * @return array{inserted: int, updated: int, flagged: int, tools: int, total_qty: int}
     */
    public function write(array $plan, string $by, string $reason): array
    {
        foreach ($plan['flags'] as $id => $qty) {
            ToolUsageLog::query()->whereKey($id)->update(['source_qty' => $qty, 'needs_check' => true]);
        }

        foreach (array_chunk($plan['revived'], 500) as $chunk) {
            ToolUsageLog::query()->whereIn('id', $chunk)->update(['reading_locked' => false]);
        }

        $result = $plan['entries'] === [] && $plan['cancel'] === []
            ? ['inserted' => 0, 'updated' => 0, 'tools' => 0, 'total_qty' => 0]
            : $this->life->replaceProductionUsage($plan['entries'], array_values($plan['cancel']), $by, $reason);

        return [...$result, 'flagged' => count($plan['flags'])];
    }

    /**
     * Sebelum Ganti Tool dicatat: pecah baris yang melewati jam penggantian, supaya bagian
     * sebelum jam itu tetap milik tool lama. Hanya baris yang sudah tercatat yang dipecah.
     */
    public function split(ToolsInventory $tool, string $at): void
    {
        $boundaries = self::boundaries([$tool->id])[$tool->id] ?? [];

        if ($boundaries === [] || $at <= $boundaries[0]) {
            return;
        }

        $day = substr($at, 0, 10);
        $keys = ToolUsageLog::query()
            ->where('tool_id', $tool->id)
            ->whereNull('cancelled_at')
            ->whereNotNull('reading_key')
            ->whereBetween('usage_at', [$day.' 00:00:00', $day.' 23:59:59'])
            ->distinct()->pluck('reading_key')->all();

        $this->sync($tool, $keys, fn (string $date): bool => $date === $day, $at, 'Dihitung ulang: Ganti Tool '.self::display($at));
    }

    /**
     * Setelah aktivasi / Ganti Tool: pemakaian yang angkanya sudah tersimpan tetapi belum tercatat
     * untuk tool ini (life baru aktif sekarang, tanggal mundur) langsung dimasukkan.
     */
    public function backfill(ToolsInventory $tool, string $from, ?string $until): void
    {
        $first = substr($from, 0, 10);
        $last = $until === null ? '9999-12-31' : substr($until, 0, 10);

        if ($first > $last) {
            return;
        }

        $this->sync(
            $tool,
            [UsageImportService::readingKey($tool->machine_name, $tool->part_no)],
            fn (string $date): bool => $date >= $first && $date <= $last,
            null,
            'Dihitung ulang: life aktif sejak '.self::display($from),
        );
    }

    /** @param  list<string>  $keys */
    private function sync(ToolsInventory $tool, array $keys, callable $inRange, ?string $boundary, string $reason): void
    {
        $scopes = [];

        foreach (self::readings($keys) as $key => $readings) {
            $days = [];

            foreach ($readings as $reading) {
                $date = substr($reading['at'], 0, 10);

                if (! $reading['anchor'] && $inRange($date)) {
                    $days[$date] = true;
                }
            }

            if ($days !== []) {
                $scopes[] = ['key' => $key, 'machine_name' => $readings[0]['machine_name'], 'tool_ids' => [$tool->id], 'days' => $days, 'readings' => $readings];
            }
        }

        if ($scopes !== []) {
            $this->write($this->plan($scopes, upload: false, extraBoundary: $boundary), 'Sistem', $reason);
        }
    }

    /**
     * Batch dibatalkan: angka mesin dari batch itu ikut dihapus, lalu hari yang terdampak dihitung
     * ulang dari angka batch lain yang masih ada. Baris batch itu sendiri sudah dibatalkan pemanggil.
     *
     * @return bool ada angka mesin yang dihapus
     */
    public function forgetBatch(string $batchNo, string $by): bool
    {
        $deleted = MachineReading::query()->where('batch_no', $batchNo)->get()->map->toReading()->groupBy('reading_key');

        if ($deleted->isEmpty()) {
            return false;
        }

        MachineReading::query()->where('batch_no', $batchNo)->delete();
        $remaining = self::readings($deleted->keys()->all());
        $toolsByKey = UsageImportService::toolsByKey();
        $scopes = [];

        foreach ($deleted as $key => $readings) {
            $left = $remaining[$key] ?? [];
            $days = self::affectedDays($readings->all(), $left);
            // Tool yang mencatat dari mesin + part ini, walaupun master-nya sudah berubah.
            $recorded = ToolUsageLog::query()->where('reading_key', $key)->distinct()->pluck('tool_id')->all();
            $scopes[] = [
                'key' => $key,
                'machine_name' => $readings[0]['machine_name'],
                'tool_ids' => array_values(array_unique([...array_map('intval', $recorded), ...($toolsByKey[$key] ?? [])])),
                'days' => $days,
                'readings' => $left,
            ];
        }

        $this->write($this->plan($scopes, upload: false), $by, "Dihitung ulang: batal batch {$batchNo}");

        return true;
    }

    /**
     * Tanggal yang hitungannya bisa berubah: tanggal angka itu sendiri + tanggal angka berikutnya
     * (cycle yang berlanjut lewat tengah malam memakai angka sebelumnya sebagai patokan).
     *
     * @param  list<array<string, mixed>>  $changed
     * @param  list<array<string, mixed>>  $all
     * @return array<string, true>
     */
    public static function affectedDays(array $changed, array $all): array
    {
        $days = [];
        $last = '';

        foreach ($changed as $reading) {
            $last = max($last, $reading['at']);

            if (! $reading['anchor']) {
                $days[substr($reading['at'], 0, 10)] = true;
            }
        }

        $next = array_filter(array_column($all, 'at'), fn (string $at): bool => $at > $last);

        if ($last !== '' && $next !== []) {
            $days[substr(min($next), 0, 10)] = true;
        }

        return $days;
    }

    /**
     * @param  list<string>  $keys
     * @return array<string, list<array<string, mixed>>> keyed by reading_key
     */
    public static function readings(array $keys): array
    {
        $result = [];

        foreach (array_chunk(array_values(array_unique($keys)), 500) as $chunk) {
            foreach (MachineReading::query()->whereIn('reading_key', $chunk)->orderBy('read_at')->orderBy('qty')->get() as $reading) {
                $result[$reading->reading_key][] = $reading->toReading();
            }
        }

        return $result;
    }

    /**
     * Hapus angka per jam yang lebih lama dari batas simpan. Angka terakhir per mesin + part disisakan
     * sebagai patokan, supaya cycle yang masih berjalan melewati batas itu tidak terhitung dari nol.
     */
    public static function purgeOldReadings(): int
    {
        $cutoff = CarbonImmutable::today()->subMonths(MachineReading::KEEP_MONTHS)->format('Y-m-d H:i:s');
        $keep = [];

        MachineReading::query()->where('read_at', '<', $cutoff)
            ->orderBy('read_at')->orderBy('qty')->orderBy('id')
            ->get(['id', 'reading_key'])
            ->each(function (MachineReading $reading) use (&$keep): void {
                $keep[$reading->reading_key] = $reading->id;
            });

        if ($keep === []) {
            return 0;
        }

        foreach (array_chunk(array_values($keep), 500) as $chunk) {
            MachineReading::query()->whereIn('id', $chunk)->update(['is_anchor' => true]);
        }

        return MachineReading::query()->where('read_at', '<', $cutoff)->whereNotIn('id', array_values($keep))->delete();
    }

    /**
     * Jam Ganti Tool / aktivasi aktif per tool. RESET tanpa jam berlaku sejak awal hari itu.
     *
     * @param  list<int>  $toolIds
     * @return array<int, list<string>>
     */
    private static function boundaries(array $toolIds): array
    {
        $result = [];

        foreach (array_chunk($toolIds, 500) as $chunk) {
            ToolUsageLog::query()->active()->whereIn('tool_id', $chunk)
                ->where('type', UsageType::Reset->value)
                ->get(['id', 'tool_id', 'usage_date', 'usage_at'])
                ->each(function (ToolUsageLog $reset) use (&$result): void {
                    $result[$reset->tool_id][] = self::boundary($reset->usage_date->toDateString(), $reset->usage_at?->format('Y-m-d H:i:s'));
                });
        }

        return array_map(function (array $list): array {
            $list = array_values(array_unique($list));
            sort($list);

            return $list;
        }, $result);
    }

    private static function boundary(string $date, ?string $at): string
    {
        return $at ?? CarbonImmutable::parse($date)->subSecond()->format('Y-m-d H:i:s');
    }

    /**
     * @param  list<int>  $toolIds
     * @return array<string, list<ToolUsageLog>> keyed by "tool_id|reading_key"
     */
    private static function logs(array $toolIds, string $firstDay, string $lastDay): array
    {
        $result = [];

        foreach (array_chunk($toolIds, 500) as $chunk) {
            ToolUsageLog::query()
                ->where('source', UsageSource::ProductionReport->value)
                ->where('type', UsageType::Usage->value)
                ->whereIn('tool_id', $chunk)
                ->whereBetween('usage_at', [$firstDay.' 00:00:00', $lastDay.' 23:59:59'])
                ->where(fn ($query) => $query->whereNull('cancelled_at')->orWhere('reading_locked', true))
                ->orderBy('id')
                ->get()
                ->each(function (ToolUsageLog $log) use (&$result): void {
                    $result[$log->tool_id.'|'.$log->reading_key][] = $log;
                });
        }

        return $result;
    }

    /**
     * @param  array<ToolUsageLog>  $logs
     * @return array<ToolUsageLog>
     */
    private static function overlapping(array $logs, array $segment): array
    {
        return array_filter($logs, fn (ToolUsageLog $log): bool => $log->reading_from->format('Y-m-d H:i:s') <= $segment['to']
            && self::to($log) >= $segment['from']);
    }

    /** Total baris lama = total semua potongan barunya. */
    private static function isSplit(array $old, array $segments): bool
    {
        if ($old === []) {
            return false;
        }

        $parts = array_filter($segments, fn (array $segment): bool => self::overlapping($old, $segment) !== []);

        return array_sum(array_column($parts, 'qty')) === (int) array_sum(array_map(fn (ToolUsageLog $log): int => $log->qty, $old));
    }

    private static function to(ToolUsageLog $log): string
    {
        return $log->usage_at->format('Y-m-d H:i:s');
    }

    private static function display(string $at): string
    {
        return CarbonImmutable::parse($at)->format('d/m/Y H:i');
    }
}
