import { Link, router } from '@inertiajs/react';
import {
    Activity,
    AlertCircle,
    ArrowDownToLine,
    ArrowLeftRight,
    ArrowUpFromLine,
    Banknote,
    Boxes,
    CheckCircle2,
    Clock,
    Coins,
    Download,
    Eye,
    FileSpreadsheet,
    FileWarning,
    Filter,
    Gauge,
    Hourglass,
    PackageX,
    RotateCcw,
    ShieldAlert,
    ShieldCheck,
    ShoppingCart,
    Timer,
    TriangleAlert,
    Wallet,
    Wrench,
} from 'lucide-react';
import { useCallback, useMemo, useState } from 'react';
import {
    ChartCard,
    ChartEmptyState,
    DamageParetoChart,
    FlowComposedChart,
    ForecastComposedChart,
    LifeTimeDualRing,
    LocationStackedBar,
    MasterMixPie,
    RiskScatterMatrix,
    SafetyStockBreakdown,
    StockHealthDonut,
    TopValuationItemsCard,
    ValuationByGroupBar,
} from '@/Components/DashboardCharts';
import LifeBar from '@/Components/LifeBar';
import Modal from '@/Components/Modal';
import TransactionForm from '@/Components/TransactionForm';
import UsageForm from '@/Components/UsageForm';
import { Button, Card, cn } from '@/Components/ui';
import AppLayout from '@/Layouts/AppLayout';
import { formatInt, formatNumber, formatRupiah, monthLabels, percent } from '@/lib/format';
import { LIFE_TONES, lifeOf } from '@/lib/life';

const RANGE_OPTIONS = [
    { value: '7', label: '7 Hari' },
    { value: '30', label: '30 Hari' },
    { value: '90', label: '90 Hari' },
    { value: 'month', label: 'Bulan Ini' },
];

const KPI_TONES = {
    blue: { accent: 'border-t-blue-600', iconBg: 'bg-blue-50 text-blue-600', bar: 'bg-blue-600', value: 'text-slate-900' },
    red: { accent: 'border-t-red-600', iconBg: 'bg-red-50 text-red-600', bar: 'bg-red-600', value: 'text-red-700' },
    emerald: { accent: 'border-t-emerald-600', iconBg: 'bg-emerald-50 text-emerald-600', bar: 'bg-emerald-600', value: 'text-emerald-700' },
    amber: { accent: 'border-t-amber-500', iconBg: 'bg-amber-50 text-amber-600', bar: 'bg-amber-500', value: 'text-amber-700' },
};

const ACTIVITY_STYLES = {
    in: { bg: 'bg-emerald-50 text-emerald-700 ring-emerald-200', icon: ArrowDownToLine },
    out: { bg: 'bg-slate-100 text-slate-700 ring-slate-200', icon: ArrowUpFromLine },
    damage: { bg: 'bg-red-50 text-red-700 ring-red-200', icon: Wrench },
    opname: { bg: 'bg-blue-50 text-blue-700 ring-blue-200', icon: FileSpreadsheet },
    usage: { bg: 'bg-indigo-50 text-indigo-700 ring-indigo-200', icon: Gauge },
};

function formatRelativeTime(iso) {
    if (!iso) return '—';
    const date = new Date(iso);
    const diffSec = Math.floor((Date.now() - date.getTime()) / 1000);
    if (Number.isNaN(diffSec) || diffSec < 0) return 'baru saja';
    if (diffSec < 60) return 'baru saja';
    if (diffSec < 3600) return `${Math.floor(diffSec / 60)} mnt lalu`;
    if (diffSec < 86400) return `${Math.floor(diffSec / 3600)} jam lalu`;
    if (diffSec < 604800) return `${Math.floor(diffSec / 86400)} hari lalu`;

    return date.toLocaleDateString('id-ID', { day: '2-digit', month: '2-digit' });
}

