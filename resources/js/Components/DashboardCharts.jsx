import { Link, router } from '@inertiajs/react';
import {
    Banknote,
    BarChart3,
    CircleDashed,
    Gauge,
    PieChart as PieChartIcon,
    ShieldAlert,
    TrendingUp,
} from 'lucide-react';
import { useState } from 'react';
import {
    Area,
    Bar,
    BarChart,
    CartesianGrid,
    Cell,
    ComposedChart,
    Line,
    Pie,
    PieChart,
    ReferenceArea,
    ReferenceLine,
    ResponsiveContainer,
    Scatter,
    ScatterChart,
    Tooltip,
    XAxis,
    YAxis,
    ZAxis,
} from 'recharts';
import { Button, Card, cn } from '@/Components/ui';
import { formatInt, formatNumber, formatRupiah, formatRupiahCompact, percent } from '@/lib/format';

function formatCompact(value) {
    const num = Number(value ?? 0);
    const abs = Math.abs(num);
    if (abs >= 1_000_000) return `${(num / 1_000_000).toFixed(1).replace('.', ',')} jt`;
    if (abs >= 1_000) return `${(num / 1_000).toFixed(abs >= 10_000 ? 0 : 1).replace('.', ',')} rb`;

    return formatNumber(num, { max: 0 });
}

export function ChartCard({ title, subtitle, badge, action, className, children }) {
    return (
        <Card className={cn('flex flex-col overflow-hidden', className)}>
            <div className="flex flex-wrap items-start justify-between gap-2 border-b border-slate-100 px-4 py-3">
                <div className="min-w-0">
                    <div className="flex flex-wrap items-center gap-2">
                        <h3 className="text-sm font-bold text-slate-900">{title}</h3>
                        {badge}
                    </div>
                    {subtitle && <p className="mt-0.5 text-xs text-slate-500">{subtitle}</p>}
                </div>
                {action && <div className="flex shrink-0 items-center gap-1">{action}</div>}
            </div>
            <div className="flex flex-1 flex-col p-4">{children}</div>
        </Card>
    );
}

export function ChartEmptyState({ icon: Icon = CircleDashed, title, description, ctaLabel, ctaHref, minHeight = 'min-h-56' }) {
    return (
        <div
            className={cn(
                'flex flex-1 flex-col items-center justify-center rounded-lg border border-dashed border-slate-200 bg-slate-50/70 px-4 py-6 text-center',
                minHeight,
            )}
        >
            <span className="mb-2.5 flex size-10 items-center justify-center rounded-full bg-white text-slate-400 shadow-xs ring-1 ring-slate-200">
                <Icon className="size-5" aria-hidden="true" />
            </span>
            <p className="text-sm font-semibold text-slate-700">{title}</p>
            {description && <p className="mt-1 max-w-xs text-xs text-slate-500">{description}</p>}
            {ctaLabel && ctaHref && (
                <Button as={Link} href={ctaHref} variant="outline" size="xs" className="mt-3">
                    {ctaLabel}
                </Button>
            )}
        </div>
    );
}

function ToggleGroup({ options, value, onChange }) {
    return (
        <div className="inline-flex rounded-md border border-slate-200 bg-slate-50 p-0.5">
            {options.map((opt) => (
                <button
                    key={opt.value}
                    type="button"
                    onClick={() => onChange(opt.value)}
                    className={cn(
                        'rounded px-2 py-1 text-[11px] font-semibold whitespace-nowrap transition',
                        value === opt.value
                            ? 'bg-slate-800 text-white shadow-xs'
                            : 'text-slate-600 hover:bg-white hover:text-slate-900',
                    )}
                >
                    {opt.label}
                </button>
            ))}
        </div>
    );
}

function TooltipBox({ title, rows, footer }) {
    return (
        <div className="rounded-lg border border-slate-200 bg-white/95 px-3 py-2 text-xs shadow-lg backdrop-blur-xs">
            {title && <p className="mb-1.5 font-bold text-slate-900">{title}</p>}
            <div className="space-y-1">
                {rows.map((row) => (
                    <div key={row.label} className="flex items-center justify-between gap-4">
                        <span className="flex items-center gap-1.5 text-slate-600">
                            {row.color && (
                                <span
                                    className="size-2 shrink-0 rounded-full"
                                    style={{ backgroundColor: row.color }}
                                />
                            )}
                            {row.label}
                        </span>
                        <span className="font-semibold text-slate-900 tabular-nums">{row.value}</span>
                    </div>
                ))}
            </div>
            {footer && <p className="mt-1.5 border-t border-slate-100 pt-1 text-[11px] text-slate-500">{footer}</p>}
        </div>
    );
}

/** 1. Donut 4 Segmen: Kedalaman Status Stok */
export function StockHealthDonut({ data }) {
    const items = (data?.items ?? []).filter((d) => d.value > 0);
    const total = data?.total ?? 0;

    return (
        <ChartCard
            title="Kedalaman Status Stok"
            subtitle="Proporsi Stok 0, ORDER, SECURE & Overstock"
            badge={
                total > 0 && (
                    <span className="rounded-full bg-emerald-50 px-2 py-0.5 text-[10px] font-bold text-emerald-700 ring-1 ring-emerald-200">
                        {data.secureRate}% siap
                    </span>
                )
            }
        >
            {total === 0 ? (
                <ChartEmptyState
                    icon={PieChartIcon}
                    title="Belum ada data tooling"
                    description="Ubah filter atau import file master Excel terlebih dahulu."
                    ctaLabel="Sinkronisasi Excel"
                    ctaHref="/sync"
                />
            ) : (
                <>
                    <div className="relative h-52 w-full min-w-0">
                        <ResponsiveContainer width="100%" height="100%" minWidth={0}>
                            <PieChart>
                                <Pie
                                    data={items}
                                    dataKey="value"
                                    nameKey="name"
                                    cx="50%"
                                    cy="50%"
                                    innerRadius="62%"
                                    outerRadius="88%"
                                    paddingAngle={2}
                                    strokeWidth={1}
                                    stroke="#fff"
                                    onClick={(entry) => {
                                        const payload = entry?.payload ?? entry;
                                        if (payload?.href) router.visit(payload.href);
                                    }}
                                    className="cursor-pointer outline-none"
                                >
                                    {items.map((item) => (
                                        <Cell key={item.key} fill={item.color} />
                                    ))}
                                </Pie>
                                <Tooltip
                                    content={({ active, payload }) => {
                                        if (!active || !payload?.length) return null;
                                        const row = payload[0].payload;
                                        return (
                                            <TooltipBox
                                                title={row.name}
                                                rows={[
                                                    { label: 'Jumlah item', value: `${formatInt(row.value)} tool`, color: row.color },
                                                    { label: 'Porsi', value: `${percent(row.value, total)}%` },
                                                ]}
                                                footer="Klik irisan untuk membuka filter terkait"
                                            />
                                        );
                                    }}
                                />
                            </PieChart>
                        </ResponsiveContainer>
                        <div className="pointer-events-none absolute inset-0 flex flex-col items-center justify-center">
                            <span className="text-2xl font-extrabold text-slate-900 tabular-nums">{formatInt(total)}</span>
                            <span className="text-[11px] font-medium text-slate-500">Total Item</span>
                        </div>
                    </div>

                    <div className="mt-3 grid grid-cols-2 gap-1.5">
                        {(data?.items ?? []).map((item) => (
                            <Link
                                key={item.key}
                                href={item.href}
                                className="flex items-center justify-between rounded-md border border-slate-100 bg-slate-50/70 px-2.5 py-1.5 text-xs transition hover:border-slate-300 hover:bg-white"
                            >
                                <span className="flex min-w-0 items-center gap-1.5 truncate text-slate-600">
                                    <span className="size-2 shrink-0 rounded-full" style={{ backgroundColor: item.color }} />
                                    <span className="truncate">{item.name}</span>
                                </span>
                                <span className="ml-1.5 font-bold text-slate-900 tabular-nums">{formatInt(item.value)}</span>
                            </Link>
                        ))}
                    </div>
                </>
            )}
        </ChartCard>
    );
}

