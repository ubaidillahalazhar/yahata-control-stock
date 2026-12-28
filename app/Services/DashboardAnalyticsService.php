<?php

namespace App\Services;

use App\Enums\ImportIssueStatus;
use App\Http\Resources\ToolingResource;
use App\Models\DamageReport;
use App\Models\StockTransaction;
use App\Models\ToolImportIssue;
use App\Models\ToolsInventory;
use App\Models\ToolUsageLog;
use App\Models\UsageImportBatch;
use BackedEnum;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class DashboardAnalyticsService
{
    private const ALLOWED_RANGES = ['7', '30', '90', 'month'];

    /**
     * Bangun seluruh dataset Dashboard Stok berdasarkan filter global.
     *
     * @param  array{machine?: string|null, rack?: string|null, tool_name?: string|null, customer?: string|null, range?: string|null}  $rawFilters
     * @return array<string, mixed>
     */
    public function build(array $rawFilters = [], bool $includePrice = false): array
    {
        $filters = $this->normalizeFilters($rawFilters);
        $allTools = ToolsInventory::query()->with('stations')->ordered()->get();

        $filterOptions = [
            'machines' => $this->distinctSorted($allTools, 'machine_name'),
            'racks' => $this->distinctSorted($allTools, 'rack_location'),
            'toolNames' => $this->distinctSorted($allTools, 'tools_name'),
            'customers' => $this->distinctSorted($allTools, 'customer'),
        ];

        $tools = $this->applyMasterFilters($allTools, $filters);
        $hasMasterFilter = $filters['machine'] !== ''
            || $filters['rack'] !== ''
            || $filters['tool_name'] !== ''
            || $filters['customer'] !== '';

        $toolIds = $tools->pluck('id')->all();
        $forecastMonths = $allTools->first(
            fn (ToolsInventory $tool): bool => ! empty($tool->forecast_months)
        )?->forecast_months ?? [];

        [$rangeStart, $today, $rangeDays] = $this->resolveDateWindow($filters['range']);
        $monthStart = now()->startOfMonth()->startOfDay();

        // Hitung seluruh metrik & chart berbasis master tooling
        $toolingStats = $this->buildToolingAnalytics($tools, $forecastMonths, $includePrice);

        // Ambil data operasional (transaksi, kerusakan, pemakaian)
        $txData = $this->buildTransactionAnalytics($toolIds, $hasMasterFilter, $rangeStart, $today, $rangeDays, $monthStart);
        $damageData = $this->buildDamageAnalytics($toolIds, $hasMasterFilter, $rangeStart);
        $activityTimeline = $this->buildActivityTimeline($toolIds, $hasMasterFilter);

        // Ringkasan kesehatan sistem (selalu global)
        $issues = ToolImportIssue::query()->get(['tool_id', 'status']);
        $lastOpname = StockTransaction::query()
            ->where('reference_no', 'like', 'OPN-%')
            ->latest('id')
            ->first(['reference_no', 'pic_name', 'created_at']);
        $lastUsageImport = UsageImportBatch::query()->latest('id')->first();

        $pendingDamageTotal = DamageReport::query()
            ->where('count_pending', true)
            ->when($hasMasterFilter, fn ($q) => $q->whereIn('tool_id', $toolIds ?: [0]))
            ->count();

        $overdueDamageTotal = DamageReport::query()
            ->where('count_pending', true)
            ->where('reported_at', '<=', now()->subHours(DamageReport::COUNT_OVERDUE_HOURS))
            ->when($hasMasterFilter, fn ($q) => $q->whereIn('tool_id', $toolIds ?: [0]))
            ->count();

        $reviewDamageTotal = DamageReport::query()
            ->where('needs_review', true)
            ->whereNull('reviewed_at')
            ->when($hasMasterFilter, fn ($q) => $q->whereIn('tool_id', $toolIds ?: [0]))
            ->count();

        $importIssues = [
            'total' => $issues->count(),
            'new' => $issues->where('status', ImportIssueStatus::NewHeld)->count(),
            'update' => $issues->where('status', ImportIssueStatus::UpdateHeld)->count(),
        ];

        $toolingStats['secondaryKpi']['pendingDamageCount'] = $pendingDamageTotal;
        $toolingStats['secondaryKpi']['overdueDamageCount'] = $overdueDamageTotal;
        $toolingStats['secondaryKpi']['reviewDamageCount'] = $reviewDamageTotal;
        $toolingStats['secondaryKpi']['monthInQty'] = $txData['monthSummary']['in'];
        $toolingStats['secondaryKpi']['monthOutQty'] = $txData['monthSummary']['out'];
        $toolingStats['secondaryKpi']['monthNetQty'] = $txData['monthSummary']['net'];

        return [
            'filters' => $filters,
            'filterOptions' => $filterOptions,
            'forecastMonths' => $forecastMonths,
            'lastUpdatedAt' => $allTools->max('updated_at')?->format('d/m/Y H:i'),
            'importIssues' => $importIssues,
            'healthStrip' => [
                'lastMasterUpdate' => $allTools->max('updated_at')?->format('d/m/Y H:i'),
                'lastOpname' => $lastOpname ? [
                    'referenceNo' => $lastOpname->reference_no,
                    'picName' => $lastOpname->pic_name,
                    'createdAt' => $lastOpname->created_at?->format('d/m/Y H:i'),
                ] : null,
                'lastUsageImport' => $lastUsageImport ? [
                    'batchNo' => $lastUsageImport->batch_no,
                    'label' => $lastUsageImport->label(),
                    'createdAt' => $lastUsageImport->created_at?->format('d/m/Y H:i'),
                ] : null,
                'pendingDamage' => $pendingDamageTotal,
                'overdueDamage' => $overdueDamageTotal,
                'reviewDamage' => $reviewDamageTotal,
            ],
            'kpi' => $toolingStats['kpi'],
            'secondaryKpi' => $toolingStats['secondaryKpi'],
            'priceAnalytics' => $toolingStats['priceAnalytics'],
            'stockHealthDonut' => $toolingStats['stockHealthDonut'],
            'lifeDualRing' => $toolingStats['lifeDualRing'],
            'masterMix' => $toolingStats['masterMix'],
            'locationBreakdown' => $toolingStats['locationBreakdown'],
            'riskMatrix' => $toolingStats['riskMatrix'],
            'forecastSeries' => $toolingStats['forecastSeries'],
            'safetyStockBreakdown' => $toolingStats['safetyStockBreakdown'],
            'stockFlow' => $txData['stockFlow'],
            'damagePareto' => $damageData,
            'priorityOrders' => $toolingStats['priorityOrders'],
            'lifeWatchlist' => $toolingStats['lifeWatchlist'],
            'actionResources' => $toolingStats['actionResources'],
            'activityTimeline' => $activityTimeline,
        ];
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array{machine: string, rack: string, tool_name: string, customer: string, range: string}
     */
    private function normalizeFilters(array $raw): array
    {
        $range = (string) ($raw['range'] ?? '30');

        return [
            'machine' => trim((string) ($raw['machine'] ?? '')),
            'rack' => trim((string) ($raw['rack'] ?? '')),
            'tool_name' => trim((string) ($raw['tool_name'] ?? '')),
            'customer' => trim((string) ($raw['customer'] ?? '')),
            'range' => in_array($range, self::ALLOWED_RANGES, true) ? $range : '30',
        ];
    }

    /**
     * @return array{0: Carbon, 1: Carbon, 2: int}
     */
    private function resolveDateWindow(string $range): array
    {
        $today = now()->startOfDay();

        if ($range === 'month') {
            $start = now()->startOfMonth()->startOfDay();
            $days = (int) $start->diffInDays($today) + 1;

            return [$start, $today, $days];
        }

        $days = (int) $range;

        return [$today->copy()->subDays($days - 1), $today, $days];
    }

    /**
     * @param  Collection<int, ToolsInventory>  $tools
     * @return array<int, string>
     */
    private function distinctSorted(Collection $tools, string $column): array
    {
        return $tools
            ->pluck($column)
            ->filter(fn ($value): bool => $value !== null && trim((string) $value) !== '')
            ->map(fn ($value): string => trim((string) $value))
            ->unique()
            ->sort(SORT_NATURAL | SORT_FLAG_CASE)
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, ToolsInventory>  $tools
     * @param  array{machine: string, rack: string, tool_name: string, customer: string, range: string}  $filters
     * @return Collection<int, ToolsInventory>
     */
    private function applyMasterFilters(Collection $tools, array $filters): Collection
    {
        return $tools->filter(function (ToolsInventory $tool) use ($filters): bool {
            if ($filters['machine'] !== '' && trim((string) $tool->machine_name) !== $filters['machine']) {
                return false;
            }
            if ($filters['rack'] !== '' && trim((string) $tool->rack_location) !== $filters['rack']) {
                return false;
            }
            if ($filters['tool_name'] !== '' && trim((string) $tool->tools_name) !== $filters['tool_name']) {
                return false;
            }
            if ($filters['customer'] !== '' && trim((string) $tool->customer) !== $filters['customer']) {
                return false;
            }

            return true;
        })->values();
    }

    /**
     * @param  Collection<int, ToolsInventory>  $tools
     * @param  array<int, string|null>  $forecastMonths
     * @return array<string, mixed>
     */
    private function buildToolingAnalytics(Collection $tools, array $forecastMonths, bool $includePrice = false): array
    {
        $total = $tools->count();
        $orderCount = 0;
        $secureCount = 0;
        $emptyCount = 0;
        $orderPositiveCount = 0;
        $overstockCount = 0;
        $secureNormalCount = 0;
        $shortageTotal = 0;
        $suggestedOrderTotal = 0;
        $lifeRed = 0;
        $lifeYellow = 0;
        $lifeGreen = 0;
        $lifeUntracked = 0;
        $lifeTracked = 0;
        $urgentCount = 0;
        $leadTimeSum = 0;
        $maxLeadTime = 0;

        $totalNeedA = 0.0;
        $totalSsB = 0.0;
        $totalSsC = 0.0;
        $totalSsD = 0.0;
        $totalMinE = 0;
        $totalMaxStandBy = 0;
        $totalActualStock = 0;

        $monthlyNeedSums = [0.0, 0.0, 0.0, 0.0, 0.0];
        $monthlyBalanceSums = [0.0, 0.0, 0.0, 0.0, 0.0];
        $monthlyForecastSums = [0.0, 0.0, 0.0, 0.0, 0.0];
        $minusInTwoMonths = 0;

        $racksSet = [];
        $machinesSet = [];
        $toolTypesSet = [];

        $byRack = [];
        $byMachine = [];
        $byCustomer = [];
        $toolNameCounts = [];
        $customerCounts = [];
        $riskPoints = [];
        $orderCandidates = [];
        $trackedCandidates = [];

        // Akumulator valuasi Rupiah (hanya terisi jika $includePrice === true)
        $pricedCount = 0;
        $orderPricedCount = 0;
        $suggestedOrderItemsCount = 0;
        $suggestedOrderPricedCount = 0;
        $overstockPricedCount = 0;
        $totalStockValue = 0.0;
        $totalShortageValue = 0.0;
        $totalSuggestedOrderValue = 0.0;
        $totalOverstockValue = 0.0;
        $totalMinStockValue = 0.0;
        $totalMaxStockValue = 0.0;
        $valByRack = [];
        $valByMachine = [];
        $valByToolType = [];
        $valByCustomer = [];
        $stockValueCandidates = [];
        $orderCostCandidates = [];

        foreach ($tools as $tool) {
            $calc = $tool->calculation();
            $life = $tool->lifeSummary();
            $stock = (int) $tool->current_stock;
            $minE = (int) $calc['min_stock_e'];
            $maxStandBy = (int) $calc['max_total_stand_by'];
            $status = (string) $calc['status_info'];
            $shortage = max(0, $minE - $stock);
            $suggestedOrder = max(0, $maxStandBy - $stock);
            $overstockQty = max(0, $stock - $maxStandBy);
            $leadTime = (int) $tool->lead_time_days;
            $forecastAvg = (float) ($calc['forecast_avg'] ?? 0);

            $rack = $this->cleanLabel($tool->rack_location, 'Tanpa Rak');
            $machine = $this->cleanLabel($tool->machine_name, 'Tanpa Mesin');
            $customer = $this->cleanLabel($tool->customer, 'Tanpa Customer');
            $toolType = $this->cleanLabel($tool->tools_name, 'Lainnya');

            if ($tool->rack_location) {
                $racksSet[$rack] = true;
            }
            if ($tool->machine_name) {
                $machinesSet[$machine] = true;
            }
            if ($tool->tools_name) {
                $toolTypesSet[$toolType] = true;
            }

            // Status utama (identik dengan Tabel Control Stock)
            if ($status === 'ORDER') {
                $orderCount++;
            } else {
                $secureCount++;
            }

            // 4 segmen saling lepas untuk Donut Kesehatan Stok
            if ($stock <= 0) {
                $emptyCount++;
                $segment = 'empty';
            } elseif ($status === 'ORDER') {
                $orderPositiveCount++;
                $segment = 'order';
            } elseif ($stock > $maxStandBy) {
                $overstockCount++;
                $segment = 'overstock';
            } else {
                $secureNormalCount++;
                $segment = 'secure';
            }

            $shortageTotal += $shortage;
            $suggestedOrderTotal += $suggestedOrder;
            $leadTimeSum += $leadTime;
            $maxLeadTime = max($maxLeadTime, $leadTime);

            // Valuasi Rupiah (Admin-only, selaras dengan ToolingResource)
            $hasPrice = false;
            $unitPrice = 0.0;
            $stockValue = 0.0;
            $shortageValue = 0.0;
            $suggestedOrderValue = 0.0;
            $overstockValue = 0.0;

            if ($includePrice) {
                $hasPrice = $tool->price !== null && (float) $tool->price > 0;
                $unitPrice = $hasPrice ? (float) $tool->price : 0.0;

                if ($suggestedOrder > 0) {
                    $suggestedOrderItemsCount++;
                }

                if ($hasPrice) {
                    $pricedCount++;
                    $stockValue = $stock * $unitPrice;
                    $shortageValue = $shortage * $unitPrice;
                    $suggestedOrderValue = $suggestedOrder * $unitPrice;
                    $overstockValue = $overstockQty * $unitPrice;

                    $totalStockValue += $stockValue;
                    $totalShortageValue += $shortageValue;
                    $totalSuggestedOrderValue += $suggestedOrderValue;
                    $totalOverstockValue += $overstockValue;
                    $totalMinStockValue += $minE * $unitPrice;
                    $totalMaxStockValue += $maxStandBy * $unitPrice;

                    if ($status === 'ORDER') {
                        $orderPricedCount++;
                    }
                    if ($suggestedOrder > 0) {
                        $suggestedOrderPricedCount++;
                    }
                    if ($stock > $maxStandBy) {
                        $overstockPricedCount++;
                    }

                    if ($stockValue > 0) {
                        $stockValueCandidates[] = [
                            'id' => $tool->id,
                            'tools_name_yes' => $tool->tools_name_yes,
                            'tools_name' => $tool->tools_name,
                            'rack_location' => $tool->rack_location,
                            'current_stock' => $stock,
                            'unit_price' => round($unitPrice, 2),
                            'stock_value' => round($stockValue, 2),
                        ];
                    }

                    if ($suggestedOrderValue > 0) {
                        $orderCostCandidates[] = [
                            'id' => $tool->id,
                            'tools_name_yes' => $tool->tools_name_yes,
                            'tools_name' => $tool->tools_name,
                            'rack_location' => $tool->rack_location,
                            'suggested_order_qty' => $suggestedOrder,
                            'unit_price' => round($unitPrice, 2),
                            'suggested_order_value' => round($suggestedOrderValue, 2),
                        ];
                    }
                }

                $this->accumulateValuationGroup($valByRack, $rack, $stockValue, $suggestedOrderValue, $shortageValue, $hasPrice);
                $this->accumulateValuationGroup($valByMachine, $machine, $stockValue, $suggestedOrderValue, $shortageValue, $hasPrice);
                $this->accumulateValuationGroup($valByToolType, $toolType, $stockValue, $suggestedOrderValue, $shortageValue, $hasPrice);
                $this->accumulateValuationGroup($valByCustomer, $customer, $stockValue, $suggestedOrderValue, $shortageValue, $hasPrice);
            }

            // Safety stock breakdown (Excel AC..AH)
            $totalNeedA += (float) ($calc['tooling_need_a'] ?? 0);
            $totalSsB += (float) ($calc['safety_stock_lead_time_b'] ?? 0);
            $totalSsC += (float) ($calc['safety_stock_fluct_c'] ?? 0);
            $totalSsD += (float) ($calc['safety_stock_add_d'] ?? 0);
            $totalMinE += $minE;
            $totalMaxStandBy += $maxStandBy;
            $totalActualStock += $stock;

            // Proyeksi 5 bulan (Excel S..W, X..AB, dan forecasts)
            $mNeed = array_values($calc['monthly_need'] ?? []);
            $mBalance = array_values($calc['monthly_balance'] ?? []);
            $mForecast = array_values($calc['forecasts'] ?? []);
            for ($i = 0; $i < 5; $i++) {
                $monthlyNeedSums[$i] += (float) ($mNeed[$i] ?? 0);
                $monthlyBalanceSums[$i] += (float) ($mBalance[$i] ?? 0);
                $monthlyForecastSums[$i] += (float) ($mForecast[$i] ?? 0);
            }
            if ((float) ($mBalance[0] ?? 0) < 0 || (float) ($mBalance[1] ?? 0) < 0) {
                $minusInTwoMonths++;
            }

            // Life Time
            $lifeLevel = (string) $life['life_level'];
            if ($life['life_tracked']) {
                $lifeTracked++;
                if ($lifeLevel === 'red') {
                    $lifeRed++;
                } elseif ($lifeLevel === 'yellow') {
                    $lifeYellow++;
                } else {
                    $lifeGreen++;
                }

                $worstStation = $this->worstStationCode($tool);
                $trackedCandidates[] = [
                    'tool' => $tool,
                    'id' => $tool->id,
                    'tools_name_yes' => $tool->tools_name_yes,
                    'tools_name' => $tool->tools_name,
                    'machine_name' => $tool->machine_name,
                    'rack_location' => $tool->rack_location,
                    'life_used' => (int) $life['life_used'],
                    'life_time' => (int) $tool->life_time,
                    'life_remaining' => (int) $life['life_remaining'],
                    'life_usage_percent' => (float) $life['life_usage_percent'],
                    'life_level' => $lifeLevel,
                    'life_status' => (string) $life['life_status'],
                    'stations_count' => $tool->relationLoaded('stations') ? $tool->stations->count() : 0,
                    'life_station' => $worstStation,
                ];
            } else {
                $lifeUntracked++;
            }

            if ($status === 'ORDER' && $life['life_status'] === 'ORDER') {
                $urgentCount++;
            }

            // Agregasi lokasi (Rak, Mesin, Customer)
            $this->accumulateGroup($byRack, $rack, $segment, $shortage);
            $this->accumulateGroup($byMachine, $machine, $segment, $shortage);
            $this->accumulateGroup($byCustomer, $customer, $segment, $shortage);

            $toolNameCounts[$toolType] = ($toolNameCounts[$toolType] ?? 0) + 1;
            $customerCounts[$customer] = ($customerCounts[$customer] ?? 0) + 1;

            // Titik Risk Matrix (Lead Time vs % Kecukupan Stok)
            $rawCoverage = $minE > 0
                ? round(($stock / $minE) * 100, 1)
                : ($stock > 0 ? 200.0 : 0.0);

            $riskPoints[] = [
                'id' => $tool->id,
                'name' => $tool->tools_name_yes,
                'toolsName' => $tool->tools_name,
                'rack' => $rack,
                'leadTime' => $leadTime,
                'coveragePct' => min(220.0, $rawCoverage),
                'realCoveragePct' => $rawCoverage,
                'forecastAvg' => round($forecastAvg, 0),
                'stock' => $stock,
                'minStock' => $minE,
                'shortage' => $shortage,
                'segment' => $segment,
            ];

            // Kandidat Top 10 Prioritas Order
            if ($status === 'ORDER' || $shortage > 0 || $stock <= 0) {
                $priorityScore = ($status === 'ORDER' && $life['life_status'] === 'ORDER' ? 100000 : 0)
                    + ($stock <= 0 ? 50000 : 0)
                    + ($shortage * 100)
                    + ($suggestedOrder * 10)
                    + $leadTime;

                $orderRow = [
                    'tool' => $tool,
                    'score' => $priorityScore,
                    'id' => $tool->id,
                    'tools_name_yes' => $tool->tools_name_yes,
                    'tools_name' => $tool->tools_name,
                    'machine_name' => $tool->machine_name,
                    'rack_location' => $tool->rack_location,
                    'current_stock' => $stock,
                    'min_stock_e' => $minE,
                    'max_total_stand_by' => $maxStandBy,
                    'shortage_qty' => $shortage,
                    'suggested_order_qty' => $suggestedOrder,
                    'lead_time_days' => $leadTime,
                    'life_status' => (string) $life['life_status'],
                    'is_empty' => $stock <= 0,
                ];

                if ($includePrice) {
                    $orderRow['unit_price'] = $hasPrice ? round($unitPrice, 2) : null;
                    $orderRow['shortage_value'] = $hasPrice ? round($shortageValue, 2) : null;
                    $orderRow['suggested_order_value'] = $hasPrice ? round($suggestedOrderValue, 2) : null;
                }

                $orderCandidates[] = $orderRow;
            }
        }

        // Finalisasi analitik valuasi Rupiah (Admin-only)
        $priceAnalytics = null;
        if ($includePrice) {
            usort($stockValueCandidates, fn (array $a, array $b): int => $b['stock_value'] <=> $a['stock_value']);
            $topValueItems = array_map(
                static function (array $item) use ($totalStockValue): array {
                    $item['share_pct'] = $totalStockValue > 0
                        ? round(($item['stock_value'] / $totalStockValue) * 100, 1)
                        : 0.0;

                    return $item;
                },
                array_slice($stockValueCandidates, 0, 8)
            );

            usort($orderCostCandidates, fn (array $a, array $b): int => $b['suggested_order_value'] <=> $a['suggested_order_value']);
            $topOrderCostItems = array_map(
                static function (array $item) use ($totalSuggestedOrderValue): array {
                    $item['share_pct'] = $totalSuggestedOrderValue > 0
                        ? round(($item['suggested_order_value'] / $totalSuggestedOrderValue) * 100, 1)
                        : 0.0;

                    return $item;
                },
                array_slice($orderCostCandidates, 0, 8)
            );

            $priceAnalytics = [
                'hasData' => $pricedCount > 0,
                'coverage' => [
                    'total' => $total,
                    'pricedCount' => $pricedCount,
                    'unpricedCount' => $total - $pricedCount,
                    'pricedPct' => $total > 0 ? (int) round(($pricedCount / $total) * 100) : 0,
                    'orderCount' => $orderCount,
                    'orderPricedCount' => $orderPricedCount,
                    'suggestedOrderItemsCount' => $suggestedOrderItemsCount,
                    'suggestedOrderPricedCount' => $suggestedOrderPricedCount,
                    'overstockItemsCount' => $overstockCount,
                    'overstockPricedCount' => $overstockPricedCount,
                ],
                'summary' => [
                    'totalStockValue' => round($totalStockValue, 2),
                    'totalShortageValue' => round($totalShortageValue, 2),
                    'totalSuggestedOrderValue' => round($totalSuggestedOrderValue, 2),
                    'totalOverstockValue' => round($totalOverstockValue, 2),
                    'totalMinStockValue' => round($totalMinStockValue, 2),
                    'totalMaxStockValue' => round($totalMaxStockValue, 2),
                ],
                'byGroup' => [
                    'rack' => $this->finalizeValuationGroup($valByRack, 10),
                    'machine' => $this->finalizeValuationGroup($valByMachine, 10),
                    'toolType' => $this->finalizeValuationGroup($valByToolType, 10),
                    'customer' => $this->finalizeValuationGroup($valByCustomer, 10),
                ],
                'topValueItems' => $topValueItems,
                'topOrderCostItems' => $topOrderCostItems,
            ];
        }

        // Sort & ambil Top 10 Prioritas Order dan Top 8 Watchlist Life Time
        usort($orderCandidates, fn (array $a, array $b): int => $b['score'] <=> $a['score']);
        $topOrders = array_slice($orderCandidates, 0, 10);

        usort($trackedCandidates, fn (array $a, array $b): int => $b['life_usage_percent'] <=> $a['life_usage_percent']);
        $topWatchlist = array_slice($trackedCandidates, 0, 8);

        // Siapkan resource ringan HANYA untuk item di modal cepat (Top 10 + Watchlist)
        $actionResources = [];
        foreach (array_merge($topOrders, $topWatchlist) as $item) {
            /** @var ToolsInventory $model */
            $model = $item['tool'];
            if (! isset($actionResources[$model->id])) {
                $actionResources[$model->id] = (new ToolingResource($model))->resolve();
            }
        }

        $priorityOrders = array_map(static function (array $item): array {
            unset($item['tool'], $item['score']);

            return $item;
        }, $topOrders);

        $lifeWatchlist = array_map(static function (array $item): array {
            unset($item['tool']);

            return $item;
        }, $topWatchlist);

        // Susun forecast series 5 bulan + highlight bulan puncak
        $forecastSeries = [];
        $peakIndex = 0;
        $peakNeed = -1.0;
        for ($i = 0; $i < 5; $i++) {
            $need = round($monthlyNeedSums[$i], 1);
            if ($need > $peakNeed) {
                $peakNeed = $need;
                $peakIndex = $i;
            }
            $forecastSeries[] = [
                'index' => $i,
                'monthRaw' => $forecastMonths[$i] ?? null,
                'need' => $need,
                'balance' => round($monthlyBalanceSums[$i], 1),
                'forecastQty' => round($monthlyForecastSums[$i], 0),
            ];
        }

        $avgLeadTime = $total > 0 ? round($leadTimeSum / $total, 1) : 0.0;
        $riskThresholdDays = $avgLeadTime > 0 ? max(1, (int) round($avgLeadTime)) : 14;
        $criticalRiskCount = count(array_filter(
            $riskPoints,
            fn (array $p): bool => $p['coveragePct'] < 100 && $p['leadTime'] >= $riskThresholdDays
        ));

        return [
            'kpi' => [
                'total' => $total,
                'order' => $orderCount,
                'secure' => $secureCount,
                'empty' => $emptyCount,
                'shortage' => $shortageTotal,
                'lifeRed' => $lifeRed,
                'lifeYellow' => $lifeYellow,
                'lifeGreen' => $lifeGreen,
                'lifeTracked' => $lifeTracked,
                'urgent' => $urgentCount,
                'racksCount' => count($racksSet),
                'machinesCount' => count($machinesSet),
                'toolTypesCount' => count($toolTypesSet),
            ],
            'secondaryKpi' => [
                'suggestedOrderTotal' => $suggestedOrderTotal,
                'overstockCount' => $overstockCount,
                'avgLeadTime' => $avgLeadTime,
                'pendingDamageCount' => 0,
                'overdueDamageCount' => 0,
                'reviewDamageCount' => 0,
                'monthInQty' => 0,
                'monthOutQty' => 0,
                'monthNetQty' => 0,
            ],
            'priceAnalytics' => $priceAnalytics,
            'stockHealthDonut' => [
                'total' => $total,
                'secureRate' => $total > 0 ? (int) round(($secureCount / $total) * 100) : 0,
                'items' => [
                    ['key' => 'empty', 'name' => 'Stok 0 (Kosong)', 'value' => $emptyCount, 'color' => '#dc2626', 'href' => '/control-stock?empty=1'],
                    ['key' => 'order', 'name' => 'ORDER (> 0)', 'value' => $orderPositiveCount, 'color' => '#f97316', 'href' => '/control-stock?status=ORDER'],
                    ['key' => 'secure', 'name' => 'SECURE Normal', 'value' => $secureNormalCount, 'color' => '#059669', 'href' => '/control-stock?status=SECURE'],
                    ['key' => 'overstock', 'name' => 'Overstock (> Max)', 'value' => $overstockCount, 'color' => '#2563eb', 'href' => '/control-stock?status=SECURE'],
                ],
            ],
            'lifeDualRing' => [
                'total' => $total,
                'tracked' => $lifeTracked,
                'untracked' => $lifeUntracked,
                'outer' => [
                    ['key' => 'tracked', 'name' => 'Dilacak', 'value' => $lifeTracked, 'color' => '#2563eb', 'href' => '/control-stock'],
                    ['key' => 'untracked', 'name' => 'Belum dilacak', 'value' => $lifeUntracked, 'color' => '#cbd5e1', 'href' => '/control-stock?life=none'],
                ],
                'inner' => [
                    ['key' => 'green', 'name' => '< 50%', 'value' => $lifeGreen, 'color' => '#059669', 'href' => '/control-stock?life=green'],
                    ['key' => 'yellow', 'name' => '50–79%', 'value' => $lifeYellow, 'color' => '#f59e0b', 'href' => '/control-stock?life=yellow'],
                    ['key' => 'red', 'name' => '≥ 80% (ORDER)', 'value' => $lifeRed, 'color' => '#dc2626', 'href' => '/control-stock?life=red'],
                ],
            ],
            'masterMix' => [
                'toolTypes' => $this->topWithOthers($toolNameCounts, 5),
                'customers' => $this->topWithOthers($customerCounts, 5),
            ],
            'locationBreakdown' => [
                'rack' => $this->finalizeGroupBreakdown($byRack, 12),
                'machine' => $this->finalizeGroupBreakdown($byMachine, 12),
                'customer' => $this->finalizeGroupBreakdown($byCustomer, 12),
            ],
            'riskMatrix' => [
                'points' => $riskPoints,
                'avgLeadTime' => $avgLeadTime,
                'riskThresholdDays' => $riskThresholdDays,
                'xMax' => max($maxLeadTime + 4, $riskThresholdDays + 6, 15),
                'criticalCount' => $criticalRiskCount,
            ],
            'forecastSeries' => [
                'items' => $forecastSeries,
                'peakIndex' => $peakNeed > 0 ? $peakIndex : null,
                'minusInTwoMonths' => $minusInTwoMonths,
                'hasData' => array_sum($monthlyNeedSums) > 0 || array_sum($monthlyForecastSums) > 0,
            ],
            'safetyStockBreakdown' => [
                'components' => [
                    'needA' => round($totalNeedA, 1),
                    'ssB' => round($totalSsB, 1),
                    'ssC' => round($totalSsC, 1),
                    'ssD' => round($totalSsD, 1),
                ],
                'totals' => [
                    'minStockE' => $totalMinE,
                    'actualStock' => $totalActualStock,
                    'maxStandBy' => $totalMaxStandBy,
                ],
            ],
            'priorityOrders' => $priorityOrders,
            'lifeWatchlist' => $lifeWatchlist,
            'actionResources' => $actionResources,
        ];
    }

    /**
     * @param  array<int, int>  $toolIds
     * @return array<string, mixed>
     */
    private function buildTransactionAnalytics(
        array $toolIds,
        bool $hasMasterFilter,
        Carbon $rangeStart,
        Carbon $today,
        int $rangeDays,
        Carbon $monthStart
    ): array {
        $emptySeries = [];
        for ($i = 0; $i < $rangeDays; $i++) {
            $d = $rangeStart->copy()->addDays($i);
            $emptySeries[$d->format('Y-m-d')] = [
                'date' => $d->format('Y-m-d'),
                'label' => $d->format('d/m'),
                'in' => 0,
                'out' => 0,
                'adjust' => 0,
                'net' => 0,
                'count' => 0,
            ];
        }

        if ($hasMasterFilter && empty($toolIds)) {
            return [
                'monthSummary' => ['in' => 0, 'out' => 0, 'net' => 0],
                'stockFlow' => [
                    'series' => array_values($emptySeries),
                    'summary' => ['in' => 0, 'out' => 0, 'adjust' => 0, 'net' => 0, 'count' => 0],
                    'fastMoving' => [],
                    'hasData' => false,
                ],
            ];
        }

        $queryStart = $rangeStart->lt($monthStart) ? $rangeStart : $monthStart;

        $rows = StockTransaction::query()
            ->with('tool:id,tools_name_yes,tools_name')
            ->when($hasMasterFilter, fn ($q) => $q->whereIn('tool_id', $toolIds))
            ->whereRaw('COALESCE(transaction_date, CAST(created_at AS DATE)) >= ?', [$queryStart->toDateString()])
            ->orderBy('id')
            ->get(['id', 'tool_id', 'type', 'transaction_date', 'qty_change', 'created_at']);

        $monthIn = 0;
        $monthOut = 0;
        $monthNet = 0;
        $rangeIn = 0;
        $rangeOut = 0;
        $rangeAdjust = 0;
        $rangeNet = 0;
        $rangeCount = 0;
        $outByTool = [];

        foreach ($rows as $tx) {
            $dateStr = ($tx->transaction_date ?? $tx->created_at)?->format('Y-m-d');
            if (! $dateStr) {
                continue;
            }

            $type = $this->enumCode($tx->type);
            $qtyChange = (int) $tx->qty_change;
            $absQty = abs($qtyChange);
            $isIn = $type === 'IN';
            $isOut = $type === 'OUT' || $type === 'DAMAGE_REPLACEMENT';

            if ($dateStr >= $monthStart->toDateString()) {
                if ($isIn) {
                    $monthIn += $absQty;
                } elseif ($isOut) {
                    $monthOut += $absQty;
                }
                $monthNet += $qtyChange;
            }

            if (isset($emptySeries[$dateStr])) {
                if ($isIn) {
                    $emptySeries[$dateStr]['in'] += $absQty;
                    $rangeIn += $absQty;
                } elseif ($isOut) {
                    $emptySeries[$dateStr]['out'] += $absQty;
                    $rangeOut += $absQty;

                    $tid = (int) $tx->tool_id;
                    if (! isset($outByTool[$tid])) {
                        $outByTool[$tid] = [
                            'id' => $tid,
                            'name' => $tx->tool?->tools_name_yes ?? "Tool #{$tid}",
                            'toolsName' => $tx->tool?->tools_name ?? '',
                            'qty' => 0,
                        ];
                    }
                    $outByTool[$tid]['qty'] += $absQty;
                } else {
                    $emptySeries[$dateStr]['adjust'] += $qtyChange;
                    $rangeAdjust += $qtyChange;
                }

                $emptySeries[$dateStr]['net'] += $qtyChange;
                $emptySeries[$dateStr]['count'] += 1;
                $rangeNet += $qtyChange;
                $rangeCount++;
            }
        }

        usort($outByTool, fn (array $a, array $b): int => $b['qty'] <=> $a['qty']);

        return [
            'monthSummary' => ['in' => $monthIn, 'out' => $monthOut, 'net' => $monthNet],
            'stockFlow' => [
                'series' => array_values($emptySeries),
                'summary' => [
                    'in' => $rangeIn,
                    'out' => $rangeOut,
                    'adjust' => $rangeAdjust,
                    'net' => $rangeNet,
                    'count' => $rangeCount,
                ],
                'fastMoving' => array_slice(array_values($outByTool), 0, 3),
                'hasData' => $rangeCount > 0,
            ],
        ];
    }

    /**
     * @param  array<int, int>  $toolIds
     * @return array<string, mixed>
     */
    private function buildDamageAnalytics(array $toolIds, bool $hasMasterFilter, Carbon $rangeStart): array
    {
        if ($hasMasterFilter && empty($toolIds)) {
            return [
                'totalReports' => 0,
                'totalReplacedQty' => 0,
                'items' => [],
                'topTools' => [],
                'topOperators' => [],
                'hasData' => false,
            ];
        }

        $reports = DamageReport::query()
            ->with('tool:id,tools_name_yes,tools_name,machine_name')
            ->when($hasMasterFilter, fn ($q) => $q->whereIn('tool_id', $toolIds))
            ->where('reported_at', '>=', $rangeStart)
            ->get(['id', 'tool_id', 'operator_name', 'qty_replaced', 'damage_reason', 'reported_at']);

        $byReason = [];
        $byTool = [];
        $byOperator = [];
        $totalReplaced = 0;

        foreach ($reports as $report) {
            $reason = $this->enumInfo($report->damage_reason);
            $code = $reason['code'] !== '' ? $reason['code'] : 'LAINNYA';
            if (! isset($byReason[$code])) {
                $byReason[$code] = [
                    'code' => $code,
                    'label' => $reason['label'] !== '' ? $reason['label'] : $code,
                    'count' => 0,
                    'qty' => 0,
                ];
            }
            $byReason[$code]['count'] += 1;
            $byReason[$code]['qty'] += (int) $report->qty_replaced;
            $totalReplaced += (int) $report->qty_replaced;

            $tid = (int) $report->tool_id;
            if (! isset($byTool[$tid])) {
                $byTool[$tid] = [
                    'id' => $tid,
                    'name' => $report->tool?->tools_name_yes ?? "Tool #{$tid}",
                    'machine' => $report->tool?->machine_name ?? '—',
                    'count' => 0,
                ];
            }
            $byTool[$tid]['count'] += 1;

            $operator = $this->cleanLabel($report->operator_name, 'Tidak diketahui');
            $byOperator[$operator] = ($byOperator[$operator] ?? 0) + 1;
        }

        usort($byReason, fn (array $a, array $b): int => $b['count'] <=> $a['count']);
        $totalReports = $reports->count();
        $running = 0;
        $paretoItems = array_map(function (array $row) use ($totalReports, &$running): array {
            $running += $row['count'];
            $row['cumulativePct'] = $totalReports > 0 ? round(($running / $totalReports) * 100, 1) : 0.0;

            return $row;
        }, $byReason);

        usort($byTool, fn (array $a, array $b): int => $b['count'] <=> $a['count']);
        arsort($byOperator);

        $topOperators = [];
        foreach (array_slice($byOperator, 0, 4, true) as $name => $count) {
            $topOperators[] = ['name' => $name, 'count' => $count];
        }

        return [
            'totalReports' => $totalReports,
            'totalReplacedQty' => $totalReplaced,
            'items' => $paretoItems,
            'topTools' => array_slice(array_values($byTool), 0, 5),
            'topOperators' => $topOperators,
            'hasData' => $totalReports > 0,
        ];
    }

    /**
     * @param  array<int, int>  $toolIds
     * @return array<int, array<string, mixed>>
     */
    private function buildActivityTimeline(array $toolIds, bool $hasMasterFilter): array
    {
        if ($hasMasterFilter && empty($toolIds)) {
            return [];
        }

        $events = [];

        $txs = StockTransaction::query()
            ->with('tool:id,tools_name_yes')
            ->when($hasMasterFilter, fn ($q) => $q->whereIn('tool_id', $toolIds))
            ->latest('id')
            ->limit(6)
            ->get(['id', 'tool_id', 'type', 'qty_change', 'reference_no', 'pic_name', 'created_at']);

        foreach ($txs as $tx) {
            $type = $this->enumCode($tx->type);
            $qty = (int) $tx->qty_change;
            $events[] = [
                'uid' => "tx-{$tx->id}",
                'kind' => match ($type) {
                    'IN' => 'in',
                    'OUT' => 'out',
                    'DAMAGE_REPLACEMENT' => 'damage',
                    default => 'opname',
                },
                'badge' => match ($type) {
                    'IN' => 'IN',
                    'OUT' => 'OUT',
                    'DAMAGE_REPLACEMENT' => 'GANTI',
                    default => 'OPN',
                },
                'toolId' => $tx->tool_id,
                'toolName' => $tx->tool?->tools_name_yes ?? "Tool #{$tx->tool_id}",
                'detail' => ($qty > 0 ? "+{$qty}" : (string) $qty).' pcs'.($tx->reference_no ? " · {$tx->reference_no}" : ''),
                'actor' => $this->cleanLabel($tx->pic_name, 'Sistem'),
                'timeIso' => $tx->created_at?->toIso8601String(),
                'sortTs' => $tx->created_at?->getTimestamp() ?? 0,
            ];
        }

        $damages = DamageReport::query()
            ->with('tool:id,tools_name_yes')
            ->when($hasMasterFilter, fn ($q) => $q->whereIn('tool_id', $toolIds))
            ->latest('reported_at')
            ->limit(5)
            ->get(['id', 'tool_id', 'report_no', 'operator_name', 'qty_replaced', 'damage_reason', 'reported_at']);

        foreach ($damages as $report) {
            $reason = $this->enumInfo($report->damage_reason);
            $events[] = [
                'uid' => "dmg-{$report->id}",
                'kind' => 'damage',
                'badge' => 'RUSAK',
                'toolId' => $report->tool_id,
                'toolName' => $report->tool?->tools_name_yes ?? "Tool #{$report->tool_id}",
                'detail' => "{$report->qty_replaced} pcs · {$reason['label']}",
                'actor' => $this->cleanLabel($report->operator_name, 'Operator'),
                'timeIso' => $report->reported_at?->toIso8601String(),
                'sortTs' => $report->reported_at?->getTimestamp() ?? 0,
            ];
        }

        $usages = ToolUsageLog::query()
            ->active()
            ->with('tool:id,tools_name_yes')
            ->when($hasMasterFilter, fn ($q) => $q->whereIn('tool_id', $toolIds))
            ->latest('id')
            ->limit(5)
            ->get(['id', 'tool_id', 'type', 'qty', 'pic_name', 'created_at', 'usage_date']);

        foreach ($usages as $log) {
            $type = $this->enumCode($log->type);
            $ts = $log->created_at ?? $log->usage_date;
            $events[] = [
                'uid' => "usg-{$log->id}",
                'kind' => 'usage',
                'badge' => $type === 'RESET' ? 'RESET' : 'LIFE',
                'toolId' => $log->tool_id,
                'toolName' => $log->tool?->tools_name_yes ?? "Tool #{$log->tool_id}",
                'detail' => ($type === 'RESET' ? 'Reset siklus' : number_format((int) $log->qty, 0, ',', '.').' shot'),
                'actor' => $this->cleanLabel($log->pic_name, 'PIC'),
                'timeIso' => $ts?->toIso8601String(),
                'sortTs' => $ts?->getTimestamp() ?? 0,
            ];
        }

        usort($events, fn (array $a, array $b): int => $b['sortTs'] <=> $a['sortTs']);

        return array_map(static function (array $event): array {
            unset($event['sortTs']);

            return $event;
        }, array_slice($events, 0, 10));
    }

    /**
     * @param  array<string, array<string, mixed>>  $bucket
     */
    private function accumulateGroup(array &$bucket, string $key, string $segment, int $shortage): void
    {
        if (! isset($bucket[$key])) {
            $bucket[$key] = [
                'name' => $key,
                'empty' => 0,
                'order' => 0,
                'secure' => 0,
                'overstock' => 0,
                'total' => 0,
                'shortage' => 0,
            ];
        }

        $bucket[$key][$segment] += 1;
        $bucket[$key]['total'] += 1;
        $bucket[$key]['shortage'] += $shortage;
    }

    /**
     * @param  array<string, array<string, mixed>>  $bucket
     */
    private function accumulateValuationGroup(
        array &$bucket,
        string $key,
        float $stockValue,
        float $orderValue,
        float $shortageValue,
        bool $hasPrice
    ): void {
        if (! isset($bucket[$key])) {
            $bucket[$key] = [
                'name' => $key,
                'stockValue' => 0.0,
                'orderValue' => 0.0,
                'shortageValue' => 0.0,
                'count' => 0,
                'pricedCount' => 0,
            ];
        }

        $bucket[$key]['stockValue'] += $stockValue;
        $bucket[$key]['orderValue'] += $orderValue;
        $bucket[$key]['shortageValue'] += $shortageValue;
        $bucket[$key]['count'] += 1;
        if ($hasPrice) {
            $bucket[$key]['pricedCount'] += 1;
        }
    }

    /**
     * @param  array<string, array<string, mixed>>  $bucket
     * @return array<int, array<string, mixed>>
     */
    private function finalizeValuationGroup(array $bucket, int $limit): array
    {
        $rows = array_values($bucket);
        usort(
            $rows,
            fn (array $a, array $b): int => ($b['stockValue'] + $b['orderValue']) <=> ($a['stockValue'] + $a['orderValue'])
                ?: strcmp((string) $a['name'], (string) $b['name'])
        );

        return array_map(static fn (array $row): array => [
            'name' => $row['name'],
            'stockValue' => round((float) $row['stockValue'], 2),
            'orderValue' => round((float) $row['orderValue'], 2),
            'shortageValue' => round((float) $row['shortageValue'], 2),
            'count' => (int) $row['count'],
            'pricedCount' => (int) $row['pricedCount'],
        ], array_slice($rows, 0, $limit));
    }

    /**
     * @param  array<string, array<string, mixed>>  $bucket
     * @return array<int, array<string, mixed>>
     */
    private function finalizeGroupBreakdown(array $bucket, int $limit): array
    {
        $rows = array_values($bucket);
        usort($rows, fn (array $a, array $b): int => ($b['empty'] + $b['order']) <=> ($a['empty'] + $a['order'])
            ?: $b['total'] <=> $a['total']
            ?: strcmp((string) $a['name'], (string) $b['name']));

        return array_map(static function (array $row): array {
            $total = max(1, (int) $row['total']);
            $row['securePct'] = (int) round((($row['secure'] + $row['overstock']) / $total) * 100);

            return $row;
        }, array_slice($rows, 0, $limit));
    }

    /**
     * @param  array<string, int>  $counts
     * @return array<int, array{name: string, value: int, color: string}>
     */
    private function topWithOthers(array $counts, int $topLimit): array
    {
        $palette = ['#2563eb', '#059669', '#f59e0b', '#7c3aed', '#0891b2', '#94a3b8'];
        arsort($counts);

        $result = [];
        $others = 0;
        $i = 0;

        foreach ($counts as $name => $count) {
            if ($i < $topLimit) {
                $result[] = [
                    'name' => $name,
                    'value' => $count,
                    'color' => $palette[$i],
                ];
            } else {
                $others += $count;
            }
            $i++;
        }

        if ($others > 0) {
            $result[] = [
                'name' => 'Lainnya',
                'value' => $others,
                'color' => $palette[5],
            ];
        }

        return $result;
    }

    private function worstStationCode(ToolsInventory $tool): ?string
    {
        if (! $tool->relationLoaded('stations') || $tool->stations->count() < 2) {
            return null;
        }

        return $tool->stations
            ->filter(fn ($station): bool => method_exists($station, 'isLifeTracked') && $station->isLifeTracked())
            ->sortByDesc('life_used')
            ->first()?->code;
    }

    private function cleanLabel(mixed $value, string $fallback): string
    {
        $trimmed = trim((string) ($value ?? ''));

        return $trimmed !== '' ? $trimmed : $fallback;
    }

    private function enumCode(mixed $value): string
    {
        return $value instanceof BackedEnum ? (string) $value->value : (string) $value;
    }

    /**
     * @return array{code: string, label: string}
     */
    private function enumInfo(mixed $value): array
    {
        $code = $this->enumCode($value);
        $label = (is_object($value) && method_exists($value, 'label'))
            ? (string) $value->label()
            : $code;

        return ['code' => $code, 'label' => $label];
    }
}