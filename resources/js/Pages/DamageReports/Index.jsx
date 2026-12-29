import { Link, router, usePage } from '@inertiajs/react';
import { Check, ChevronDown, ClipboardList, FileSpreadsheet, Printer, ScanLine, Search, X } from 'lucide-react';
import { useEffect, useMemo, useRef, useState } from 'react';
import Pagination from '@/Components/Pagination';
import { Button, Card, EmptyState, Field, Input, Select, cn } from '@/Components/ui';
import AppLayout from '@/Layouts/AppLayout';
import PicLayout from '@/Layouts/PicLayout';
import { daysAgo, formatInt, formatSigned } from '@/lib/format';
import { buildUrl, cleanParams } from '@/lib/urls';

const EMPTY_FILTERS = {
    date_from: '',
    date_to: '',
    shift: '',
    damage_reason: '',
    action: '',
    operator: '',
    search: '',
    tool_id: '',
    count: '',
    review: '',
};

export default function Index({ reports, filters, reasons, actions, attention = {}, tools = [] }) {
    const isAdmin = Boolean(usePage().props.auth?.user?.is_admin);
    const [form, setForm] = useState({ ...EMPTY_FILTERS, ...filters });
    const debounceRef = useRef(null);

    useEffect(() => {
        return () => {
            if (debounceRef.current) clearTimeout(debounceRef.current);
        };
    }, []);

    const apply = (next = form) => {
        if (debounceRef.current) clearTimeout(debounceRef.current);
        router.get('/damage-reports', cleanParams(next), { preserveState: true, preserveScroll: true, replace: true });
    };

    const scheduleApply = (next) => {
        if (debounceRef.current) clearTimeout(debounceRef.current);
        debounceRef.current = setTimeout(() => {
            apply(next);
        }, 400);
    };

    const setAndApply = (key) => (event) => {
        const next = { ...form, [key]: event.target.value };
        setForm(next);
        apply(next);
    };

    const setAndDebouncedApply = (key) => (event) => {
        const next = { ...form, [key]: event.target.value };
        setForm(next);
        scheduleApply(next);
    };

    const submit = (event) => {
        event.preventDefault();
        apply();
    };

    const reset = () => {
        setForm(EMPTY_FILTERS);
        apply(EMPTY_FILTERS);
    };

    const quickRange = (days) => {
        const next = { ...form, date_from: daysAgo(days), date_to: daysAgo(0) };
        setForm(next);
        apply(next);
    };

    const exportUrl = useMemo(() => {
        const params = new URLSearchParams();
        Object.entries(form).forEach(([key, value]) => {
            if (value !== null && value !== undefined && String(value).trim() !== '') {
                params.set(key, String(value).trim());
            }
        });
        const query = params.toString();
        return query ? `/damage-reports/export?${query}` : '/damage-reports/export';
    }, [form]);

    const headerActions = (
        <div className="flex w-full flex-col gap-2 sm:w-auto sm:flex-row sm:items-center">
            <a
                href={exportUrl}
                className="inline-flex min-h-11 w-full items-center justify-center gap-2 rounded-lg border border-emerald-600 bg-emerald-50 px-3.5 py-2 text-sm font-semibold text-emerald-800 shadow-2xs transition hover:bg-emerald-600 hover:text-white sm:min-h-0 sm:w-auto"
            >
                <FileSpreadsheet className="size-4 shrink-0" />
                <span>Download Riwayat Kerusakan</span>
            </a>
            <Button
                as={Link}
                href="/damage-reports/create"
                className="min-h-11 w-full justify-center sm:min-h-0 sm:w-auto"
            >
                <ScanLine className="size-4 shrink-0" />
                <span>Form Kerusakan</span>
            </Button>
        </div>
    );

    const content = (
        <>
            <AttentionFilters
                attention={attention}
                active={form}
                onPick={(patch) => {
                    const next = { ...form, count: '', review: '', ...patch };
                    setForm(next);
                    apply(next);
                }}
            />

            <Card className="overflow-visible">
                <form
                    onSubmit={submit}
                    className="grid gap-3 border-b border-slate-200 p-3.5 sm:grid-cols-2 sm:p-4 lg:grid-cols-4 xl:grid-cols-8"
                >
                    <Field label="Dari">
                        <Input
                            type="date"
                            value={form.date_from}
                            onChange={setAndApply('date_from')}
                            className="text-base md:text-sm"
                        />
                    </Field>
                    <Field label="Sampai">
                        <Input
                            type="date"
                            value={form.date_to}
                            onChange={setAndApply('date_to')}
                            className="text-base md:text-sm"
                        />
                    </Field>
                    <Field label="Shift">
                        <Select
                            value={form.shift}
                            onChange={setAndApply('shift')}
                            className="text-base md:text-sm"
                        >
                            <option value="">Semua</option>
                            {[1, 2, 3].map((shift) => (
                                <option key={shift} value={shift}>
                                    Shift {shift}
                                </option>
                            ))}
                        </Select>
                    </Field>
                    <Field label="Alasan">
                        <Select
                            value={form.damage_reason}
                            onChange={setAndApply('damage_reason')}
                            className="text-base md:text-sm"
                        >
                            <option value="">Semua</option>
                            {reasons.map((reason) => (
                                <option key={reason.value} value={reason.value}>
                                    {reason.label}
                                </option>
                            ))}
                        </Select>
                    </Field>
                    <Field label="Tindakan">
                        <Select
                            value={form.action}
                            onChange={setAndApply('action')}
                            className="text-base md:text-sm"
                        >
                            <option value="">Semua</option>
                            {actions.map((action) => (
                                <option key={action.value} value={action.value}>
                                    {action.label}
                                </option>
                            ))}
                        </Select>
                    </Field>
                    <Field label="Operator">
                        <Input
                            value={form.operator}
                            onChange={setAndDebouncedApply('operator')}
                            placeholder="Nama"
                            className="text-base md:text-sm"
                        />
                    </Field>
                    <Field label="Cari" className="sm:col-span-2 lg:col-span-2 xl:col-span-2">
                        <ToolSearchCombobox
                            tools={tools}
                            selectedToolId={form.tool_id}
                            searchText={form.search}
                            onSelectTool={(tool) => {
                                const next = {
                                    ...form,
                                    tool_id: String(tool.id),
                                    search: '',
                                };
                                setForm(next);
                                apply(next);
                            }}
                            onChangeSearch={(text) => {
                                const next = {
                                    ...form,
                                    tool_id: '',
                                    search: text,
                                };
                                setForm(next);
                                scheduleApply(next);
                            }}
                            onClear={() => {
                                const next = {
                                    ...form,
                                    tool_id: '',
                                    search: '',
                                };
                                setForm(next);
                                apply(next);
                            }}
                        />
                    </Field>
                    <div className="flex flex-wrap items-center gap-2 sm:col-span-2 lg:col-span-4 xl:col-span-8">
                        <Button type="button" variant="ghost" size="sm" onClick={reset} className="min-h-9.5 sm:min-h-0">
                            <X className="size-4" /> Reset
                        </Button>
                        <span className="mx-0.5 h-5 w-px bg-slate-200" />
                        <Button
                            type="button"
                            variant="outline"
                            size="xs"
                            onClick={() => quickRange(0)}
                            className="min-h-9 px-3 sm:min-h-0 sm:px-2.5"
                        >
                            Hari ini
                        </Button>
                        <Button
                            type="button"
                            variant="outline"
                            size="xs"
                            onClick={() => quickRange(6)}
                            className="min-h-9 px-3 sm:min-h-0 sm:px-2.5"
                        >
                            7 hari
                        </Button>
                        <Button
                            type="button"
                            variant="outline"
                            size="xs"
                            onClick={() => quickRange(29)}
                            className="min-h-9 px-3 sm:min-h-0 sm:px-2.5"
                        >
                            30 hari
                        </Button>
                    </div>
                </form>

                {reports.data.length === 0 ? (
                    <EmptyState
                        icon={ClipboardList}
                        title="Belum ada laporan"
                        description="Laporan dari form QR akan muncul di sini."
                    />
                ) : (
                    <>
                        {/* 1. TAMPILAN PC / TABLET BESAR (md ke atas) */}
                        <div className="hidden overflow-x-auto md:block">
                            <table className="w-full min-w-275 text-sm">
                                <thead className="bg-slate-800 text-[11px] font-bold tracking-wide text-white uppercase">
                                    <tr>
                                        <th className="px-3 py-2.5 text-left">No. Laporan</th>
                                        <th className="px-3 py-2.5 text-left">Waktu</th>
                                        <th className="px-3 py-2.5 text-left">Item Tooling</th>
                                        <th className="px-3 py-2.5 text-left">Operator</th>
                                        <th className="px-3 py-2.5 text-left">Alasan</th>
                                        <th className="px-3 py-2.5 text-left">Tindakan</th>
                                        <th className="px-3 py-2.5 text-right">Qty</th>
                                        <th className="px-3 py-2.5 text-right">Shot Count</th>
                                        <th className="px-3 py-2.5 text-right">Stok</th>
                                        <th className="px-3 py-2.5 text-center">Slip</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-slate-100">
                                    {reports.data.map((report) => (
                                        <tr key={report.id} className="hover:bg-blue-50/60">
                                            <td className="px-3 py-2">
                                                <Link
                                                    href={`/damage-reports/${report.id}`}
                                                    className="font-mono text-xs font-bold text-blue-700 hover:underline"
                                                >
                                                    {report.report_no}
                                                </Link>
                                            </td>
                                            <td className="px-3 py-2 whitespace-nowrap text-slate-600">
                                                {report.reported_at_display}{report.replaced_at_display && ` · diganti ${report.replaced_at_display}`}
                                            </td>
                                            <td className="px-3 py-2">
                                                {report.tool ? (
                                                    <>
                                                        {isAdmin ? (
                                                            <Link
                                                                href={`/tools/${report.tool.id}`}
                                                                className="font-mono text-[13px] font-bold hover:text-blue-700"
                                                            >
                                                                {report.tool.tools_name_yes}
                                                            </Link>
                                                        ) : (
                                                            <span className="font-mono text-[13px] font-bold">
                                                                {report.tool.tools_name_yes}
                                                            </span>
                                                        )}
                                                        <p className="text-xs text-slate-500">
                                                            {report.tool.machine_name} · Rak{' '}
                                                            {report.tool.rack_location ?? '—'}
                                                        </p>
                                                    </>
                                                ) : (
                                                    '—'
                                                )}
                                            </td>
                                            <td className="px-3 py-2">
                                                <p className="font-semibold">{report.operator_name}</p>
                                                <p className="text-xs text-slate-500">Shift {report.shift}</p>
                                            </td>
                                            <td className="px-3 py-2">{report.damage_reason_label}</td>
                                            <td className="px-3 py-2">
                                                <span
                                                    className={cn(
                                                        'rounded px-1.5 py-0.5 text-[11px] font-bold',
                                                        report.cuts_stock
                                                            ? 'bg-red-50 text-red-700'
                                                            : 'bg-blue-50 text-blue-700',
                                                    )}
                                                >
                                                    {report.cuts_stock ? 'REPLACE NEW' : 'REGRIND / REPAIR'}
                                                </span>
                                                {report.station_codes?.length > 1 && (
                                                    <p className="mt-0.5 text-[11px] font-semibold text-slate-600">
                                                        Station {report.station_codes.join(', ')}
                                                    </p>
                                                )}
                                            </td>
                                            <td className="px-3 py-2 text-right font-bold tabular-nums">
                                                {formatInt(report.qty_replaced)}
                                            </td>
                                            <td className="px-3 py-2 text-right tabular-nums">
                                                {report.count_pending ? (
                                                    <Link
                                                        href={`/damage-reports/${report.id}`}
                                                        className={cn(
                                                            'inline-flex rounded px-1.5 py-0.5 text-[11px] font-bold whitespace-nowrap ring-1 ring-inset',
                                                            report.count_overdue
                                                                ? 'bg-red-50 text-red-700 ring-red-600/30'
                                                                : 'bg-amber-50 text-amber-800 ring-amber-600/30',
                                                        )}
                                                        title="Klik untuk mengisi angka counter"
                                                    >
                                                        {report.count_overdue ? 'Count > 24 jam' : 'Menunggu count'}
                                                    </Link>
                                                ) : (
                                                    formatInt(report.actual_shot_count)
                                                )}
                                                {report.life_time_usage_pct !== null && (
                                                    <p className="text-[11px] text-slate-500">
                                                        {report.life_time_usage_pct}% LT
                                                    </p>
                                                )}
                                                {report.shot_variance !== null && report.shot_variance !== 0 && (
                                                    <p
                                                        className={cn(
                                                            'text-[11px]',
                                                            report.shot_variance < 0
                                                                ? 'text-amber-700'
                                                                : 'text-slate-500',
                                                        )}
                                                    >
                                                        {formatSigned(report.shot_variance)} vs sistem
                                                    </p>
                                                )}
                                                {report.awaiting_review && (
                                                    <p className="mt-0.5 text-[11px] font-bold text-amber-700">
                                                        Perlu ditinjau
                                                    </p>
                                                )}
                                            </td>
                                            <td className="px-3 py-2 text-right whitespace-nowrap tabular-nums">
                                                {formatInt(report.stock_before)} → <b>{formatInt(report.stock_after)}</b>
                                            </td>
                                            <td className="px-3 py-2 text-center">
                                                <Button
                                                    as={Link}
                                                    href={buildUrl(`/damage-reports/${report.id}`, { print: 1 })}
                                                    variant="outline"
                                                    size="xs"
                                                    title="Cetak slip"
                                                >
                                                    <Printer className="size-3.5" />
                                                </Button>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>

                        {/* 2. TAMPILAN HP (di bawah md) */}
                        <div className="block space-y-3 bg-slate-50/70 p-3 md:hidden">
                            {reports.data.map((report) => (
                                <div
                                    key={report.id}
                                    className="space-y-3 rounded-xl border border-slate-200 bg-white p-3.5 shadow-2xs"
                                >
                                    {/* Baris Atas: No. Laporan + Waktu + Badge Tindakan */}
                                    <div className="flex items-start justify-between gap-2">
                                        <div className="min-w-0">
                                            <Link
                                                href={`/damage-reports/${report.id}`}
                                                className="font-mono text-xs font-extrabold text-blue-700 hover:underline"
                                            >
                                                {report.report_no}
                                            </Link>
                                            <p className="mt-0.5 text-[11px] text-slate-500">
                                                {report.reported_at_display}{report.replaced_at_display && ` · diganti ${report.replaced_at_display}`}
                                            </p>
                                        </div>
                                        <div className="shrink-0 text-right">
                                            <span
                                                className={cn(
                                                    'inline-block rounded px-2 py-0.5 text-[10px] font-bold',
                                                    report.cuts_stock
                                                        ? 'bg-red-50 text-red-700'
                                                        : 'bg-blue-50 text-blue-700',
                                                )}
                                            >
                                                {report.cuts_stock ? 'REPLACE NEW' : 'REGRIND / REPAIR'}
                                            </span>
                                            {report.station_codes?.length > 1 && (
                                                <p className="mt-0.5 text-[10px] font-semibold text-slate-600">
                                                    Station {report.station_codes.join(', ')}
                                                </p>
                                            )}
                                        </div>
                                    </div>

                                    {/* Identitas Item Tooling */}
                                    <div className="rounded-lg bg-slate-50 px-3 py-2">
                                        {report.tool ? (
                                            <>
                                                {isAdmin ? (
                                                    <Link
                                                        href={`/tools/${report.tool.id}`}
                                                        className="block font-mono text-sm font-bold text-slate-900 hover:text-blue-700"
                                                    >
                                                        {report.tool.tools_name_yes}
                                                    </Link>
                                                ) : (
                                                    <p className="font-mono text-sm font-bold text-slate-900">
                                                        {report.tool.tools_name_yes}
                                                    </p>
                                                )}
                                                <p className="mt-0.5 text-xs text-slate-500">
                                                    {report.tool.machine_name} · Rak {report.tool.rack_location ?? '—'}
                                                </p>
                                            </>
                                        ) : (
                                            <p className="text-xs text-slate-500">Item tooling tidak tersedia</p>
                                        )}
                                    </div>

                                    {/* Grid Detail Operator, Alasan, Qty, Stok, Shot Count */}
                                    <div className="grid grid-cols-2 gap-x-3 gap-y-2 text-xs">
                                        <div>
                                            <span className="block text-[11px] text-slate-400">Operator</span>
                                            <span className="font-semibold text-slate-800">{report.operator_name}</span>
                                            <span className="block text-[11px] text-slate-500">
                                                Shift {report.shift}
                                            </span>
                                        </div>
                                        <div>
                                            <span className="block text-[11px] text-slate-400">Alasan</span>
                                            <span className="font-medium text-slate-800">
                                                {report.damage_reason_label}
                                            </span>
                                        </div>
                                        <div>
                                            <span className="block text-[11px] text-slate-400">Qty &amp; Stok</span>
                                            <span className="font-bold text-slate-900 tabular-nums">
                                                {formatInt(report.qty_replaced)} pcs
                                            </span>
                                            <span className="block text-[11px] text-slate-500 tabular-nums">
                                                Stok: {formatInt(report.stock_before)} →{' '}
                                                <b className="text-slate-700">{formatInt(report.stock_after)}</b>
                                            </span>
                                        </div>
                                        <div>
                                            <span className="block text-[11px] text-slate-400">Shot Count</span>
                                            {report.count_pending ? (
                                                <Link
                                                    href={`/damage-reports/${report.id}`}
                                                    className={cn(
                                                        'mt-0.5 inline-flex rounded px-1.5 py-0.5 text-[11px] font-bold ring-1 ring-inset',
                                                        report.count_overdue
                                                            ? 'bg-red-50 text-red-700 ring-red-600/30'
                                                            : 'bg-amber-50 text-amber-800 ring-amber-600/30',
                                                    )}
                                                >
                                                    {report.count_overdue ? 'Count > 24 jam' : 'Menunggu count'}
                                                </Link>
                                            ) : (
                                                <span className="font-semibold text-slate-800 tabular-nums">
                                                    {formatInt(report.actual_shot_count)}
                                                </span>
                                            )}
                                            {report.life_time_usage_pct !== null && (
                                                <span className="block text-[11px] text-slate-500">
                                                    {report.life_time_usage_pct}% LT
                                                </span>
                                            )}
                                            {report.shot_variance !== null && report.shot_variance !== 0 && (
                                                <span
                                                    className={cn(
                                                        'block text-[11px]',
                                                        report.shot_variance < 0
                                                            ? 'text-amber-700'
                                                            : 'text-slate-500',
                                                    )}
                                                >
                                                    {formatSigned(report.shot_variance)} vs sistem
                                                </span>
                                            )}
                                            {report.awaiting_review && (
                                                <span className="block text-[11px] font-bold text-amber-700">
                                                    Perlu ditinjau
                                                </span>
                                            )}
                                        </div>
                                    </div>

                                    {/* Tombol Aksi Ramah Layar Sentuh */}
                                    <div className="flex items-center justify-end gap-2 border-t border-slate-100 pt-2.5">
                                        <Link
                                            href={`/damage-reports/${report.id}`}
                                            className="inline-flex min-h-10 flex-1 items-center justify-center rounded-lg border border-slate-300 bg-white px-3 text-xs font-semibold text-slate-700 transition hover:bg-slate-50"
                                        >
                                            Detail Laporan
                                        </Link>
                                        <Link
                                            href={buildUrl(`/damage-reports/${report.id}`, { print: 1 })}
                                            className="inline-flex min-h-10 items-center justify-center gap-1.5 rounded-lg border border-slate-300 bg-slate-50 px-3 text-xs font-semibold text-slate-700 transition hover:bg-slate-100"
                                            title="Cetak slip"
                                        >
                                            <Printer className="size-4" />
                                            <span>Slip</span>
                                        </Link>
                                    </div>
                                </div>
                            ))}
                        </div>
                    </>
                )}

                <Pagination meta={reports.meta} links={reports.links} />
            </Card>
        </>
    );

    if (isAdmin) {
        return (
            <AppLayout
                title="Riwayat Laporan Kerusakan"
                subtitle="Seluruh laporan kerusakan & penggantian part dari form QR"
                actions={headerActions}
            >
                {content}
            </AppLayout>
        );
    }

    return (
        <PicLayout showMenuButton>
            <div className="mb-5 flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h1 className="text-lg font-extrabold tracking-tight text-slate-900 sm:text-xl">
                        Riwayat Laporan Saya
                    </h1>
                    <p className="text-xs text-slate-500 sm:text-sm">
                        Laporan kerusakan &amp; penggantian part yang Anda buat
                    </p>
                </div>
                {headerActions}
            </div>
            {content}
        </PicLayout>
    );
}

/** Combobox pencarian berbasis master Item Tooling dengan fallback teks bebas. */
function ToolSearchCombobox({ tools, selectedToolId, searchText, onSelectTool, onChangeSearch, onClear }) {
    const containerRef = useRef(null);
    const [open, setOpen] = useState(false);
    const [highlightIndex, setHighlightIndex] = useState(-1);

    const selectedTool = useMemo(
        () => tools.find((tool) => String(tool.id) === String(selectedToolId)) ?? null,
        [tools, selectedToolId],
    );

    const [query, setQuery] = useState(() => selectedTool?.tools_name_yes ?? searchText ?? '');

    useEffect(() => {
        if (selectedTool) {
            setQuery(selectedTool.tools_name_yes);
        } else {
            setQuery(searchText ?? '');
        }
    }, [selectedTool, searchText]);

    useEffect(() => {
        const handleOutsideClick = (event) => {
            if (containerRef.current && !containerRef.current.contains(event.target)) {
                setOpen(false);
                setHighlightIndex(-1);
            }
        };
        document.addEventListener('mousedown', handleOutsideClick);
        return () => document.removeEventListener('mousedown', handleOutsideClick);
    }, []);

    const filteredTools = useMemo(() => {
        const keyword = query.trim().toLowerCase();
        if (!keyword || (selectedTool && keyword === selectedTool.tools_name_yes.toLowerCase())) {
            return tools;
        }
        return tools.filter((tool) => {
            const name = (tool.tools_name_yes ?? '').toLowerCase();
            const machine = (tool.machine_name ?? '').toLowerCase();
            const rack = (tool.rack_location ?? '').toLowerCase();
            return name.includes(keyword) || machine.includes(keyword) || rack.includes(keyword);
        });
    }, [tools, query, selectedTool]);

    const handleSelect = (tool) => {
        setQuery(tool.tools_name_yes);
        setOpen(false);
        setHighlightIndex(-1);
        onSelectTool(tool);
    };

    const handleKeyDown = (event) => {
        if (!open && (event.key === 'ArrowDown' || event.key === 'ArrowUp')) {
            setOpen(true);
            return;
        }
        if (!open) return;

        if (event.key === 'ArrowDown') {
            event.preventDefault();
            setHighlightIndex((prev) => (prev + 1 < filteredTools.length ? prev + 1 : 0));
        } else if (event.key === 'ArrowUp') {
            event.preventDefault();
            setHighlightIndex((prev) => (prev - 1 >= 0 ? prev - 1 : filteredTools.length - 1));
        } else if (event.key === 'Enter' && highlightIndex >= 0 && filteredTools[highlightIndex]) {
            event.preventDefault();
            handleSelect(filteredTools[highlightIndex]);
        } else if (event.key === 'Escape') {
            setOpen(false);
            setHighlightIndex(-1);
        }
    };

    return (
        <div ref={containerRef} className="relative">
            <div className="relative flex items-center">
                <Search className="pointer-events-none absolute left-2.5 size-3.5 text-slate-400" />
                <input
                    type="text"
                    value={query}
                    onFocus={() => setOpen(true)}
                    onChange={(event) => {
                        const val = event.target.value;
                        setQuery(val);
                        setOpen(true);
                        setHighlightIndex(-1);
                        onChangeSearch(val);
                    }}
                    onKeyDown={handleKeyDown}
                    placeholder="Pilih Item Tooling / No. laporan"
                    className={cn(
                        'w-full rounded-lg border bg-white py-1.5 pr-14 pl-8 text-base text-slate-900 placeholder:text-slate-400 focus:border-blue-600 focus:ring-2 focus:ring-blue-600/20 focus:outline-none md:text-sm',
                        selectedTool ? 'border-blue-600 font-mono font-bold md:text-xs' : 'border-slate-300',
                    )}
                />
                <div className="absolute right-1.5 flex items-center gap-0.5">
                    {query && (
                        <button
                            type="button"
                            onClick={() => {
                                setQuery('');
                                setOpen(false);
                                setHighlightIndex(-1);
                                onClear();
                            }}
                            title="Hapus pilihan"
                            className="rounded p-1.5 text-slate-400 hover:bg-slate-100 hover:text-slate-700 md:p-1"
                        >
                            <X className="size-3.5" />
                        </button>
                    )}
                    <button
                        type="button"
                        onClick={() => setOpen((prev) => !prev)}
                        tabIndex={-1}
                        className="rounded p-1.5 text-slate-400 hover:bg-slate-100 hover:text-slate-700 md:p-1"
                    >
                        <ChevronDown className={cn('size-3.5 transition-transform', open && 'rotate-180')} />
                    </button>
                </div>
            </div>

            {open && (
                <div className="absolute right-0 left-0 z-30 mt-1 max-h-64 overflow-y-auto rounded-lg border border-slate-200 bg-white py-1 shadow-lg">
                    {filteredTools.length === 0 ? (
                        <div className="px-3 py-2.5 text-xs text-slate-500">
                            Item tooling tidak ditemukan. Mencari sebagai teks bebas...
                        </div>
                    ) : (
                        filteredTools.map((tool, idx) => {
                            const isSelected = String(tool.id) === String(selectedToolId);
                            const isHighlighted = idx === highlightIndex;

                            return (
                                <button
                                    key={tool.id}
                                    type="button"
                                    onClick={() => handleSelect(tool)}
                                    onMouseEnter={() => setHighlightIndex(idx)}
                                    className={cn(
                                        'flex min-h-11 w-full items-center justify-between gap-2 px-3 py-2 text-left transition md:min-h-0',
                                        isHighlighted ? 'bg-blue-50' : 'hover:bg-slate-50',
                                        isSelected && 'bg-blue-50/80',
                                    )}
                                >
                                    <div className="min-w-0">
                                        <p className="truncate font-mono text-xs font-bold text-slate-900">
                                            {tool.tools_name_yes}
                                        </p>
                                        <p className="truncate text-[11px] text-slate-500">
                                            {tool.machine_name ?? '—'} · Rak {tool.rack_location ?? '—'}
                                        </p>
                                    </div>
                                    {isSelected && <Check className="size-4 shrink-0 text-blue-600" />}
                                </button>
                            );
                        })
                    )}
                </div>
            )}
        </div>
    );
}

/** Filter cepat untuk laporan yang butuh tindakan (count tertunda / selisih negatif). */
function AttentionFilters({ attention, active, onPick }) {
    const chips = [
        { key: 'all', label: 'Semua laporan', patch: {}, isActive: !active.count && !active.review },
        {
            key: 'pending',
            label: 'Menunggu count',
            count: attention.count_pending,
            patch: { count: 'pending' },
            isActive: active.count === 'pending',
            tone: 'amber',
        },
        {
            key: 'overdue',
            label: 'Count > 24 jam',
            count: attention.count_overdue,
            patch: { count: 'overdue' },
            isActive: active.count === 'overdue',
            tone: 'red',
        },
        {
            key: 'review',
            label: 'Perlu ditinjau',
            count: attention.needs_review,
            patch: { review: 'needed' },
            isActive: active.review === 'needed',
            tone: 'amber',
        },
    ];

    return (
        <div className="mb-4 flex flex-wrap gap-2">
            {chips.map((chip) => (
                <button
                    key={chip.key}
                    type="button"
                    onClick={() => onPick(chip.patch)}
                    aria-pressed={chip.isActive}
                    className={cn(
                        'inline-flex min-h-9.5 items-center gap-1.5 rounded-full border px-3 py-1.5 text-xs font-semibold transition sm:min-h-0',
                        chip.isActive
                            ? 'border-slate-900 bg-slate-900 text-white'
                            : 'border-slate-300 bg-white text-slate-700 hover:bg-slate-50',
                    )}
                >
                    {chip.label}
                    {chip.count > 0 && (
                        <span
                            className={cn(
                                'rounded-full px-1.5 text-[10px] font-extrabold',
                                chip.tone === 'red' ? 'bg-red-600 text-white' : 'bg-amber-400 text-slate-950',
                            )}
                        >
                            {chip.count}
                        </span>
                    )}
                </button>
            ))}
        </div>
    );
}