/** 2. Dual-Ring: Cakupan & Distribusi Life Time */
export function LifeTimeDualRing({ data }) {
    const [trackedOnly, setTrackedOnly] = useState(false);
    const total = data?.total ?? 0;
    const tracked = data?.tracked ?? 0;
    const outerItems = (data?.outer ?? []).filter((d) => d.value > 0);
    const innerItems = (data?.inner ?? []).filter((d) => d.value > 0);

    return (
        <ChartCard
            title="Cakupan & Life Time Tool"
            subtitle="Ring luar: status lacak · Ring dalam: pemakaian"
            action={
                <ToggleGroup
                    value={trackedOnly ? 'tracked' : 'all'}
                    onChange={(val) => setTrackedOnly(val === 'tracked')}
                    options={[
                        { value: 'all', label: 'Dual-Ring' },
                        { value: 'tracked', label: 'Dilacak' },
                    ]}
                />
            }
        >
            {total === 0 ? (
                <ChartEmptyState icon={Gauge} title="Tidak ada data life time" description="Belum ada tool pada filter ini." />
            ) : tracked === 0 && trackedOnly ? (
                <ChartEmptyState
                    icon={Gauge}
                    title="Belum ada tool yang dilacak"
                    description="Life time mulai berjalan setelah tool diganti lewat Form Kerusakan atau diaktifkan di menu Life Time Tool."
                    ctaLabel="Buka Life Time Tool"
                    ctaHref="/tool-usages"
                />
            ) : (
                <>
                    <div className="relative h-52 w-full min-w-0">
                        <ResponsiveContainer width="100%" height="100%" minWidth={0}>
                            <PieChart>
                                {!trackedOnly && outerItems.length > 0 && (
                                    <Pie
                                        data={outerItems}
                                        dataKey="value"
                                        nameKey="name"
                                        cx="50%"
                                        cy="50%"
                                        innerRadius="74%"
                                        outerRadius="90%"
                                        paddingAngle={2}
                                        stroke="#fff"
                                        strokeWidth={1}
                                        onClick={(entry) => {
                                            const p = entry?.payload ?? entry;
                                            if (p?.href) router.visit(p.href);
                                        }}
                                        className="cursor-pointer outline-none"
                                    >
                                        {outerItems.map((item) => (
                                            <Cell key={item.key} fill={item.color} />
                                        ))}
                                    </Pie>
                                )}
                                {innerItems.length > 0 ? (
                                    <Pie
                                        data={innerItems}
                                        dataKey="value"
                                        nameKey="name"
                                        cx="50%"
                                        cy="50%"
                                        innerRadius={trackedOnly ? '62%' : '48%'}
                                        outerRadius={trackedOnly ? '88%' : '68%'}
                                        paddingAngle={2}
                                        stroke="#fff"
                                        strokeWidth={1}
                                        onClick={(entry) => {
                                            const p = entry?.payload ?? entry;
                                            if (p?.href) router.visit(p.href);
                                        }}
                                        className="cursor-pointer outline-none"
                                    >
                                        {innerItems.map((item) => (
                                            <Cell key={item.key} fill={item.color} />
                                        ))}
                                    </Pie>
                                ) : (
                                    <Pie
                                        data={[{ name: 'Belum dilacak', value: 1, color: '#e2e8f0' }]}
                                        dataKey="value"
                                        cx="50%"
                                        cy="50%"
                                        innerRadius="48%"
                                        outerRadius="68%"
                                        stroke="none"
                                    >
                                        <Cell fill="#e2e8f0" />
                                    </Pie>
                                )}
                                <Tooltip
                                    content={({ active, payload }) => {
                                        if (!active || !payload?.length) return null;
                                        const row = payload[0].payload;
                                        return (
                                            <TooltipBox
                                                title={row.name}
                                                rows={[
                                                    { label: 'Jumlah tool', value: `${formatInt(row.value)} tool`, color: row.color },
                                                    { label: 'Dari total', value: `${percent(row.value, total)}%` },
                                                ]}
                                            />
                                        );
                                    }}
                                />
                            </PieChart>
                        </ResponsiveContainer>
                        <div className="pointer-events-none absolute inset-0 flex flex-col items-center justify-center">
                            <span className="text-xl font-extrabold text-slate-900 tabular-nums">
                                {formatInt(tracked)}
                                <span className="text-sm font-semibold text-slate-400">/{formatInt(total)}</span>
                            </span>
                            <span className="text-[11px] font-medium text-slate-500">Dilacak</span>
                        </div>
                    </div>

                    <div className="mt-3 grid grid-cols-3 gap-1.5">
                        {(data?.inner ?? []).map((item) => (
                            <Link
                                key={item.key}
                                href={item.href}
                                className="flex flex-col rounded-md border border-slate-100 bg-slate-50/70 px-2 py-1.5 text-center transition hover:border-slate-300 hover:bg-white"
                            >
                                <span className="flex items-center justify-center gap-1 text-[10px] font-semibold text-slate-600">
                                    <span className="size-2 shrink-0 rounded-full" style={{ backgroundColor: item.color }} />
                                    {item.name}
                                </span>
                                <span className="mt-0.5 text-sm font-bold text-slate-900 tabular-nums">{formatInt(item.value)}</span>
                            </Link>
                        ))}
                    </div>
                </>
            )}
        </ChartCard>
    );
}

