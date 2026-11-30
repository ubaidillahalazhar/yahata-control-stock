<?php

namespace App\Services;

use App\Models\ToolsInventory;
use App\Models\ToolStation;
use App\Models\ToolUsageLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Daftar station per baris master. Otomatis dari kolom Step (`4# 5# 6#` → 4#, 5#, 6#; tanpa `N#`
 * → 1 station). Setelah admin mengubah station (tambah / ubah nama / hapus), kolom Step tidak
 * dipakai lagi untuk tool itu (stations_customized).
 */
final class ToolStationService
{
    public const CODE_MAX = 20;

    /** @return list<string> */
    public static function codesFromStep(?string $step): array
    {
        preg_match_all('/(\d+)\s*#/', (string) $step, $matches);
        $codes = array_values(array_unique(array_map(fn (string $n): string => ((int) $n).'#', $matches[1])));

        return $codes !== [] ? $codes : [mb_substr(trim((string) $step), 0, self::CODE_MAX) ?: 'Utama'];
    }

    /** Pastikan tool punya minimal satu station (tool baru / data lama). */
    public static function ensure(ToolsInventory $tool): void
    {
        if (! ToolStation::query()->where('tool_id', $tool->id)->exists()) {
            self::sync([$tool->id]);
        }
    }

    /**
     * Selaraskan station dengan kolom Step untuk tool yang belum diatur admin: kode baru ditambah,
     * kode yang hilang dihapus bila belum punya riwayat (station dengan riwayat tetap disimpan).
     *
     * @param  list<int>  $toolIds
     */
    public static function sync(array $toolIds): void
    {
        foreach (array_chunk(array_values(array_unique($toolIds)), 500) as $chunk) {
            $tools = ToolsInventory::query()->whereIn('id', $chunk)->get(['id', 'step', 'stations_customized']);
            $stations = ToolStation::query()->whereIn('tool_id', $chunk)->get()->groupBy('tool_id');
            $now = now();

            foreach ($tools as $tool) {
                $existing = $stations->get($tool->id, collect())->keyBy('code');

                if ($tool->stations_customized && $existing->isNotEmpty()) {
                    continue;
                }

                $codes = self::codesFromStep($tool->step);

                foreach ($codes as $position => $code) {
                    if (! $existing->has($code)) {
                        DB::table('tool_stations')->insert([
                            'tool_id' => $tool->id, 'code' => $code, 'position' => $position,
                            'life_used' => 0, 'created_at' => $now, 'updated_at' => $now,
                        ]);
                    } elseif ($existing[$code]->position !== $position) {
                        $existing[$code]->forceFill(['position' => $position])->save();
                    }
                }

                // (Eloquent Collection::except() memakai primary key, bukan kode → filter manual.)
                $stale = $existing->filter(fn (ToolStation $station): bool => ! in_array($station->code, $codes, true))->pluck('id')->all();

                if ($stale !== []) {
                    $withHistory = ToolUsageLog::query()->whereIn('station_id', $stale)->distinct()->pluck('station_id')->all();
                    ToolStation::query()->whereIn('id', array_diff($stale, $withHistory))->delete();
                }
            }
        }
    }

    /** @throws ValidationException */
    public function add(ToolsInventory $tool, string $code): ToolStation
    {
        $code = $this->validCode($tool, $code);

        return DB::transaction(function () use ($tool, $code): ToolStation {
            self::ensure($tool);
            $station = ToolStation::query()->create([
                'tool_id' => $tool->id,
                'code' => $code,
                'position' => (int) ToolStation::query()->where('tool_id', $tool->id)->max('position') + 1,
            ]);
            $tool->forceFill(['stations_customized' => true])->save();

            return $station;
        });
    }

    /** @throws ValidationException */
    public function rename(ToolStation $station, string $code): ToolStation
    {
        $tool = $station->tool;
        $code = $this->validCode($tool, $code, $station->id);

        DB::transaction(function () use ($station, $tool, $code): void {
            $station->forceFill(['code' => $code])->save();
            $tool->forceFill(['stations_customized' => true])->save();
        });

        return $station;
    }

    /**
     * Hapus station. Tidak boleh station terakhir, dan tidak boleh yang sudah punya riwayat
     * (aktivasi / ganti tool) — riwayat life tidak pernah dihapus; ubah namanya bila salah.
     *
     * @throws ValidationException
     */
    public function remove(ToolStation $station): void
    {
        $tool = $station->tool;

        if (ToolStation::query()->where('tool_id', $tool->id)->count() <= 1) {
            throw ValidationException::withMessages(['station' => 'Tool minimal punya 1 station.']);
        }

        if (ToolUsageLog::query()->where('station_id', $station->id)->exists()) {
            throw ValidationException::withMessages([
                'station' => "Station {$station->code} sudah punya riwayat life (aktivasi / ganti tool), jadi tidak bisa dihapus. Ubah namanya bila salah.",
            ]);
        }

        DB::transaction(function () use ($station, $tool): void {
            $station->delete();
            $tool->forceFill(['stations_customized' => true])->save();
        });
    }

    /** @throws ValidationException */
    private function validCode(ToolsInventory $tool, string $code, ?int $ignoreId = null): string
    {
        $code = trim(preg_replace('/\s+/', ' ', $code) ?? '');

        // "4 #" dan "4#" dianggap sama.
        if (preg_match('/^(\d+)\s*#$/', $code, $match)) {
            $code = ((int) $match[1]).'#';
        }

        if ($code === '' || mb_strlen($code) > self::CODE_MAX) {
            throw ValidationException::withMessages(['code' => 'Nama station wajib diisi, maksimal '.self::CODE_MAX.' karakter (mis. 4#).']);
        }

        $taken = ToolStation::query()->where('tool_id', $tool->id)->where('code', $code)
            ->when($ignoreId, fn ($query) => $query->whereKeyNot($ignoreId))->exists();

        if ($taken) {
            throw ValidationException::withMessages(['code' => "Station {$code} sudah ada di tool ini."]);
        }

        return $code;
    }
}
