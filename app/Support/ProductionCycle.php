<?php

namespace App\Support;

/**
 * Aturan hitung Q'ty (Pcs) Production Report untuk SATU mesin + part (tanpa database).
 *
 *  - Mesin biasa: angka naik terus dalam satu cycle; setiap kali TURUN, cycle baru dimulai.
 *    Yang dihitung hanya angka akhir tiap cycle (= jumlah kenaikan sejak awal cycle).
 *  - Mesin per jam (GR-01, GR-02, SL-01, SL-02): setiap Q'ty dihitung.
 *  - Jam yang tercatat dua kali diurutkan dari angka kecil ke besar.
 *  - Cycle yang melewati tengah malam dibagi per hari; cycle yang dipotong Ganti Tool dibagi di jam itu.
 *  - J/O No. dan Comment tidak dipakai.
 */
final class ProductionCycle
{
    /**
     * @param  list<array{at: string, qty: int, hourly: bool, anchor: bool, operator: ?string, batch_no: ?string}>  $readings
     * @return list<array{at: string, qty: int, inc: int, cycle: string, anchor: bool, operator: ?string, batch_no: ?string}>
     */
    public static function increments(array $readings): array
    {
        usort($readings, fn (array $a, array $b): int => [$a['at'], $a['qty']] <=> [$b['at'], $b['qty']]);

        $previous = null;
        $cycle = '';
        $result = [];

        foreach ($readings as $reading) {
            $qty = (int) $reading['qty'];

            if ($reading['hourly']) {
                $cycle = $reading['at'];
                $increment = $qty;
            } elseif ($previous === null || $qty < $previous) {
                $cycle = $reading['at'];
                $increment = $qty;
            } else {
                $increment = $qty - $previous;
            }

            $previous = $qty;
            $result[] = [
                'at' => $reading['at'],
                'qty' => $qty,
                'inc' => $reading['anchor'] ? 0 : $increment,
                'cycle' => $cycle,
                'anchor' => $reading['anchor'],
                'operator' => $reading['operator'],
                'batch_no' => $reading['batch_no'],
            ];
        }

        return $result;
    }

    /**
     * Gabungkan kenaikan menjadi baris pemakaian: per cycle, per hari, per periode antar Ganti Tool.
     *
     * @param  list<array<string, mixed>>  $increments  dari increments()
     * @param  array<string, true>  $days  hanya tanggal ini (Y-m-d)
     * @param  list<string>  $boundaries  jam Ganti Tool "Y-m-d H:i:s" (urut naik); angka pada jam itu milik tool lama
     * @return list<array{row_key: string, period: int, from: string, to: string, date: string, qty: int, operator: ?string, batch_no: ?string, readings: int}>
     */
    public static function segments(array $increments, array $days, array $boundaries = []): array
    {
        $segments = [];

        foreach ($increments as $item) {
            $date = substr($item['at'], 0, 10);

            if ($item['anchor'] || ! isset($days[$date])) {
                continue;
            }

            $period = 0;

            foreach ($boundaries as $boundary) {
                $period += $item['at'] > $boundary ? 1 : 0;
            }

            $rowKey = $item['cycle'].'|'.$date;
            $key = $rowKey.'|'.$period;
            $segments[$key] ??= [
                'row_key' => $rowKey, 'period' => $period, 'from' => $item['at'], 'to' => $item['at'],
                'date' => $date, 'qty' => 0, 'operator' => null, 'batch_no' => null, 'readings' => 0,
            ];
            $segments[$key]['to'] = $item['at'];
            $segments[$key]['qty'] += $item['inc'];
            $segments[$key]['operator'] = $item['operator'] ?? $segments[$key]['operator'];
            $segments[$key]['batch_no'] = $item['batch_no'];
            $segments[$key]['readings']++;
        }

        return array_values(array_filter($segments, fn (array $segment): bool => $segment['qty'] > 0));
    }
}