/** 3. Pie / Donut Komposisi Master (Jenis Tool vs Customer) */
export function MasterMixPie({ data }) {
    const [mode, setMode] = useState('toolTypes');
    const items = data?.[mode] ?? [];
    const total = items.reduce((sum, item) => sum + item.value, 0);

    return (
        <ChartCard
            title="Komposisi Master Tooling"
            subtitle={`Top 5 ${mode === 'toolTypes' ? 'jenis tool' : 'customer'} + lainnya`}
            action={
                <ToggleGroup
                    value={mode}
                    onChange={setMode}
                    options={[
                        { value: 'toolTypes', label: 'Jenis Tool' },
                        { value: 'customers', label: 'Customer' },
                    ]}
                />
            }
        >
            {items.length === 0 ? (
                <ChartEmptyState icon={PieChartIcon} title="Belum ada data kategori" description="Tidak ada item yang cocok dengan filter." />
            ) : (
                <>
                    <div className="relative h-52 w-full min-w-0">
                        <ResponsiveContainer width="100%" height="100%" minWidth={0}>
                            <PieChart>
                                <Pie
                                    data={items}
                                    dataKey="value"
                                    nameKey="name"
                                    cx="50%"
                                    cy="50%"
                                    innerRadius="55%"
                                    outerRadius="86%"
                                    paddingAngle={2}
                                    stroke="#fff"
                                    strokeWidth={1}
                                >
                                    {items.map((item) => (
                                        <Cell key={item.name} fill={item.color} />
                                    ))}
                                </Pie>
                                <Tooltip
                                    content={({ active, payload }) => {
                                        if (!active || !payload?.length) return null;
                                        const row = payload[0].payload;
                                        return (
                                            <TooltipBox
                                                title={row.name}
                                                rows={[
                                                    { label: 'Jumlah item', value: `${formatInt(row.value)} tool`, color: row.color },
                                                    { label: 'Proporsi', value: `${percent(row.value, total)}%` },
                                                ]}
                                            />
                                        );
                                    }}
                                />
                            </PieChart>
                        </ResponsiveContainer>
                        <div className="pointer-events-none absolute inset-0 flex flex-col items-center justify-center">
                            <span className="text-xl font-extrabold text-slate-900 tabular-nums">{formatInt(items.length)}</span>
                            <span className="text-[11px] font-medium text-slate-500">Kategori</span>
                        </div>
                    </div>

                    <div className="mt-3 space-y-1">
                        {items.map((item) => (
                            <div key={item.name} className="flex items-center justify-between gap-2 text-xs">
                                <span className="flex min-w-0 items-center gap-1.5 truncate text-slate-600">
                                    <span className="size-2 shrink-0 rounded-full" style={{ backgroundColor: item.color }} />
                                    <span className="truncate">{item.name}</span>
                                </span>
                                <span className="shrink-0 font-semibold text-slate-800 tabular-nums">
                                    {formatInt(item.value)}{' '}
                                    <span className="text-[10px] font-normal text-slate-400">({percent(item.value, total)}%)</span>
                                </span>
                            </div>
                        ))}
                    </div>
                </>
            )}
        </ChartCard>
    );
}

/** 4. Stacked Bar Kesehatan Stok (Toggle Rak / Mesin / Customer) */
export function LocationStackedBar({ data, className }) {
    const [mode, setMode] = useState('rack');
    const rows = data?.[mode] ?? [];

    return (
        <ChartCard
            className={className}
            title="Distribusi Kesehatan Stok"
            subtitle="Komposisi status per lokasi (diurutkan berdasarkan prioritas kekurangan)"
            action={
                <ToggleGroup
                    value={mode}
                    onChange={setMode}
                    options={[
                        { value: 'rack', label: 'Per Rak' },
                        { value: 'machine', label: 'Per Mesin' },
                        { value: 'customer', label: 'Customer' },
                    ]}
                />
            }
        >
            {rows.length === 0 ? (
                <ChartEmptyState icon={BarChart3} title="Tidak ada data lokasi" description="Coba reset filter global." minHeight="min-h-64" />
            ) : (
                <>
                    <div className="h-72 w-full min-w-0">
                        <ResponsiveContainer width="100%" height="100%" minWidth={0}>
                            <BarChart data={rows} margin={{ top: 10, right: 12, left: -12, bottom: rows.length > 6 ? 28 : 4 }}>
                                <CartesianGrid strokeDasharray="3 3" stroke="#e2e8f0" vertical={false} />
                                <XAxis
                                    dataKey="name"
                                    tick={{ fontSize: 11, fill: '#475569' }}
                                    axisLine={{ stroke: '#cbd5e1' }}
                                    tickLine={false}
                                    angle={rows.length > 6 ? -22 : 0}
                                    textAnchor={rows.length > 6 ? 'end' : 'middle'}
                                    interval={0}
                                    tickFormatter={(val) => (String(val).length > 14 ? `${String(val).slice(0, 12)}…` : val)}
                                />
                                <YAxis
                                    allowDecimals={false}
                                    tick={{ fontSize: 11, fill: '#64748b' }}
                                    axisLine={false}
                                    tickLine={false}
                                />
                                <Tooltip
                                    cursor={{ fill: 'rgba(148,163,184,0.12)' }}
                                    content={({ active, payload }) => {
                                        if (!active || !payload?.length) return null;
                                        const row = payload[0].payload;
                                        return (
                                            <TooltipBox
                                                title={row.name}
                                                rows={[
                                                    { label: 'Stok 0', value: `${formatInt(row.empty)} item`, color: '#dc2626' },
                                                    { label: 'ORDER (> 0)', value: `${formatInt(row.order)} item`, color: '#f97316' },
                                                    { label: 'SECURE Normal', value: `${formatInt(row.secure)} item`, color: '#059669' },
                                                    { label: 'Overstock', value: `${formatInt(row.overstock)} item`, color: '#2563eb' },
                                                ]}
                                                footer={`Kesiapan: ${row.securePct}% · Kekurangan: ${formatInt(row.shortage)} pcs`}
                                            />
                                        );
                                    }}
                                />
                                <Bar dataKey="empty" stackId="a" name="Stok 0" fill="#dc2626" maxBarSize={42} />
                                <Bar dataKey="order" stackId="a" name="ORDER" fill="#f97316" maxBarSize={42} />
                                <Bar dataKey="secure" stackId="a" name="SECURE" fill="#059669" maxBarSize={42} />
                                <Bar dataKey="overstock" stackId="a" name="Overstock" fill="#2563eb" radius={[4, 4, 0, 0]} maxBarSize={42} />
                            </BarChart>
                        </ResponsiveContainer>
                    </div>
                    <div className="mt-2 flex flex-wrap items-center justify-center gap-x-4 gap-y-1 text-[11px] font-medium text-slate-600">
                        <span className="flex items-center gap-1.5"><span className="size-2.5 rounded-xs bg-red-600" /> Stok 0</span>
                        <span className="flex items-center gap-1.5"><span className="size-2.5 rounded-xs bg-orange-500" /> ORDER (&gt;0)</span>
                        <span className="flex items-center gap-1.5"><span className="size-2.5 rounded-xs bg-emerald-600" /> SECURE Normal</span>
                        <span className="flex items-center gap-1.5"><span className="size-2.5 rounded-xs bg-blue-600" /> Overstock</span>
                    </div>
                </>
            )}
        </ChartCard>
    );
}

