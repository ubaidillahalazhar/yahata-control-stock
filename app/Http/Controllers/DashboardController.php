<?php

namespace App\Http\Controllers;

use App\Enums\ImportIssueStatus;
use App\Http\Resources\ToolingResource;
use App\Models\ToolImportIssue;
use App\Models\ToolsInventory;
use App\Services\DashboardAnalyticsService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __construct(private readonly DashboardAnalyticsService $analytics) {}

    /**
     * Module 1: Live Stock Control Dashboard (analitik visual & pusat aksi).
     */
    public function index(Request $request): Response
    {
        return Inertia::render('Dashboard', $this->analytics->build([
            'machine' => $request->query('machine'),
            'rack' => $request->query('rack'),
            'tool_name' => $request->query('tool_name'),
            'customer' => $request->query('customer'),
            'range' => $request->query('range', '30'),
        ], (bool) $request->user()?->isAdmin()));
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
     * Data lengkap untuk Tabel Control Stock.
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