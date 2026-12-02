<?php

namespace App\Services;

use App\Http\Resources\ToolingResource;
use App\Models\DamageReport;
use App\Models\ToolsInventory;

/**
 * Angka ringkasan dashboard — rumus SAMA dengan kartu KPI di Pages/Dashboard.jsx,
 * karena dihitung dari ToolingResource yang juga dipakai dashboard.
 * Hanya agregat: tanpa nama orang, NIK, atau detail laporan (aman untuk ditampilkan di luar sistem).
 */
class DashboardSummaryService
{
    public function summary(): array
    {
        $tools = ToolingResource::collection(ToolsInventory::query()->with('stations')->get())->resolve();

        $kpi = ['total' => 0, 'order' => 0, 'secure' => 0, 'empty' => 0, 'shortage' => 0,
            'life_red' => 0, 'life_yellow' => 0, 'urgent' => 0, 'life_tracked' => 0];

        foreach ($tools as $tool) {
            $isOrder = $tool['status_info'] === ToolingCalculatorService::STATUS_ORDER;

            $kpi['total']++;
            $kpi[$isOrder ? 'order' : 'secure']++;
            $kpi['empty'] += $tool['current_stock'] <= 0 ? 1 : 0;
            $kpi['shortage'] += (int) $tool['shortage_qty'];
            $kpi['life_red'] += $tool['life_level'] === ToolLifeService::LEVEL_RED ? 1 : 0;
            $kpi['life_yellow'] += $tool['life_level'] === ToolLifeService::LEVEL_YELLOW ? 1 : 0;
            $kpi['urgent'] += $isOrder && $tool['life_status'] === ToolLifeService::STATUS_ORDER ? 1 : 0;
            $kpi['life_tracked'] += $tool['life_tracked'] ? 1 : 0;
        }

        $now = now();

        return [
            'total_items' => $kpi['total'],
            'stock' => [
                'order' => $kpi['order'],
                'secure' => $kpi['secure'],
                'empty' => $kpi['empty'],
                'shortage_qty' => $kpi['shortage'],
            ],
            'life' => [
                'tracked' => $kpi['life_tracked'],
                'red' => $kpi['life_red'],
                'yellow' => $kpi['life_yellow'],
                'urgent' => $kpi['urgent'],
            ],
            'damage_reports' => [
                'today' => DamageReport::query()->where('reported_at', '>=', $now->copy()->startOfDay())->count(),
                'this_month' => DamageReport::query()->where('reported_at', '>=', $now->copy()->startOfMonth())->count(),
                'needs_review' => DamageReport::query()->where('needs_review', true)->whereNull('reviewed_at')->count(),
            ],
            'generated_at' => $now->toIso8601String(),
            'app_url' => rtrim((string) config('app.url'), '/'),
        ];
    }
}