/** 5. Risk Scatter Matrix (Lead Time vs % Kecukupan Stok) */
const SEGMENT_COLORS = {
    empty: '#dc2626',
    order: '#f97316',
    secure: '#059669',
    overstock: '#2563eb',
};

export function RiskScatterMatrix({ data, className }) {
    const points = data?.points ?? [];
    const threshold = data?.riskThresholdDays ?? 14;
    const xMax = data?.xMax ?? 20;

    return (
        <ChartCard
            className={className}
            title="Risk Matrix: Lead Time vs Stok"
            subtitle="Ukuran gelembung = Forecast Avg · area merah = risiko tinggi"
            badge={
                (data?.criticalCount ?? 0) > 0 && (
                    <span className="rounded-full bg-red-50 px-2 py-0.5 text-[10px] font-bold text-red-700 ring-1 ring-red-200">
                        {formatInt(data.criticalCount)} kritis
                    </span>
                )
            }
        >
            {points.length === 0 ? (
                <ChartEmptyState icon={ShieldAlert} title="Tidak ada titik risiko" description="Belum ada data tooling pada filter aktif." minHeight="min-h-64" />
            ) : (
                <>
                    <div className="h-72 w-full min-w-0">
                        <ResponsiveContainer width="100%" height="100%" minWidth={0}>
                            <ScatterChart margin={{ top: 10, right: 16, left: -8, bottom: 16 }}>
                                <CartesianGrid strokeDasharray="3 3" stroke="#e2e8f0" />
                                <ReferenceArea
                                    x1={threshold}
                                    x2={xMax}
                                    y1={0}
                                    y2={100}
                                    fill="#dc2626"
                                    fillOpacity={0.07}
                                    ifOverflow="extendDomain"
                                />
                                <ReferenceLine y={100} stroke="#dc2626" strokeDasharray="4 4" strokeWidth={1.2} />
                                <ReferenceLine x={threshold} stroke="#64748b" strokeDasharray="4 4" strokeWidth={1} />
                                <XAxis
                                    type="number"
                                    dataKey="leadTime"
                                    name="Lead Time"
                                    domain={[0, xMax]}
                                    tick={{ fontSize: 11, fill: '#64748b' }}
                                    label={{ value: 'Lead Time (hari)', position: 'insideBottom', offset: -8, fontSize: 11, fill: '#64748b' }}
                                />
                                <YAxis
                                    type="number"
                                    dataKey="coveragePct"
                                    name="Kecukupan Stok"
                                    domain={[0, 230]}
                                    tick={{ fontSize: 11, fill: '#64748b' }}
                                    tickFormatter={(val) => `${val}%`}
                                />
                                <ZAxis type="number" dataKey="forecastAvg" range={[36, 260]} name="Forecast Avg" />
                                <Tooltip
                                    cursor={{ strokeDasharray: '3 3' }}
                                    content={({ active, payload }) => {
                                        if (!active || !payload?.length) return null;
                                        const p = payload[0].payload;
                                        return (
                                            <TooltipBox
                                                title={p.name}
                                                rows={[
                                                    { label: 'Stok / Min', value: `${formatInt(p.stock)} / ${formatInt(p.minStock)} pcs`, color: SEGMENT_COLORS[p.segment] },
                                                    { label: 'Kecukupan', value: `${p.realCoveragePct}%` },
                                                    { label: 'Lead Time', value: `${formatInt(p.leadTime)} hari` },
                                                    { label: 'Forecast Avg', value: formatNumber(p.forecastAvg, { max: 0 }) },
                                                ]}
                                                footer={`Rak: ${p.rack} · Klik titik untuk buka detail`}
                                            />
                                        );
                                    }}
                                />
                                <Scatter
                                    data={points}
                                    onClick={(point) => {
                                        const item = point?.payload ?? point;
                                        if (item?.id) router.visit(`/tools/${item.id}`);
                                    }}
                                    className="cursor-pointer"
                                >
                                    {points.map((point) => (
                                        <Cell
                                            key={point.id}
                                            fill={SEGMENT_COLORS[point.segment] ?? '#64748b'}
                                            fillOpacity={0.78}
                                            stroke="#fff"
                                            strokeWidth={1}
                                        />
                                    ))}
                                </Scatter>
                            </ScatterChart>
                        </ResponsiveContainer>
                    </div>
                    <p className="mt-2 text-center text-[11px] text-slate-500">
                        Garis merah = 100% Min Stok · Garis abu = rata-rata Lead Time ({formatNumber(data?.avgLeadTime ?? 0, { max: 1 })} hari)
                    </p>
                </>
            )}
        </ChartCard>
    );
}

