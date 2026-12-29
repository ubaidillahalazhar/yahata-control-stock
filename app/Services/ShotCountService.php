<?php

namespace App\Services;

use App\Enums\DamageAction;
use App\Models\DamageReport;
use App\Models\ToolsInventory;
use App\Models\ToolStation;
use App\Notifications\AdminAlert;
use App\Notifications\DamageCountOverdue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Menghubungkan angka counter mesin (shot count) dengan life time di sistem.
 *
 * Asumsi saat ini: counter mesin di-nol-kan setiap ganti tool, sehingga angka counter =
 * jumlah shot sejak tool dipasang = arti `tools_inventory.life_used`. Bila nanti counter
 * menjadi kumulatif, cukup ubah shotsSinceInstall() (mis. kurangi counter saat pasang).
 *
 * - Laporan kerusakan REPLACE_NEW menutup siklus: snapshot life sistem, selisih counter vs
 *   sistem (positif → ADJUST, negatif → ditandai untuk ditinjau admin), lalu reset life.
 * - Tool yang BELUM DILACAK: laporan Ganti Baru pertama hanya MENGAKTIFKAN life (mulai 0 pada
 *   jam laporan). Tidak ada snapshot / selisih karena sistem belum punya angka pembanding.
 */
final class ShotCountService
{
    /** Selisih counter vs sistem di atas persentase ini → operator wajib konfirmasi di form. */
    public const CONFIRM_VARIANCE_PERCENT = 10;

    public function __construct(
        private readonly ToolLifeService $life,
        private readonly StockMutationService $stock,
    ) {}

    public static function shotsSinceInstall(int $counterReading): int
    {
        return max(0, $counterReading);
    }

    public static function variance(int $counterReading, int $systemLifeUsed): int
    {
        return self::shotsSinceInstall($counterReading) - $systemLifeUsed;
    }

    /** Sama dengan aturan konfirmasi di form (resources/js/lib/shotCount.js). */
    public static function needsConfirmation(int $variance, int $systemLifeUsed): bool
    {
        return abs($variance) * 100 > self::CONFIRM_VARIANCE_PERCENT * max($systemLifeUsed, 1);
    }

    /**
     * Tutup siklus life tool untuk laporan REPLACE_NEW. Dipanggil di dalam transaksi
     * DamageReportService setelah laporan dibuat; `$tool` sudah di-lock.
     */
    public function closeCycle(DamageReport $report, ToolsInventory $tool, ?array $stationIds = null): void
    {
        // Multi-station: hanya station yang dicentang PIC yang ditutup siklusnya. Angka sistem
        // pembanding counter = station terlama (life terbesar) di antara yang diganti & sudah dilacak.
        ToolStationService::ensure($tool);
        $stations = ToolStation::query()->where('tool_id', $tool->id)
            ->when($stationIds !== null, fn ($query) => $query->whereIn('id', $stationIds))
            ->orderBy('position')->orderBy('id')
            ->get();
        $replacedAt = $report->replacementTime()->format('Y-m-d H:i:s');
        $lives = $this->life->stationLivesAt($tool, $replacedAt);
        $trackedLife = $stations->filter(fn (ToolStation $station): bool => $station->isLifeTracked())
            ->map(fn (ToolStation $station): int => $lives[$station->id] ?? 0);
        $tracked = $trackedLife->isNotEmpty();

        $report->station_codes = $stations->pluck('code')->all();
        $report->life_time_snapshot = (int) $tool->life_time;
        $report->system_shot_count = $tracked ? (int) $trackedLife->max() : null;

        if ($tracked && $report->actual_shot_count !== null) {
            $this->applyVariance($report);
        }

        $this->life->reset(
            toolId: $tool->id,
            usageDate: substr($replacedAt, 0, 10),
            picName: $report->operator_name,
            notes: ($tracked ? 'Ganti baru — ' : 'Ganti baru (aktivasi life) — ').$report->report_no,
            damageReportId: $report->id,
            usageAt: $replacedAt,
            stationIds: $stations->pluck('id')->all(),
        );
    }