export default function Dashboard({
    filters = { machine: '', rack: '', tool_name: '', customer: '', range: '30' },
    filterOptions = { machines: [], racks: [], toolNames: [], customers: [] },
    forecastMonths = [],
    lastUpdatedAt,
    importIssues = { total: 0, new: 0, update: 0 },
    healthStrip = {},
    kpi = {},
    secondaryKpi = {},
    priceAnalytics = null,
    stockHealthDonut = {},
    lifeDualRing = {},
    masterMix = {},
    locationBreakdown = {},
    riskMatrix = {},
    forecastSeries = {},
    safetyStockBreakdown = {},
    stockFlow = {},
    damagePareto = {},
    priorityOrders = [],
    lifeWatchlist = [],
    actionResources = {},
    activityTimeline = [],
}) {
    const [transaction, setTransaction] = useState(null);
    const months = useMemo(() => monthLabels(forecastMonths), [forecastMonths]);
    const rangeLabel = RANGE_OPTIONS.find((opt) => opt.value === filters.range)?.label ?? '30 Hari';

    const hasActiveFilter = Boolean(
        filters.machine || filters.rack || filters.tool_name || filters.customer || filters.range !== '30',
    );

    const applyFilter = useCallback(
        (patch) => {
            const next = { ...filters, ...patch };
            const params = {};
            if (next.machine) params.machine = next.machine;
            if (next.rack) params.rack = next.rack;
            if (next.tool_name) params.tool_name = next.tool_name;
            if (next.customer) params.customer = next.customer;
            if (next.range && next.range !== '30') params.range = next.range;

            router.get('/', params, {
                preserveState: true,
                preserveScroll: true,
                replace: true,
            });
        },
        [filters],
    );

    const resetFilters = () => {
        router.get('/', {}, { preserveState: true, preserveScroll: true, replace: true });
    };

    const selectedTool = transaction ? actionResources[transaction.toolId] : null;
    const closeTransaction = useCallback(() => setTransaction(null), []);

    return (
        <AppLayout
            title="Live Stock Control Dashboard"
            subtitle={`Forecast ${months[0]} – ${months[4]} (rata-rata bulan ke-1 s.d. ke-5)${lastUpdatedAt ? ` · Master diperbarui ${lastUpdatedAt}` : ''}`}
            actions={
                <>
                    <Button as="a" href="/sync/control-stock-export" variant="outline" size="sm" className="min-h-10 sm:min-h-0">
                        <Download className="size-4" /> Export Excel
                    </Button>
                    <Button as={Link} href="/tool-usages" variant="outline" size="sm" className="min-h-10 sm:min-h-0">
                        <Gauge className="size-4" /> Input Pemakaian
                    </Button>
                    <Button as={Link} href="/transactions/create" size="sm" className="min-h-10 sm:min-h-0">
                        <ArrowLeftRight className="size-4" /> Transaksi IN / OUT
                    </Button>
                </>
            }
        >
            <div className="space-y-4">
                {/* 1. Health Strip Status Sistem */}
                <div className="flex flex-wrap items-center gap-x-4 gap-y-2 rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-xs shadow-xs">
                    <span className="flex items-center gap-1.5 text-slate-600">
                        <FileSpreadsheet className="size-3.5 text-blue-600" />
                        Master:{' '}
                        <b className="text-slate-800">{healthStrip.lastMasterUpdate ?? 'Belum ada'}</b>
                    </span>
                    <span className="hidden h-3.5 w-px bg-slate-200 sm:inline-block" />
                    <span className="flex items-center gap-1.5 text-slate-600">
                        <CheckCircle2 className="size-3.5 text-emerald-600" />
                        Opname:{' '}
                        <b className="text-slate-800">
                            {healthStrip.lastOpname
                                ? `${healthStrip.lastOpname.referenceNo} (${healthStrip.lastOpname.createdAt})`
                                : 'Belum pernah'}
                        </b>
                    </span>
                    <span className="hidden h-3.5 w-px bg-slate-200 sm:inline-block" />
                    <span className="flex items-center gap-1.5 text-slate-600">
                        <Clock className="size-3.5 text-indigo-600" />
                        Import Life:{' '}
                        <b className="text-slate-800">
                            {healthStrip.lastUsageImport
                                ? `${healthStrip.lastUsageImport.label} (${healthStrip.lastUsageImport.createdAt})`
                                : 'Belum ada'}
                        </b>
                    </span>

                    <div className="flex flex-wrap items-center gap-2 sm:ml-auto">
                        {(healthStrip.overdueDamage ?? 0) > 0 && (
                            <Link
                                href="/damage-reports?count=overdue"
                                className="inline-flex items-center gap-1 rounded-full bg-red-50 px-2.5 py-0.5 font-bold text-red-700 ring-1 ring-red-200 hover:bg-red-100"
                            >
                                <AlertCircle className="size-3" /> {formatInt(healthStrip.overdueDamage)} count overdue
                            </Link>
                        )}
                        {(healthStrip.reviewDamage ?? 0) > 0 && (
                            <Link
                                href="/damage-reports?review=needed"
                                className="inline-flex items-center gap-1 rounded-full bg-amber-50 px-2.5 py-0.5 font-bold text-amber-800 ring-1 ring-amber-200 hover:bg-amber-100"
                            >
                                <ShieldAlert className="size-3" /> {formatInt(healthStrip.reviewDamage)} perlu review
                            </Link>
                        )}
                        {importIssues.total > 0 && (
                            <Link
                                href="/import-issues"
                                className="inline-flex items-center gap-1 rounded-full bg-amber-50 px-2.5 py-0.5 font-bold text-amber-800 ring-1 ring-amber-200 hover:bg-amber-100"
                            >
                                <FileWarning className="size-3" /> {formatInt(importIssues.total)} Excel belum lengkap
                            </Link>
                        )}
                    </div>
                </div>

                {/* 2. Global Filter Bar */}
                <div className="flex flex-wrap items-center gap-2 rounded-xl border border-slate-200 bg-white px-3.5 py-2.5 shadow-xs">
                    <span className="flex items-center gap-1.5 pr-1 text-xs font-bold text-slate-600 uppercase">
                        <Filter className="size-3.5" /> Filter
                    </span>
                    <FilterSelect
                        value={filters.machine}
                        onChange={(v) => applyFilter({ machine: v })}
                        placeholder="Semua Mesin / Line"
                        options={filterOptions.machines}
                    />
                    <FilterSelect
                        value={filters.rack}
                        onChange={(v) => applyFilter({ rack: v })}
                        placeholder="Semua Rak"
                        options={filterOptions.racks}
                    />
                    <FilterSelect
                        value={filters.tool_name}
                        onChange={(v) => applyFilter({ tool_name: v })}
                        placeholder="Semua Jenis Tool"
                        options={filterOptions.toolNames}
                    />
                    <FilterSelect
                        value={filters.customer}
                        onChange={(v) => applyFilter({ customer: v })}
                        placeholder="Semua Customer"
                        options={filterOptions.customers}
                    />

                    <div className="inline-flex rounded-md border border-slate-200 bg-slate-50 p-0.5 sm:ml-auto">
                        {RANGE_OPTIONS.map((opt) => (
                            <button
                                key={opt.value}
                                type="button"
                                onClick={() => applyFilter({ range: opt.value })}
                                className={cn(
                                    'rounded px-2.5 py-1 text-xs font-semibold whitespace-nowrap transition',
                                    filters.range === opt.value
                                        ? 'bg-slate-800 text-white'
                                        : 'text-slate-600 hover:bg-white hover:text-slate-900',
                                )}
                            >
                                {opt.label}
                            </button>
                        ))}
                    </div>

                    {hasActiveFilter && (
                        <Button variant="ghost" size="xs" onClick={resetFilters}>
                            <RotateCcw className="size-3.5" /> Reset
                        </Button>
                    )}
                </div>

                {/* 3. Strip 6 KPI Cards Utama (Simetris Penuh) */}
                <section className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-6">
                    <PrimaryKpiCard
                        icon={Boxes}
                        tone="blue"
                        label="Total Item Tooling"
                        value={formatInt(kpi.total)}
                        hint={`${formatInt(kpi.racksCount)} rak · ${formatInt(kpi.machinesCount)} mesin`}
                        onClick={() => router.visit('/control-stock')}
                    />
                    <PrimaryKpiCard
                        icon={TriangleAlert}
                        tone="red"
                        label="Stok ORDER"
                        value={formatInt(kpi.order)}
                        hint={`${formatInt(kpi.empty)} stok 0 · kurang ${formatInt(kpi.shortage)} pcs`}
                        progress={percent(kpi.order, kpi.total)}
                        onClick={() => router.visit('/control-stock?status=ORDER')}
                    />
                    <PrimaryKpiCard
                        icon={ShieldCheck}
                        tone="emerald"
                        label="Stok SECURE"
                        value={formatInt(kpi.secure)}
                        hint={`${percent(kpi.secure, kpi.total)}% dari total item`}
                        progress={percent(kpi.secure, kpi.total)}
                        onClick={() => router.visit('/control-stock?status=SECURE')}
                    />
                    <PrimaryKpiCard
                        icon={FileWarning}
                        tone={importIssues.total > 0 ? 'red' : 'emerald'}
                        label="Excel Belum Lengkap"
                        value={formatInt(importIssues.total)}
                        hint={`${formatInt(importIssues.new)} baru · ${formatInt(importIssues.update)} ditahan`}
                        onClick={() => router.visit('/import-issues')}
                    />
                    <PrimaryKpiCard
                        icon={Gauge}
                        tone="red"
                        label={`Life ${LIFE_TONES.red.range}`}
                        value={formatInt(kpi.lifeRed)}
                        hint={`${formatInt(kpi.urgent)} juga Stok ORDER`}
                        onClick={() => router.visit('/control-stock?life=red')}
                    />
                    <PrimaryKpiCard
                        icon={Hourglass}
                        tone="amber"
                        label={`Life ${LIFE_TONES.yellow.range}`}
                        value={formatInt(kpi.lifeYellow)}
                        hint={`${formatInt(kpi.lifeTracked)}/${formatInt(kpi.total)} tool dilacak`}
                        onClick={() => router.visit('/control-stock?life=yellow')}
                    />
                </section>

                {/* 4. Strip 4 Mini KPI Operasional Sekunder */}
                <section className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                    <MiniKpiCard
                        label="Saran Order ke Max StandBy"
                        value={`${formatInt(secondaryKpi.suggestedOrderTotal)} pcs`}
                        sub="Total gap ke batas Max StandBy"
                        tone="blue"
                    />
                    <MiniKpiCard
                        label="Overstock (Di Atas Max)"
                        value={`${formatInt(secondaryKpi.overstockCount)} item`}
                        sub="Melebihi target Max StandBy"
                        tone="slate"
                    />
                    <MiniKpiCard
                        label="Avg Lead Time / Pending Count"
                        value={`${formatNumber(secondaryKpi.avgLeadTime, { max: 1 })} hr`}
                        sub={`${formatInt(secondaryKpi.pendingDamageCount)} laporan menunggu count`}
                        tone={secondaryKpi.overdueDamageCount > 0 ? 'red' : 'amber'}
                    />
                    <MiniKpiCard
                        label="Pergerakan Bulan Ini"
                        value={`${secondaryKpi.monthNetQty >= 0 ? '+' : ''}${formatInt(secondaryKpi.monthNetQty)} pcs`}
                        sub={`IN +${formatInt(secondaryKpi.monthInQty)} · OUT -${formatInt(secondaryKpi.monthOutQty)}`}
                        tone={secondaryKpi.monthNetQty >= 0 ? 'emerald' : 'red'}
                    />
                </section>

                {/* 4b. Valuasi Harga Rupiah (Khusus Admin) */}
                {priceAnalytics && (
                    <>
                        <section className="space-y-2">
                            <div className="flex flex-wrap items-center justify-between gap-2 px-0.5">
                                <p className="flex items-center gap-1.5 text-xs font-bold tracking-wide text-slate-600 uppercase">
                                    <Banknote className="size-3.5 text-emerald-600" /> Valuasi Tooling (Rupiah)
                                </p>
                                {priceAnalytics.coverage.unpricedCount > 0 ? (
                                    <Link
                                        href="/sync"
                                        className="rounded-full bg-amber-50 px-2.5 py-0.5 text-[11px] font-semibold text-amber-800 ring-1 ring-amber-200 hover:bg-amber-100"
                                    >
                                        Cakupan harga: {formatInt(priceAnalytics.coverage.pricedCount)}/{formatInt(priceAnalytics.coverage.total)} item ({priceAnalytics.coverage.pricedPct}%)
                                    </Link>
                                ) : (
                                    <span className="rounded-full bg-emerald-50 px-2.5 py-0.5 text-[11px] font-semibold text-emerald-700 ring-1 ring-emerald-200">
                                        100% item sudah memiliki harga
                                    </span>
                                )}
                            </div>

                            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4">
                                <ValuationKpiCard
                                    icon={Wallet}
                                    label="Total Nilai Stok Aktual"
                                    value={priceAnalytics.hasData ? formatRupiah(priceAnalytics.summary.totalStockValue) : '—'}
                                    sub={
                                        priceAnalytics.hasData
                                            ? `Dari ${formatInt(priceAnalytics.coverage.pricedCount)} item berharga`
                                            : 'Kolom Price master belum terisi'
                                    }
                                    tone="emerald"
                                />
                                <ValuationKpiCard
                                    icon={Coins}
                                    label="Estimasi Kurang ke Min"
                                    value={
                                        priceAnalytics.hasData &&
                                        (priceAnalytics.coverage.orderCount === 0 || priceAnalytics.coverage.orderPricedCount > 0)
                                            ? formatRupiah(priceAnalytics.summary.totalShortageValue)
                                            : '—'
                                    }
                                    sub={
                                        priceAnalytics.coverage.orderCount > priceAnalytics.coverage.orderPricedCount
                                            ? `${formatInt(priceAnalytics.coverage.orderCount - priceAnalytics.coverage.orderPricedCount)} item ORDER belum ada harga`
                                            : `Kekurangan ${formatInt(kpi.shortage)} pcs`
                                    }
                                    tone="red"
                                />
                                <ValuationKpiCard
                                    icon={ShoppingCart}
                                    label="Estimasi Saran Order (Max)"
                                    value={
                                        priceAnalytics.hasData &&
                                        (priceAnalytics.coverage.suggestedOrderItemsCount === 0 ||
                                            priceAnalytics.coverage.suggestedOrderPricedCount > 0)
                                            ? formatRupiah(priceAnalytics.summary.totalSuggestedOrderValue)
                                            : '—'
                                    }
                                    sub={
                                        priceAnalytics.coverage.suggestedOrderItemsCount >
                                        priceAnalytics.coverage.suggestedOrderPricedCount
                                            ? `${formatInt(priceAnalytics.coverage.suggestedOrderItemsCount - priceAnalytics.coverage.suggestedOrderPricedCount)} item belum ada harga`
                                            : `${formatInt(secondaryKpi.suggestedOrderTotal)} pcs ke Max StandBy`
                                    }
                                    tone="blue"
                                />
                                <ValuationKpiCard
                                    icon={Banknote}
                                    label="Nilai Overstock (> Max)"
                                    value={
                                        priceAnalytics.hasData &&
                                        (priceAnalytics.coverage.overstockItemsCount === 0 ||
                                            priceAnalytics.coverage.overstockPricedCount > 0)
                                            ? formatRupiah(priceAnalytics.summary.totalOverstockValue)
                                            : '—'
                                    }
                                    sub={`${formatInt(secondaryKpi.overstockCount)} item di atas Max StandBy`}
                                    tone="amber"
                                />
                            </div>
                        </section>

                        <section className="grid grid-cols-1 gap-4 xl:grid-cols-12">
                            <ValuationByGroupBar data={priceAnalytics} className="xl:col-span-7" />
                            <TopValuationItemsCard data={priceAnalytics} className="xl:col-span-5" />
                        </section>
                    </>
                )}

                {/* 5. Trio Pie / Donut / Dual-Ring */}
                <section className="grid grid-cols-1 gap-4 lg:grid-cols-3">
                    <StockHealthDonut data={stockHealthDonut} />
                    <LifeTimeDualRing data={lifeDualRing} />
                    <MasterMixPie data={masterMix} />
                </section>

                {/* 6. Peta Kesehatan Stok & Risk Matrix */}
                <section className="grid grid-cols-1 gap-4 xl:grid-cols-12">
                    <LocationStackedBar data={locationBreakdown} className="xl:col-span-7" />
                    <RiskScatterMatrix data={riskMatrix} className="xl:col-span-5" />
                </section>

                {/* 7. Proyeksi 5 Bulan & Bedah Safety Stock */}
                <section className="grid grid-cols-1 gap-4 xl:grid-cols-12">
                    <ForecastComposedChart data={forecastSeries} months={months} className="xl:col-span-8" />
                    <SafetyStockBreakdown data={safetyStockBreakdown} className="xl:col-span-4" />
                </section>

                {/* 8. Arus Barang & Pareto Kerusakan */}
                <section className="grid grid-cols-1 gap-4 xl:grid-cols-12">
                    <FlowComposedChart data={stockFlow} rangeLabel={rangeLabel} className="xl:col-span-7" />
                    <DamageParetoChart data={damagePareto} rangeLabel={rangeLabel} className="xl:col-span-5" />
                </section>

                {/* 9. Pusat Aksi & Live Monitoring Feed */}
                <section className="grid grid-cols-1 gap-4 xl:grid-cols-12">
                    {/* Top 10 Prioritas Order */}
                    <ChartCard
                        className="xl:col-span-5"
                        title="Top 10 Prioritas Order"
                        subtitle="Urutan paling mendesak (Stok 0, Life ORDER & kurang terbesar)"
                        action={
                            <Button as={Link} href="/control-stock?status=ORDER" variant="ghost" size="xs">
                                Semua
                            </Button>
                        }
                    >
                        {priorityOrders.length === 0 ? (
                            <ChartEmptyState
                                icon={ShieldCheck}
                                title="Semua stok aman"
                                description="Tidak ada item yang sedang berada di bawah Min Stok pada filter ini."
                            />
                        ) : (
                            <div className="max-h-96 overflow-y-auto -mx-2 px-2">
                                <div className="divide-y divide-slate-100">
                                    {priorityOrders.map((item) => {
                                        const maxRef = Math.max(item.max_total_stand_by, item.min_stock_e, item.current_stock, 1);
                                        const stockPct = Math.min(100, (item.current_stock / maxRef) * 100);
                                        const minPct = Math.min(100, (item.min_stock_e / maxRef) * 100);

                                        return (
                                            <div key={item.id} className="flex items-center gap-3 py-2.5">
                                                <div className="min-w-0 flex-1">
                                                    <div className="flex items-center gap-1.5">
                                                        {item.is_empty && <PackageX className="size-3.5 shrink-0 text-red-600" />}
                                                        <Link
                                                            href={`/tools/${item.id}`}
                                                            className="truncate font-mono text-xs font-bold text-slate-900 hover:text-blue-700 hover:underline"
                                                        >
                                                            {item.tools_name_yes}
                                                        </Link>
                                                    </div>
                                                    <p className="truncate text-[11px] text-slate-500">
                                                        {item.tools_name} · Rak {item.rack_location ?? '—'} · Saran +{formatInt(item.suggested_order_qty)}
                                                        {item.suggested_order_value != null && ` · ${formatRupiah(item.suggested_order_value)}`}
                                                    </p>
                                                    <div className="relative mt-1.5 h-1.5 w-full rounded-full bg-slate-100">
                                                        <div
                                                            className={cn(
                                                                'h-full rounded-full',
                                                                item.is_empty ? 'bg-red-600' : 'bg-orange-500',
                                                            )}
                                                            style={{ width: `${stockPct}%` }}
                                                        />
                                                        <span
                                                            className="absolute top-1/2 h-3 w-0.5 -translate-y-1/2 bg-slate-700"
                                                            style={{ left: `${minPct}%` }}
                                                            title={`Min: ${item.min_stock_e}`}
                                                        />
                                                    </div>
                                                </div>

                                                <div className="shrink-0 text-right">
                                                    <p className="text-xs font-extrabold text-red-700 tabular-nums">
                                                        {formatInt(item.current_stock)}/{formatInt(item.min_stock_e)}
                                                    </p>
                                                    <p className="text-[10px] text-slate-500">-{formatInt(item.shortage_qty)} Min</p>
                                                </div>

                                                <div className="flex shrink-0 items-center gap-1">
                                                    <Button
                                                        variant="success"
                                                        size="xs"
                                                        onClick={() => setTransaction({ toolId: item.id, type: 'IN' })}
                                                        title="Input Barang Masuk (IN)"
                                                    >
                                                        IN
                                                    </Button>
                                                    <Button as={Link} href={`/tools/${item.id}`} variant="ghost" size="xs" title="Detail">
                                                        <Eye className="size-3.5" />
                                                    </Button>
                                                </div>
                                            </div>
                                        );
                                    })}
                                </div>
                            </div>
                        )}
                    </ChartCard>

                    {/* Watchlist Life Time */}
                    <ChartCard
                        className="xl:col-span-4"
                        title="Watchlist Life Time"
                        subtitle={`${formatInt(kpi.lifeTracked)} dari ${formatInt(kpi.total)} tool sedang aktif dilacak`}
                        action={
                            <Button as={Link} href="/tool-usages" variant="ghost" size="xs">
                                Kelola
                            </Button>
                        }
                    >
                        {lifeWatchlist.length === 0 ? (
                            <ChartEmptyState
                                icon={Timer}
                                title="Belum ada tool aktif dilacak"
                                description="Penggantian tool lewat Form Kerusakan (QR) atau menu Life Time Tool akan menampilkan progress shot di sini."
                                ctaLabel="Input Pemakaian"
                                ctaHref="/tool-usages"
                            />
                        ) : (
                            <div className="space-y-3">
                                {lifeWatchlist.map((tool) => (
                                    <div key={tool.id} className="rounded-lg border border-slate-100 bg-slate-50/70 p-2.5">
                                        <div className="mb-1.5 flex items-center justify-between gap-2">
                                            <Link
                                                href={`/tools/${tool.id}`}
                                                className="truncate font-mono text-xs font-bold text-slate-900 hover:text-blue-700 hover:underline"
                                            >
                                                {tool.tools_name_yes}
                                            </Link>
                                            <Button
                                                size="xs"
                                                variant="outline"
                                                onClick={() => setTransaction({ toolId: tool.id, type: 'USAGE' })}
                                            >
                                                <Gauge className="size-3" /> Input
                                            </Button>
                                        </div>
                                        <LifeBar life={lifeOf(tool)} lifeTime={tool.life_time} />
                                        {tool.stations_count > 1 && tool.life_station && (
                                            <p className="mt-1 text-[10px] text-slate-500">
                                                {tool.stations_count} station · terburuk {tool.life_station}
                                            </p>
                                        )}
                                    </div>
                                ))}
                                {kpi.lifeTracked < 5 && (
                                    <div className="rounded-lg border border-dashed border-blue-200 bg-blue-50/50 px-3 py-2 text-[11px] text-blue-800">
                                        Baru <b>{formatInt(kpi.lifeTracked)}</b> tool dilacak. Aktifkan lainnya di menu{' '}
                                        <Link href="/tool-usages" className="font-bold underline">
                                            Life Time Tool
                                        </Link>{' '}
                                        atau saat penggantian QR.
                                    </div>
                                )}
                            </div>
                        )}
                    </ChartCard>

                    {/* Live Activity Timeline */}
                    <ChartCard
                        className="xl:col-span-3"
                        title="Aktivitas Terbaru"
                        subtitle="IN, OUT, Opname, Rusak & Life Time"
                        action={
                            <Button as={Link} href="/audit-logs" variant="ghost" size="xs">
                                Log
                            </Button>
                        }
                    >
                        {activityTimeline.length === 0 ? (
                            <ChartEmptyState
                                icon={Activity}
                                title="Belum ada aktivitas"
                                description="Mutasi stok, laporan kerusakan, dan pemakaian life time akan muncul otomatis."
                            />
                        ) : (
                            <div className="max-h-96 space-y-2.5 overflow-y-auto pr-1">
                                {activityTimeline.map((ev) => {
                                    const style = ACTIVITY_STYLES[ev.kind] ?? ACTIVITY_STYLES.opname;
                                    const Icon = style.icon;
                                    return (
                                        <div key={ev.uid} className="flex items-start gap-2.5 text-xs">
                                            <span className={cn('mt-0.5 flex size-7 shrink-0 items-center justify-center rounded-full ring-1', style.bg)}>
                                                <Icon className="size-3.5" />
                                            </span>
                                            <div className="min-w-0 flex-1">
                                                <div className="flex items-center justify-between gap-1">
                                                    <span className="text-[10px] font-bold tracking-wide text-slate-500 uppercase">{ev.badge}</span>
                                                    <span className="text-[10px] text-slate-400">{formatRelativeTime(ev.timeIso)}</span>
                                                </div>
                                                <Link
                                                    href={`/tools/${ev.toolId}`}
                                                    className="block truncate font-mono text-[11px] font-semibold text-slate-900 hover:text-blue-700 hover:underline"
                                                >
                                                    {ev.toolName}
                                                </Link>
                                                <p className="truncate text-[11px] text-slate-500">
                                                    {ev.detail} · {ev.actor}
                                                </p>
                                            </div>
                                        </div>
                                    );
                                })}
                            </div>
                        )}
                    </ChartCard>
                </section>
            </div>

            <Modal
                open={Boolean(transaction)}
                onClose={closeTransaction}
                title={transaction?.type === 'USAGE' ? 'Input Pemakaian Life Time' : 'Penerimaan Stok (IN)'}
                subtitle={selectedTool?.tools_name_yes}
            >
                {transaction?.type === 'USAGE' && selectedTool && (
                    <UsageForm
                        key={`usage-${transaction.toolId}`}
                        tools={[selectedTool]}
                        initialToolId={transaction.toolId}
                        onSuccess={closeTransaction}
                    />
                )}
                {transaction?.type === 'IN' && selectedTool && (
                    <TransactionForm
                        key={`in-${transaction.toolId}`}
                        tools={[selectedTool]}
                        initialToolId={transaction.toolId}
                        initialType="IN"
                        onSuccess={closeTransaction}
                    />
                )}
            </Modal>
        </AppLayout>
    );
}