/** 6. Composed Chart: Proyeksi Forecast 5 Bulan */
export function ForecastComposedChart({ data, months, className }) {
    const [metric, setMetric] = useState('tooling');
    const chartData = (data?.items ?? []).map((item, idx) => ({
        ...item,
        monthLabel: months[idx] ?? `Bln ${idx + 1}`,
        isPeak: data?.peakIndex === idx,
    }));

    return (
        <ChartCard
            className={className}
            title="Proyeksi Kebutuhan & Sisa Saldo (5 Bulan)"
            subtitle="Agregat rumus Excel kolom S–W (need) dan X–AB (balance)"
            badge={
                <div className="flex flex-wrap items-center gap-1.5">
                    {data?.peakIndex !== null && data?.peakIndex !== undefined && (
                        <span className="rounded-full bg-blue-50 px-2 py-0.5 text-[10px] font-bold text-blue-700 ring-1 ring-blue-200">
                            Puncak: {months[data.peakIndex] ?? `Bln ${data.peakIndex + 1}`}
                        </span>
                    )}
                    {(data?.minusInTwoMonths ?? 0) > 0 && (
                        <span className="rounded-full bg-red-50 px-2 py-0.5 text-[10px] font-bold text-red-700 ring-1 ring-red-200">
                            {formatInt(data.minusInTwoMonths)} tool minus 2 bln
                        </span>
                    )}
                </div>
            }
            action={
                <ToggleGroup
                    value={metric}
                    onChange={setMetric}
                    options={[
                        { value: 'tooling', label: 'Need vs Saldo' },
                        { value: 'forecast', label: 'Forecast Prod' },
                    ]}
                />
            }
        >
            {!data?.hasData ? (
                <ChartEmptyState icon={TrendingUp} title="Data forecast masih kosong" description="Import file master Excel untuk menampilkan proyeksi 5 bulan." minHeight="min-h-64" />
            ) : (
                <div className="h-72 w-full min-w-0">
                    <ResponsiveContainer width="100%" height="100%" minWidth={0}>
                        <ComposedChart data={chartData} margin={{ top: 12, right: 12, left: -4, bottom: 4 }}>
                            <CartesianGrid strokeDasharray="3 3" stroke="#e2e8f0" vertical={false} />
                            <XAxis dataKey="monthLabel" tick={{ fontSize: 11, fill: '#475569' }} tickLine={false} />
                            <YAxis
                                tick={{ fontSize: 11, fill: '#64748b' }}
                                axisLine={false}
                                tickLine={false}
                                tickFormatter={formatCompact}
                            />
                            <Tooltip
                                content={({ active, payload }) => {
                                    if (!active || !payload?.length) return null;
                                    const row = payload[0].payload;
                                    return (
                                        <TooltipBox
                                            title={row.monthLabel}
                                            rows={
                                                metric === 'tooling'
                                                    ? [
                                                          { label: 'Total Kebutuhan Tool', value: `${formatNumber(row.need, { max: 1 })} pcs`, color: '#2563eb' },
                                                          { label: 'Proyeksi Sisa Saldo', value: `${formatNumber(row.balance, { max: 1 })} pcs`, color: '#059669' },
                                                      ]
                                                    : [
                                                          { label: 'Forecast Produksi', value: formatInt(row.forecastQty), color: '#7c3aed' },
                                                      ]
                                            }
                                            footer={row.isPeak ? 'Bulan dengan kebutuhan tooling tertinggi' : undefined}
                                        />
                                    );
                                }}
                            />
                            {metric === 'tooling' ? (
                                <>
                                    <ReferenceLine y={0} stroke="#dc2626" strokeDasharray="4 4" />
                                    <Bar dataKey="need" name="Kebutuhan Tool" radius={[4, 4, 0, 0]} maxBarSize={48}>
                                        {chartData.map((row) => (
                                            <Cell key={row.monthLabel} fill={row.isPeak ? '#1d4ed8' : '#60a5fa'} />
                                        ))}
                                    </Bar>
                                    <Area
                                        type="monotone"
                                        dataKey="balance"
                                        name="Sisa Saldo"
                                        stroke="#059669"
                                        strokeWidth={2.5}
                                        fill="#10b981"
                                        fillOpacity={0.14}
                                    />
                                </>
                            ) : (
                                <Area
                                    type="monotone"
                                    dataKey="forecastQty"
                                    name="Forecast Produksi"
                                    stroke="#7c3aed"
                                    strokeWidth={2.5}
                                    fill="#8b5cf6"
                                    fillOpacity={0.16}
                                />
                            )}
                        </ComposedChart>
                    </ResponsiveContainer>
                </div>
            )}
        </ChartCard>
    );
}