    /**
     * Lengkapi laporan "count belum dibawa". Selisih dihitung terhadap snapshot saat laporan dibuat,
     * jadi tidak tercampur dengan pemakaian tool baru yang sudah berjalan sejak itu.
     */
    public function fillPendingCount(DamageReport $report, int $counterReading): DamageReport
    {
        return DB::transaction(function () use ($report, $counterReading): DamageReport {
            $this->stock->lockTool($report->tool_id);
            $report = DamageReport::query()->whereKey($report->id)->lockForUpdate()->firstOrFail();

            if (! $report->count_pending) {
                throw ValidationException::withMessages(['actual_shot_count' => 'Count laporan ini sudah diisi sebelumnya.']);
            }

            $report->forceFill([
                'actual_shot_count' => $counterReading,
                'count_pending' => false,
                'count_filled_at' => now(),
            ]);

            // Laporan aktivasi (tool belum dilacak saat itu) tidak punya angka sistem → tanpa selisih.
            if ($report->system_shot_count !== null) {
                $this->applyVariance($report);
            }
            $report->save();

            return $report;
        }, StockMutationService::TRANSACTION_ATTEMPTS);
    }

    /**
     * Waktu pengecekan counter terakhir per tool (laporan kerusakan Ganti Baru yang membandingkan
     * counter dengan sistem). Baris import ≤ waktu ini sudah tercakup koreksi count → ditahan di preview.
     * Laporan aktivasi (tool belum dilacak) tidak punya angka sistem → tidak menahan apa pun.
     *
     * @param  list<int>  $toolIds
     * @return array<int, array{date: string, at: string, source: string}>
     */
    public static function latestCheckpoints(array $toolIds): array
    {
        if ($toolIds === []) {
            return [];
        }

        $checkpoints = [];
        $merge = function (int $toolId, ?string $at, string $source) use (&$checkpoints): void {
            if ($at === null) {
                return;
            }
            $at = Carbon::parse($at)->format('Y-m-d H:i:s');

            if (! isset($checkpoints[$toolId]) || $at > $checkpoints[$toolId]['at']) {
                $checkpoints[$toolId] = ['date' => substr($at, 0, 10), 'at' => $at, 'source' => $source];
            }
        };

        // Hanya laporan dengan snapshot (sejak fitur ini ada); laporan lama tidak menahan import.
        DamageReport::query()
            ->whereIn('tool_id', $toolIds)
            ->where('action', DamageAction::ReplaceNew->value)
            ->whereNotNull('system_shot_count')
            ->groupBy('tool_id')
            ->selectRaw('tool_id, MAX(COALESCE(replaced_at, reported_at)) AS last_at')
            ->get()
            ->each(fn ($row) => $merge((int) $row->tool_id, $row->getAttribute('last_at'), 'laporan kerusakan'));

        return $checkpoints;
    }

    /**
     * Kirim notifikasi sekali untuk laporan yang menunggu count lebih dari batas waktu.
     * Dipanggil dari polling notifikasi admin → tidak butuh scheduler / cron di server.
     *
     * @return int jumlah laporan yang baru diberi tahu
     */
    public static function notifyOverdueCounts(): int
    {
        $notified = 0;

        DamageReport::query()
            ->with('tool')
            ->where('count_pending', true)
            ->whereNull('overdue_notified_at')
            ->where('reported_at', '<=', now()->subHours(DamageReport::COUNT_OVERDUE_HOURS))
            ->limit(50)
            ->get()
            ->each(function (DamageReport $report) use (&$notified): void {
                // Update bersyarat: dua admin polling bersamaan tidak menghasilkan notifikasi ganda.
                $claimed = DamageReport::query()->whereKey($report->id)->whereNull('overdue_notified_at')
                    ->update(['overdue_notified_at' => now()]);

                if ($claimed === 1) {
                    AdminAlert::toAdmins(new DamageCountOverdue($report));
                    $notified++;
                }
            });

        return $notified;
    }

    private function applyVariance(DamageReport $report): void
    {
        $variance = self::variance((int) $report->actual_shot_count, (int) $report->system_shot_count);

        $report->shot_variance = $variance;
        $report->needs_review = $variance < 0;

        if ($variance > 0) {
            $this->life->adjust(
                toolId: $report->tool_id,
                usageDate: $report->replacementTime()->toDateString(),
                qty: $variance,
                picName: $report->operator_name,
                notes: sprintf(
                    'Koreksi %s: counter %s vs sistem %s',
                    $report->report_no,
                    self::format((int) $report->actual_shot_count),
                    self::format((int) $report->system_shot_count),
                ),
                damageReportId: $report->id,
            );
        }
    }

    private static function format(int $value): string
    {
        return number_format($value, 0, ',', '.');
    }
}