function FilterSelect({ value, onChange, placeholder, options }) {
    return (
        <select
            value={value}
            onChange={(event) => onChange(event.target.value)}
            className="h-8 max-w-44 rounded-md border border-slate-300 bg-white px-2 text-xs font-medium text-slate-700 outline-none focus:border-blue-500 focus:ring-2 focus:ring-blue-100"
        >
            <option value="">{placeholder}</option>
            {options.map((opt) => (
                <option key={opt} value={opt}>
                    {opt}
                </option>
            ))}
        </select>
    );
}

function PrimaryKpiCard({ icon: Icon, tone = 'blue', label, value, hint, progress, onClick }) {
    const t = KPI_TONES[tone] ?? KPI_TONES.blue;

    return (
        <Card
            onClick={onClick}
            className={cn(
                'group flex cursor-pointer flex-col justify-between border-t-[3px] p-3.5 transition hover:-translate-y-0.5 hover:shadow-md',
                t.accent,
            )}
        >
            <div className="flex items-start justify-between gap-2">
                <p className="text-[11px] font-bold tracking-wide text-slate-500 uppercase">{label}</p>
                <span className={cn('flex size-8 shrink-0 items-center justify-center rounded-lg', t.iconBg)}>
                    <Icon className="size-4" aria-hidden="true" />
                </span>
            </div>
            <div className="mt-2">
                <p className={cn('text-2xl leading-none font-extrabold tabular-nums', t.value)}>{value}</p>
                <p className="mt-1.5 truncate text-[11px] text-slate-500" title={hint}>
                    {hint}
                </p>
                {typeof progress === 'number' && (
                    <div className="mt-2 h-1.5 w-full overflow-hidden rounded-full bg-slate-100">
                        <div className={cn('h-full rounded-full transition-all', t.bar)} style={{ width: `${Math.min(100, Math.max(0, progress))}%` }} />
                    </div>
                )}
            </div>
        </Card>
    );
}