/** 7. Bedah Komposisi Safety Stock (Need A + SS B/C/D vs Stok Aktual & Max) */
export function SafetyStockBreakdown({ data, className }) {
    const comp = data?.components ?? { needA: 0, ssB: 0, ssC: 0, ssD: 0 };
    const totals = data?.totals ?? { minStockE: 0, actualStock: 0, maxStandBy: 0 };

    const barRows = [
        {
            name: 'Komposisi Min (E)',
            needA: comp.needA,
            ssB: comp.ssB,
            ssC: comp.ssC,
            ssD: comp.ssD,
            total: totals.minStockE,
        },
        {
            name: 'Stok Aktual',
            actual: totals.actualStock,
            total: totals.actualStock,
        },
        {
            name: 'Max StandBy',
            max: totals.maxStandBy,
            total: totals.maxStandBy,
        },
    ];

    const hasData = totals.minStockE > 0 || totals.actualStock > 0 || totals.maxStandBy > 0;

    return (
        <ChartCard
            className={className}
            title="Bedah Safety Stock"
            subtitle="Agregat rumus Need (A) + SS B, C, D dibanding Aktual & Max"
        >
            {!hasData ? (
                <ChartEmptyState icon={BarChart3} title="Belum ada nilai safety stock" description="Data akan muncul setelah master tooling tersedia." minHeight="min-h-64" />
            ) : (
                <>
                    <div className="h-44 w-full min-w-0">
                        <ResponsiveContainer width="100%" height="100%" minWidth={0}>
                            <BarChart data={barRows} layout="vertical" margin={{ top: 8, right: 16, left: 4, bottom: 4 }}>
                                <CartesianGrid strokeDasharray="3 3" stroke="#e2e8f0" horizontal={false} />
                                <XAxis type="number" tick={{ fontSize: 10, fill: '#64748b' }} tickFormatter={formatCompact} />
                                <YAxis type="category" dataKey="name" width={108} tick={{ fontSize: 11, fill: '#334155', fontWeight: 600 }} tickLine={false} axisLine={false} />
                                <Tooltip
                                    content={({ active, payload }) => {
                                        if (!active || !payload?.length) return null;
                                        const row = payload[0].payload;
                                        if (row.name === 'Komposisi Min (E)') {
                                            return (
                                                <TooltipBox
                                                    title="Breakdown Min Stok (E)"
                                                    rows={[
                                                        { label: 'Tooling Need (A)', value: formatNumber(comp.needA, { max: 1 }), color: '#1e3a8a' },
                                                        { label: 'SS Lead Time (B)', value: formatNumber(comp.ssB, { max: 1 }), color: '#2563eb' },
                                                        { label: 'SS Fluctuation (C)', value: formatNumber(comp.ssC, { max: 1 }), color: '#38bdf8' },
                                                        { label: 'SS Additional (D)', value: formatNumber(comp.ssD, { max: 1 }), color: '#f59e0b' },
                                                    ]}
                                                    footer={`Total Min (pembulatan): ${formatInt(totals.minStockE)} pcs`}
                                                />
                                            );
                                        }
                                        return (
                                            <TooltipBox
                                                title={row.name}
                                                rows={[{ label: 'Total', value: `${formatInt(row.total)} pcs` }]}
                                            />
                                        );
                                    }}
                                />
                                <Bar dataKey="needA" stackId="ss" fill="#1e3a8a" barSize={24} />
                                <Bar dataKey="ssB" stackId="ss" fill="#2563eb" barSize={24} />
                                <Bar dataKey="ssC" stackId="ss" fill="#38bdf8" barSize={24} />
                                <Bar dataKey="ssD" stackId="ss" fill="#f59e0b" radius={[0, 4, 4, 0]} barSize={24} />
                                <Bar dataKey="actual" fill="#059669" radius={[0, 4, 4, 0]} barSize={24} />
                                <Bar dataKey="max" fill="#64748b" radius={[0, 4, 4, 0]} barSize={24} />
                            </BarChart>
                        </ResponsiveContainer>
                    </div>

                    <div className="mt-3 grid grid-cols-2 gap-1.5 text-[11px]">
                        <div className="flex items-center justify-between rounded-md bg-slate-50 px-2.5 py-1.5">
                            <span className="flex items-center gap-1.5 text-slate-600"><span className="size-2 rounded-xs bg-blue-900" /> Need (A)</span>
                            <span className="font-bold text-slate-900 tabular-nums">{formatNumber(comp.needA, { max: 1 })}</span>
                        </div>
                        <div className="flex items-center justify-between rounded-md bg-slate-50 px-2.5 py-1.5">
                            <span className="flex items-center gap-1.5 text-slate-600"><span className="size-2 rounded-xs bg-blue-600" /> SS LT (B)</span>
                            <span className="font-bold text-slate-900 tabular-nums">{formatNumber(comp.ssB, { max: 1 })}</span>
                        </div>
                        <div className="flex items-center justify-between rounded-md bg-slate-50 px-2.5 py-1.5">
                            <span className="flex items-center gap-1.5 text-slate-600"><span className="size-2 rounded-xs bg-sky-400" /> SS Fluct (C)</span>
                            <span className="font-bold text-slate-900 tabular-nums">{formatNumber(comp.ssC, { max: 1 })}</span>
                        </div>
                        <div className="flex items-center justify-between rounded-md bg-slate-50 px-2.5 py-1.5">
                            <span className="flex items-center gap-1.5 text-slate-600"><span className="size-2 rounded-xs bg-amber-500" /> SS Add (D)</span>
                            <span className="font-bold text-slate-900 tabular-nums">{formatNumber(comp.ssD, { max: 1 })}</span>
                        </div>
                    </div>
                </>
            )}
        </ChartCard>
    );
}

/** 8. Arus Barang IN vs OUT vs Net Flow */
export function FlowComposedChart({ data, rangeLabel, className }) {
    const summary = data?.summary ?? { in: 0, out: 0, net: 0, count: 0 };

    return (
        <ChartCard
            className={className}
            title={`Arus Barang IN vs OUT (${rangeLabel})`}
            subtitle="Pergerakan harian termasuk penggantian kerusakan & garis Net Flow"
            badge={
                <span className="rounded-full bg-slate-100 px-2 py-0.5 text-[10px] font-bold text-slate-700">
                    {formatInt(summary.count)} transaksi
                </span>
            }
        >
            {!data?.hasData ? (
                <ChartEmptyState
                    icon={BarChart3}
                    title={`Belum ada mutasi stok (${rangeLabel})`}
                    description="Catat barang masuk atau pengambilan stok agar tren arus barang muncul di sini."
                    ctaLabel="Catat Transaksi"
                    ctaHref="/transactions/create"
                    minHeight="min-h-64"
                />
            ) : (
                <>
                    <div className="h-64 w-full min-w-0">
                        <ResponsiveContainer width="100%" height="100%" minWidth={0}>
                            <ComposedChart data={data.series} margin={{ top: 8, right: 12, left: -12, bottom: 4 }}>
                                <CartesianGrid strokeDasharray="3 3" stroke="#e2e8f0" vertical={false} />
                                <XAxis
                                    dataKey="label"
                                    tick={{ fontSize: 10, fill: '#64748b' }}
                                    tickLine={false}
                                    minTickGap={14}
                                />
                                <YAxis tick={{ fontSize: 11, fill: '#64748b' }} axisLine={false} tickLine={false} />
                                <ReferenceLine y={0} stroke="#94a3b8" />
                                <Tooltip
                                    content={({ active, payload }) => {
                                        if (!active || !payload?.length) return null;
                                        const row = payload[0].payload;
                                        return (
                                            <TooltipBox
                                                title={row.label}
                                                rows={[
                                                    { label: 'Barang Masuk (IN)', value: `+${formatInt(row.in)} pcs`, color: '#059669' },
                                                    { label: 'Barang Keluar (OUT)', value: `-${formatInt(row.out)} pcs`, color: '#dc2626' },
                                                    { label: 'Net Flow', value: `${row.net >= 0 ? '+' : ''}${formatInt(row.net)} pcs`, color: '#2563eb' },
                                                ]}
                                                footer={`Total ${formatInt(row.count)} mutasi pada tanggal ini`}
                                            />
                                        );
                                    }}
                                />
                                <Bar dataKey="in" name="IN" fill="#059669" radius={[3, 3, 0, 0]} maxBarSize={22} />
                                <Bar dataKey="out" name="OUT" fill="#dc2626" radius={[3, 3, 0, 0]} maxBarSize={22} />
                                <Line type="monotone" dataKey="net" name="Net Flow" stroke="#2563eb" strokeWidth={2} dot={false} />
                            </ComposedChart>
                        </ResponsiveContainer>
                    </div>

                    {data.fastMoving?.length > 0 && (
                        <div className="mt-3 flex flex-wrap items-center gap-2 border-t border-slate-100 pt-2.5 text-xs">
                            <span className="font-semibold text-slate-500">Fast-moving:</span>
                            {data.fastMoving.map((item) => (
                                <Link
                                    key={item.id}
                                    href={`/tools/${item.id}`}
                                    className="inline-flex items-center gap-1 rounded-full bg-slate-100 px-2.5 py-0.5 font-mono text-[11px] font-semibold text-slate-700 hover:bg-blue-50 hover:text-blue-700"
                                >
                                    <span className="max-w-36 truncate">{item.name}</span>
                                    <span className="text-red-600">-{formatInt(item.qty)}</span>
                                </Link>
                            ))}
                        </div>
                    )}
                </>
            )}
        </ChartCard>
    );
}

