import { Link, router } from '@inertiajs/react';
import { Check, ChevronDown, FileSpreadsheet, PackagePlus, Printer, RotateCcw, Search, X } from 'lucide-react';
import { useEffect, useMemo, useRef, useState } from 'react';
import { Button, Card, Field, Input, cn } from '@/Components/ui';
import AppLayout from '@/Layouts/AppLayout';
import { formatInt } from '@/lib/format';

export default function InHistory({ transactions, tools = [], filters = {}, summary = {} }) {
    const [dateFrom, setDateFrom] = useState(filters.date_from ?? '');
    const [dateTo, setDateTo] = useState(filters.date_to ?? '');
    const [toolId, setToolId] = useState(filters.tool_id ? String(filters.tool_id) : '');
    const [search, setSearch] = useState(filters.search ?? '');
    const isFirstRender = useRef(true);

    const applyFilters = (next) => {
        const params = {};
        if (next.date_from) params.date_from = next.date_from;
        if (next.date_to) params.date_to = next.date_to;
        if (next.tool_id) params.tool_id = next.tool_id;
        if (next.search?.trim()) params.search = next.search.trim();

        router.get('/transactions/in/history', params, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
        });
    };

    // Debounce 400ms khusus input pencarian teks
    useEffect(() => {
        if (isFirstRender.current) {
            isFirstRender.current = false;
            return;
        }
        const timer = setTimeout(() => {
            applyFilters({
                date_from: dateFrom,
                date_to: dateTo,
                tool_id: toolId,
                search,
            });
        }, 400);

        return () => clearTimeout(timer);
    }, [search]);

    const handleDateFromChange = (value) => {
        setDateFrom(value);
        applyFilters({ date_from: value, date_to: dateTo, tool_id: toolId, search });
    };

    const handleDateToChange = (value) => {
        setDateTo(value);
        applyFilters({ date_from: dateFrom, date_to: value, tool_id: toolId, search });
    };

    const handleToolChange = (value) => {
        setToolId(value);
        applyFilters({ date_from: dateFrom, date_to: dateTo, tool_id: value, search });
    };

    const resetFilters = () => {
        setDateFrom('');
        setDateTo('');
        setToolId('');
        setSearch('');
        router.get('/transactions/in/history', {}, { preserveState: true, replace: true });
    };

    const exportUrl = useMemo(() => {
        const params = new URLSearchParams();
        if (dateFrom) params.set('date_from', dateFrom);
        if (dateTo) params.set('date_to', dateTo);
        if (toolId) params.set('tool_id', toolId);
        if (search.trim()) params.set('search', search.trim());
        const query = params.toString();
        return query ? `/transactions/in/history/export?${query}` : '/transactions/in/history/export';
    }, [dateFrom, dateTo, toolId, search]);

    const hasActiveFilter = Boolean(dateFrom || dateTo || toolId || search.trim());
    const rows = transactions?.data ?? [];

    return (
        <AppLayout
            title="Riwayat Transaksi IN"
            subtitle="Histori penerimaan barang tooling dari supplier / vendor beserta slip bukti masuk"
            actions={
                <div className="flex flex-wrap items-center gap-2">
                    <a
                        href={exportUrl}
                        className="inline-flex items-center gap-2 rounded-lg border border-emerald-600 bg-emerald-50 px-3.5 py-2 text-sm font-semibold text-emerald-800 shadow-2xs transition hover:bg-emerald-600 hover:text-white"
                    >
                        <FileSpreadsheet className="size-4" />
                        Download Total Riwayat
                    </a>
                    <Link href="/transactions/in">
                        <Button>
                            <PackagePlus className="size-4" />
                            Input Transaksi IN
                        </Button>
                    </Link>
                </div>
            }
        >
            <div className="space-y-5">
                {/* Filter Otomatis */}
                <Card className="overflow-visible p-4 sm:p-5">
                    <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-12">
                        <div className="lg:col-span-2">
                            <Field label="Dari Tanggal">
                                <Input
                                    type="date"
                                    value={dateFrom}
                                    onChange={(e) => handleDateFromChange(e.target.value)}
                                />
                            </Field>
                        </div>

                        <div className="lg:col-span-2">
                            <Field label="Sampai Tanggal">
                                <Input
                                    type="date"
                                    value={dateTo}
                                    onChange={(e) => handleDateToChange(e.target.value)}
                                />
                            </Field>
                        </div>

                        <div className="lg:col-span-4">
                            <Field label="Item Tooling">
                                <ToolFilterCombobox
                                    tools={tools}
                                    selectedToolId={toolId}
                                    onSelect={(tool) => handleToolChange(String(tool.id))}
                                    onClear={() => handleToolChange('')}
                                />
                            </Field>
                        </div>

                        <div className="lg:col-span-4">
                            <Field label="Cari No. PO / Surat Jalan / Supplier">
                                <div className="relative flex items-center">
                                    <Search className="pointer-events-none absolute left-3 size-4 text-slate-400" />
                                    <Input
                                        type="text"
                                        value={search}
                                        onChange={(e) => setSearch(e.target.value)}
                                        placeholder="Ketik No. PO, Surat Jalan, atau Supplier..."
                                        className="pr-8 pl-9"
                                    />
                                    {search && (
                                        <button
                                            type="button"
                                            onClick={() => setSearch('')}
                                            className="absolute right-2 rounded p-1 text-slate-400 hover:bg-slate-100 hover:text-slate-700"
                                            title="Hapus pencarian"
                                        >
                                            <X className="size-4" />
                                        </button>
                                    )}
                                </div>
                            </Field>
                        </div>
                    </div>

                    <div className="mt-4 flex flex-wrap items-center justify-between gap-2 border-t border-slate-100 pt-3 text-xs text-slate-600">
                        <div className="flex flex-wrap items-center gap-4">
                            <span>
                                Total transaksi: <b className="text-slate-900">{formatInt(summary.total_transactions ?? 0)}</b>
                            </span>
                            <span>
                                Total diterima:{' '}
                                <b className="text-emerald-700">+{formatInt(summary.total_qty ?? 0)} pcs</b>
                            </span>
                        </div>
                        {hasActiveFilter && (
                            <Button type="button" variant="ghost" onClick={resetFilters} className="h-8 px-2.5 text-xs">
                                <RotateCcw className="size-3.5" />
                                Reset Filter
                            </Button>
                        )}
                    </div>
                </Card>

                {/* Tabel Riwayat Transaksi IN */}
                <Card className="overflow-hidden">
                    <div className="overflow-x-auto">
                        <table className="min-w-full divide-y divide-slate-200 text-sm">
                            <thead className="bg-slate-50 text-left text-xs font-bold tracking-wider text-slate-600 uppercase">
                                <tr>
                                    <th className="px-4 py-3">Tanggal</th>
                                    <th className="px-4 py-3">Item Tooling</th>
                                    <th className="px-4 py-3">Supplier / Vendor</th>
                                    <th className="px-4 py-3 text-right">Jumlah Diterima (pcs)</th>
                                    <th className="px-4 py-3">No. PO / Surat Jalan</th>
                                    <th className="px-4 py-3">Catatan</th>
                                    <th className="px-4 py-3 text-center">Slip Cetak</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-200 bg-white">
                                {rows.length === 0 ? (
                                    <tr>
                                        <td colSpan={7} className="px-4 py-10 text-center text-sm text-slate-500">
                                            Belum ada data riwayat transaksi IN yang sesuai.
                                        </td>
                                    </tr>
                                ) : (
                                    rows.map((item) => (
                                        <tr key={item.id} className="hover:bg-slate-50/80">
                                            <td className="whitespace-nowrap px-4 py-3 font-medium text-slate-800">
                                                {item.transaction_date}
                                            </td>
                                            <td className="px-4 py-3">
                                                <p className="font-mono text-xs font-bold text-slate-900">
                                                    {item.tool?.tools_name_yes}
                                                </p>
                                                <p className="text-xs text-slate-500">
                                                    {item.tool?.machine_name} · Rak {item.tool?.rack_location}
                                                </p>
                                            </td>
                                            <td className="px-4 py-3 font-medium text-slate-800">{item.supplier}</td>
                                            <td className="whitespace-nowrap px-4 py-3 text-right">
                                                <span className="inline-flex items-center rounded-full bg-emerald-50 px-2.5 py-0.5 font-mono text-xs font-extrabold text-emerald-700">
                                                    +{formatInt(item.qty_change)} pcs
                                                </span>
                                                <p className="mt-0.5 text-[11px] text-slate-400">
                                                    Stok: {formatInt(item.stock_before)} → {formatInt(item.stock_after)}
                                                </p>
                                            </td>
                                            <td className="whitespace-nowrap px-4 py-3 font-mono text-xs font-semibold text-slate-800">
                                                {item.reference_no}
                                            </td>
                                            <td className="max-w-xs px-4 py-3 text-xs text-slate-600">
                                                {item.notes || <span className="text-slate-400">—</span>}
                                            </td>
                                            <td className="whitespace-nowrap px-4 py-3 text-center">
                                                <Link
                                                    href={`/transactions/${item.id}`}
                                                    className="inline-flex items-center gap-1.5 rounded-md border border-slate-300 bg-white px-2.5 py-1.5 text-xs font-semibold text-slate-700 shadow-2xs transition hover:border-blue-600 hover:bg-blue-50 hover:text-blue-700"
                                                >
                                                    <Printer className="size-3.5" />
                                                    Slip Cetak
                                                </Link>
                                            </td>
                                        </tr>
                                    ))
                                )}
                            </tbody>
                        </table>
                    </div>

                    {/* Pagination */}
                    {transactions?.links?.length > 3 && (
                        <div className="flex flex-wrap items-center justify-between gap-2 border-t border-slate-200 bg-slate-50 px-4 py-3 text-xs">
                            <span className="text-slate-500">
                                Menampilkan {transactions.from ?? 0}–{transactions.to ?? 0} dari {transactions.total ?? 0}{' '}
                                transaksi
                            </span>
                            <div className="flex flex-wrap items-center gap-1">
                                {transactions.links.map((link, index) => (
                                    <button
                                        key={index}
                                        type="button"
                                        disabled={!link.url || link.active}
                                        onClick={() => link.url && router.visit(link.url, { preserveState: true })}
                                        dangerouslySetInnerHTML={{ __html: link.label }}
                                        className={cn(
                                            'rounded border px-2.5 py-1 font-semibold transition',
                                            link.active
                                                ? 'border-blue-600 bg-blue-600 text-white'
                                                : link.url
                                                  ? 'border-slate-300 bg-white text-slate-700 hover:bg-slate-100'
                                                  : 'cursor-not-allowed border-slate-200 bg-slate-100 text-slate-400',
                                        )}
                                    />
                                ))}
                            </div>
                        </div>
                    )}
                </Card>
            </div>
        </AppLayout>
    );
}