function MiniKpiCard({ label, value, sub, tone = 'slate' }) {
    const valueColor = {
        blue: 'text-blue-700',
        emerald: 'text-emerald-700',
        red: 'text-red-700',
        amber: 'text-amber-700',
        slate: 'text-slate-900',
    }[tone];

    return (
        <div className="rounded-xl border border-slate-200 bg-white px-3.5 py-2.5 shadow-xs">
            <p className="text-[11px] font-semibold text-slate-500">{label}</p>
            <p className={cn('mt-0.5 text-lg font-extrabold tabular-nums', valueColor)}>{value}</p>
            <p className="truncate text-[11px] text-slate-500">{sub}</p>
        </div>
    );
}

function ValuationKpiCard({ icon: Icon, label, value, sub, tone = 'emerald' }) {
    const styles = {
        emerald: { border: 'border-l-emerald-600', icon: 'bg-emerald-50 text-emerald-600', value: 'text-emerald-700' },
        red: { border: 'border-l-red-600', icon: 'bg-red-50 text-red-600', value: 'text-red-700' },
        blue: { border: 'border-l-blue-600', icon: 'bg-blue-50 text-blue-600', value: 'text-blue-700' },
        amber: { border: 'border-l-amber-500', icon: 'bg-amber-50 text-amber-600', value: 'text-amber-700' },
    }[tone];

    return (
        <div className={cn('rounded-xl border border-slate-200 border-l-4 bg-white px-3.5 py-3 shadow-xs', styles.border)}>
            <div className="flex items-start justify-between gap-2">
                <div className="min-w-0">
                    <p className="text-[11px] font-semibold text-slate-500">{label}</p>
                    <p className={cn('mt-1 text-base font-extrabold wrap-break-words tabular-nums sm:text-lg', styles.value)} title={value}>
                        {value}
                    </p>
                    <p className="mt-0.5 truncate text-[11px] text-slate-500" title={sub}>
                        {sub}
                    </p>
                </div>
                <span className={cn('flex size-8 shrink-0 items-center justify-center rounded-lg', styles.icon)}>
                    <Icon className="size-4" aria-hidden="true" />
                </span>
            </div>
        </div>
    );
}