/** 9. Pareto Kode Kerusakan (Bar + % Kumulatif) */
export function DamageParetoChart({ data, rangeLabel, className }) {
    const items = data?.items ?? [];

    return (
        <ChartCard
            className={className}
            title={`Pareto Kerusakan (${rangeLabel})`}
            subtitle="Frekuensi kode kerusakan & kurva persentase kumulatif"
            badge={
                (data?.totalReports ?? 0) > 0 && (
                    <span className="rounded-full bg-red-50 px-2 py-0.5 text-[10px] font-bold text-red-700 ring-1 ring-red-200">
                        {formatInt(data.totalReports)} laporan
                    </span>
                )
            }
        >
            {!data?.hasData ? (
                <ChartEmptyState
                    icon={ShieldAlert}
                    title={`Belum ada laporan kerusakan (${rangeLabel})`}
                    description="Laporan dari Form Kerusakan (QR) akan otomatis membentuk analisis Pareto 80/20."
                    ctaLabel="Buka Form Kerusakan"
                    ctaHref="/damage-reports/create"
                    minHeight="min-h-64"
                />
            ) : (
                <>
                    <div className="h-52 w-full min-w-0">
                        <ResponsiveContainer width="100%" height="100%" minWidth={0}>
                            <ComposedChart data={items} margin={{ top: 8, right: 4, left: -16, bottom: 4 }}>
                                <CartesianGrid strokeDasharray="3 3" stroke="#e2e8f0" vertical={false} />
                                <XAxis dataKey="code" tick={{ fontSize: 11, fill: '#475569', fontWeight: 600 }} tickLine={false} />
                                <YAxis yAxisId="left" allowDecimals={false} tick={{ fontSize: 11, fill: '#64748b' }} axisLine={false} tickLine={false} />
                                <YAxis
                                    yAxisId="right"
                                    orientation="right"
                                    domain={[0, 100]}
                                    tick={{ fontSize: 10, fill: '#64748b' }}
                                    tickFormatter={(val) => `${val}%`}
                                    axisLine={false}
                                    tickLine={false}
                                />
                                <ReferenceLine yAxisId="right" y={80} stroke="#f59e0b" strokeDasharray="4 4" />
                                <Tooltip
                                    content={({ active, payload }) => {
                                        if (!active || !payload?.length) return null;
                                        const row = payload[0].payload;
                                        return (
                                            <TooltipBox
                                                title={`${row.code} · ${row.label}`}
                                                rows={[
                                                    { label: 'Jumlah laporan', value: `${formatInt(row.count)}x`, color: '#dc2626' },
                                                    { label: 'Qty diganti', value: `${formatInt(row.qty)} pcs` },
                                                    { label: 'Kumulatif', value: `${row.cumulativePct}%`, color: '#1e293b' },
                                                ]}
                                            />
                                        );
                                    }}
                                />
                                <Bar yAxisId="left" dataKey="count" fill="#dc2626" radius={[4, 4, 0, 0]} maxBarSize={36} />
                                <Line yAxisId="right" type="monotone" dataKey="cumulativePct" stroke="#1e293b" strokeWidth={2} dot={{ r: 3 }} />
                            </ComposedChart>
                        </ResponsiveContainer>
                    </div>

                    {data.topTools?.length > 0 && (
                        <div className="mt-3 space-y-1 border-t border-slate-100 pt-2.5 text-xs">
                            <p className="text-[11px] font-semibold text-slate-500 uppercase">Tool paling sering rusak</p>
                            {data.topTools.slice(0, 3).map((item) => (
                                <div key={item.id} className="flex items-center justify-between gap-2">
                                    <Link href={`/tools/${item.id}`} className="truncate font-mono text-[11px] font-semibold text-slate-700 hover:text-blue-700 hover:underline">
                                        {item.name}
                                    </Link>
                                    <span className="shrink-0 rounded bg-red-50 px-1.5 py-0.5 text-[10px] font-bold text-red-700 tabular-nums">
                                        {formatInt(item.count)}x
                                    </span>
                                </div>
                            ))}
                        </div>
                    )}
                </>
            )}
        </ChartCard>
    );
}