function ToolFilterCombobox({ tools, selectedToolId, onSelect, onClear }) {
    const containerRef = useRef(null);
    const [open, setOpen] = useState(false);

    const selectedTool = useMemo(
        () => tools.find((t) => String(t.id) === String(selectedToolId)) ?? null,
        [tools, selectedToolId],
    );

    const [query, setQuery] = useState(() => selectedTool?.tools_name_yes ?? '');

    useEffect(() => {
        setQuery(selectedTool?.tools_name_yes ?? '');
    }, [selectedTool]);

    useEffect(() => {
        const onClickOutside = (e) => {
            if (containerRef.current && !containerRef.current.contains(e.target)) {
                setOpen(false);
            }
        };
        document.addEventListener('mousedown', onClickOutside);
        return () => document.removeEventListener('mousedown', onClickOutside);
    }, []);

    const filtered = useMemo(() => {
        const kw = query.trim().toLowerCase();
        if (!kw || (selectedTool && kw === selectedTool.tools_name_yes.toLowerCase())) {
            return tools;
        }
        return tools.filter(
            (t) =>
                (t.tools_name_yes ?? '').toLowerCase().includes(kw) ||
                (t.machine_name ?? '').toLowerCase().includes(kw) ||
                (t.rack_location ?? '').toLowerCase().includes(kw),
        );
    }, [tools, query, selectedTool]);

    return (
        <div ref={containerRef} className="relative">
            <div className="relative flex items-center">
                <input
                    type="text"
                    value={query}
                    onFocus={() => setOpen(true)}
                    onChange={(e) => {
                        setQuery(e.target.value);
                        setOpen(true);
                        if (selectedTool) onClear();
                    }}
                    placeholder="Semua Item Tooling..."
                    className={cn(
                        'w-full rounded-lg border bg-white py-2 pr-14 pl-3 text-sm text-slate-900 placeholder:text-slate-400 focus:border-blue-600 focus:ring-2 focus:ring-blue-600/20 focus:outline-none',
                        selectedTool ? 'border-blue-600 font-mono font-bold' : 'border-slate-300',
                    )}
                />
                <div className="absolute right-2 flex items-center gap-0.5">
                    {query && (
                        <button
                            type="button"
                            onClick={() => {
                                setQuery('');
                                setOpen(false);
                                onClear();
                            }}
                            className="rounded p-1 text-slate-400 hover:bg-slate-100 hover:text-slate-700"
                        >
                            <X className="size-4" />
                        </button>
                    )}
                    <button
                        type="button"
                        onClick={() => setOpen((prev) => !prev)}
                        tabIndex={-1}
                        className="rounded p-1 text-slate-400 hover:bg-slate-100 hover:text-slate-700"
                    >
                        <ChevronDown className={cn('size-4 transition-transform', open && 'rotate-180')} />
                    </button>
                </div>
            </div>

            {open && (
                <div className="absolute right-0 left-0 z-30 mt-1 max-h-60 overflow-y-auto rounded-lg border border-slate-200 bg-white py-1 shadow-lg">
                    {filtered.length === 0 ? (
                        <div className="px-3 py-2 text-xs text-slate-500">Item tooling tidak ditemukan.</div>
                    ) : (
                        filtered.map((tool) => {
                            const active = String(tool.id) === String(selectedToolId);
                            return (
                                <button
                                    key={tool.id}
                                    type="button"
                                    onClick={() => {
                                        setQuery(tool.tools_name_yes);
                                        setOpen(false);
                                        onSelect(tool);
                                    }}
                                    className={cn(
                                        'flex w-full items-center justify-between gap-2 px-3 py-2 text-left hover:bg-blue-50',
                                        active && 'bg-blue-50/80',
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
                                    {active && <Check className="size-4 shrink-0 text-blue-600" />}
                                </button>
                            );
                        })
                    )}
                </div>
            )}
        </div>
    );
}