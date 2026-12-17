<?php

namespace App\Http\Controllers;

use App\Enums\ImportIssueStatus;
use App\Http\Resources\ToolingResource;
use App\Models\ToolImportIssue;
use App\Models\ToolsInventory;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    /**
     * Module 1: Live Stock Control Dashboard (ringkasan KPI card).
     */
    public function index(): Response
    {
        return Inertia::render('Dashboard', $this->dashboardData());
    }

    /**
     * Module 1: Tabel Control Stock (pencarian, filter, sorting & aksi per tool).
     */
    public function table(Request $request): Response
    {
        $status = strtoupper((string) $request->query('status', 'ALL'));
        $life = strtolower((string) $request->query('life', 'ALL'));

        $data = $this->dashboardData();
        $data['filters'] = [
            'status' => in_array($status, ['ALL', 'ORDER', 'SECURE'], true) ? $status : 'ALL',
            'life' => in_array($life, ['green', 'yellow', 'red', 'none'], true) ? $life : 'ALL',
            'empty' => $request->boolean('empty'),
        ];

        return Inertia::render('ControlStock/Index', $data);
    }

    /**
     * Data bersama untuk Dashboard Stok dan Tabel Control Stock.
     * Filtering, pencarian & KPI dihitung di sisi React (useMemo) agar instan.
     *
     * @return array<string, mixed>
     */
    private function dashboardData(): array
    {
        $tools = ToolsInventory::query()->with('stations')->ordered()->get();
        $issues = ToolImportIssue::query()->get(['tool_id', 'status']);

        return [
            'tools' => ToolingResource::collection($tools)->resolve(),
            'racks' => $tools->pluck('rack_location')->filter()->unique()->sort()->values(),
            'forecastMonths' => $tools->first(fn (ToolsInventory $tool): bool => ! empty($tool->forecast_months))?->forecast_months ?? [],
            'lastUpdatedAt' => $tools->max('updated_at')?->format('d/m/Y H:i'),
            'importIssues' => [
                'total' => $issues->count(),
                'new' => $issues->where('status', ImportIssueStatus::NewHeld)->count(),
                'update' => $issues->where('status', ImportIssueStatus::UpdateHeld)->count(),
            ],
            // Tool lama yang update Excel terakhirnya ditahan → diberi ikon peringatan di tabel.
            'heldToolIds' => $issues->where('status', ImportIssueStatus::UpdateHeld)->pluck('tool_id')->filter()->unique()->values(),
        ];
    }
}