/** 10. Bar Chart Valuasi Stok Aktual vs Estimasi Order (Rp) */
export function ValuationByGroupBar({ data, className }) {
    const [mode, setMode] = useState('rack');
    const rows = data?.byGroup?.[mode] ?? [];
    const hasData = Boolean(data?.hasData);
    const coverage = data?.coverage ?? { pricedCount: 0, total: 0 };

    return (
        <ChartCard
            className={className}
            title="Valuasi Stok & Estimasi Order (Rp)"
            subtitle="Nilai stok aktual dibanding estimasi biaya order ke Max StandBy"
            badge={
                <span
                    className={cn(
                        'rounded-full px-2 py-0.5 text-[10px] font-bold ring-1',
                        coverage.pricedCount > 0
                            ? 'bg-emerald-50 text-emerald-700 ring-emerald-200'
                            : 'bg-amber-50 text-amber-800 ring-amber-200',
                    )}
                >
                    {formatInt(coverage.pricedCount)}/{formatInt(coverage.total)} item berharga
                </span>
            }
            action={
                <ToggleGroup
                    value={mode}
                    onChange={setMode}
                    options={[
                        { value: 'rack', label: 'Rak' },
                        { value: 'machine', label: 'Mesin' },
                        { value: 'toolType', label: 'Jenis Tool' },
                        { value: 'customer', label: 'Customer' },
                    ]}
                />
            }
        >
            {!hasData || rows.length === 0 ? (
                <ChartEmptyState
                    icon={Banknote}
                    title="Belum ada data harga (Price) master"
                    description="Isi kolom Price pada file Excel master lalu lakukan sinkronisasi agar grafik valuasi Rupiah tampil."
                    ctaLabel="Sinkronisasi Excel"
                    ctaHref="/sync"
                    minHeight="min-h-64"
                />
            ) : (
                <>
                    <div className="h-72 w-full min-w-0">
                        <ResponsiveContainer width="100%" height="100%" minWidth={0}>
                            <BarChart data={rows} margin={{ top: 10, right: 12, left: 4, bottom: rows.length > 5 ? 28 : 4 }}>
                                <CartesianGrid strokeDasharray="3 3" stroke="#e2e8f0" vertical={false} />
                                <XAxis
                                    dataKey="name"
                                    tick={{ fontSize: 11, fill: '#475569' }}
                                    axisLine={{ stroke: '#cbd5e1' }}
                                    tickLine={false}
                                    angle={rows.length > 5 ? -22 : 0}
                                    textAnchor={rows.length > 5 ? 'end' : 'middle'}
                                    interval={0}
                                    tickFormatter={(val) => (String(val).length > 14 ? `${String(val).slice(0, 12)}…` : val)}
                                />
                                <YAxis
                                    width={84}
                                    tick={{ fontSize: 10, fill: '#64748b' }}
                                    axisLine={false}
                                    tickLine={false}
                                    tickFormatter={formatRupiahCompact}
                                />
                                <Tooltip
                                    cursor={{ fill: 'rgba(148,163,184,0.12)' }}
                                    content={({ active, payload }) => {
                                        if (!active || !payload?.length) return null;
                                        const row = payload[0].payload;
                                        return (
                                            <TooltipBox
                                                title={row.name}
                                                rows={[
                                                    { label: 'Nilai Stok Aktual', value: formatRupiah(row.stockValue), color: '#059669' },
                                                    { label: 'Est. Order ke Max', value: formatRupiah(row.orderValue), color: '#2563eb' },
                                                    { label: 'Est. Kurang ke Min', value: formatRupiah(row.shortageValue), color: '#dc2626' },
                                                ]}
                                                footer={`Cakupan harga: ${formatInt(row.pricedCount)}/${formatInt(row.count)} item`}
                                            />
                                        );
                                    }}
                                />
                                <Bar dataKey="stockValue" name="Stok Aktual" fill="#059669" radius={[4, 4, 0, 0]} maxBarSize={28} />
                                <Bar dataKey="orderValue" name="Est. Order Max" fill="#2563eb" radius={[4, 4, 0, 0]} maxBarSize={28} />
                            </BarChart>
                        </ResponsiveContainer>
                    </div>
                    <div className="mt-2 flex flex-wrap items-center justify-center gap-x-4 gap-y-1 text-[11px] font-medium text-slate-600">
                        <span className="flex items-center gap-1.5"><span className="size-2.5 rounded-xs bg-emerald-600" /> Nilai Stok Aktual</span>
                        <span className="flex items-center gap-1.5"><span className="size-2.5 rounded-xs bg-blue-600" /> Estimasi Order ke Max</span>
                    </div>
                </>
            )}
        </ChartCard>
    );
}

/** 11. Daftar Top 8 Tool Nilai Stok & Biaya Order Terbesar (Rp) */
export function TopValuationItemsCard({ data, className }) {
    const [mode, setMode] = useState('stock');
    const isStock = mode === 'stock';
    const items = isStock ? (data?.topValueItems ?? []) : (data?.topOrderCostItems ?? []);
    const maxVal = items.length > 0
        ? Math.max(...items.map((item) => (isStock ? item.stock_value : item.suggested_order_value)), 1)
        : 1;

    return (
        <ChartCard
            className={className}
            title={isStock ? 'Top 8 Nilai Stok Terbesar' : 'Top 8 Biaya Order Terbesar'}
            subtitle={isStock ? 'Item dengan aset stok aktual terbesar (Rp)' : 'Prioritas anggaran order ke Max StandBy (Rp)'}
            action={
                <ToggleGroup
                    value={mode}
                    onChange={setMode}
                    options={[
                        { value: 'stock', label: 'Stok' },
                        { value: 'order', label: 'Biaya Order' },
                    ]}
                />
            }
        >
            {!data?.hasData ? (
                <ChartEmptyState
                    icon={Banknote}
                    title="Belum ada harga tooling"
                    description="Daftar peringkat Rupiah otomatis tampil setelah kolom Price terisi."
                    minHeight="min-h-64"
                />
            ) : items.length === 0 ? (
                <ChartEmptyState
                    icon={Banknote}
                    title={isStock ? 'Belum ada stok bernilai' : 'Tidak ada estimasi biaya order'}
                    description={
                        isStock
                            ? 'Tidak ada item berharga dengan stok lebih dari 0 pada filter ini.'
                            : 'Seluruh item berharga sudah berada di batas Max StandBy.'
                    }
                    minHeight="min-h-64"
                />
            ) : (
                <div className="max-h-80 space-y-2.5 overflow-y-auto pr-1">
                    {items.map((item, idx) => {
                        const totalVal = isStock ? item.stock_value : item.suggested_order_value;
                        const qty = isStock ? item.current_stock : item.suggested_order_qty;
                        const barWidth = Math.min(100, (totalVal / maxVal) * 100);

                        return (
                            <div key={item.id} className="rounded-lg border border-slate-100 bg-slate-50/60 px-3 py-2">
                                <div className="flex items-start justify-between gap-2">
                                    <div className="min-w-0">
                                        <Link
                                            href={`/tools/${item.id}`}
                                            className="flex items-center gap-1.5 font-mono text-xs font-bold text-slate-900 hover:text-blue-700 hover:underline"
                                        >
                                            <span className="inline-flex size-4 shrink-0 items-center justify-center rounded bg-slate-200 text-[10px] font-bold text-slate-700">
                                                {idx + 1}
                                            </span>
                                            <span className="truncate">{item.tools_name_yes}</span>
                                        </Link>
                                        <p className="mt-0.5 truncate text-[11px] text-slate-500">
                                            {formatInt(qty)} pcs × {formatRupiah(item.unit_price)} · Rak {item.rack_location ?? '—'}
                                        </p>
                                    </div>
                                    <div className="shrink-0 text-right">
                                        <p className={cn('text-xs font-extrabold tabular-nums', isStock ? 'text-emerald-700' : 'text-blue-700')}>
                                            {formatRupiah(totalVal)}
                                        </p>
                                        <p className="text-[10px] text-slate-500 tabular-nums">{item.share_pct}% porsi</p>
                                    </div>
                                </div>
                                <div className="mt-1.5 h-1.5 w-full overflow-hidden rounded-full bg-slate-200/70">
                                    <div
                                        className={cn('h-full rounded-full transition-all', isStock ? 'bg-emerald-600' : 'bg-blue-600')}
                                        style={{ width: `${barWidth}%` }}
                                    />
                                </div>
                            </div>
                        );
                    })}
                </div>
            )}
        </ChartCard>
    );
}