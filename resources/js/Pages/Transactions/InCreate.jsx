import { useForm } from '@inertiajs/react';
import { Check, ChevronDown, PackagePlus, Search, X } from 'lucide-react';
import { useEffect, useMemo, useRef, useState } from 'react';
import { Button, Card, Field, Input, cn } from '@/Components/ui';
import AppLayout from '@/Layouts/AppLayout';
import { formatInt } from '@/lib/format';

export default function InCreate({ tools = [], initialToolId = null, today }) {
    const { data, setData, post, processing, errors, reset } = useForm({
        transaction_date: today ?? '',
        tool_id: initialToolId ? String(initialToolId) : '',
        supplier: '',
        qty: '',
        reference_no: '',
        notes: '',
    });

    const selectedTool = useMemo(
        () => tools.find((tool) => String(tool.id) === String(data.tool_id)) ?? null,
        [tools, data.tool_id],
    );

    const currentStock = Number(selectedTool?.current_stock ?? selectedTool?.stock ?? selectedTool?.stock_qty ?? 0);
    const parsedQty = Math.max(0, Number.parseInt(data.qty, 10) || 0);
    const nextStock = currentStock + parsedQty;

    const submit = (event) => {
        event.preventDefault();
        post('/transactions/in', {
            preserveScroll: true,
            onSuccess: () => {
                reset('tool_id', 'qty', 'notes');
            },
        });
    };

    return (
        <AppLayout
            title="Transaksi IN"
            subtitle="Pencatatan penerimaan barang tooling masuk dari supplier / vendor"
        >
            <div className="mx-auto max-w-3xl">
                <Card className="overflow-visible">
                    <form onSubmit={submit} className="space-y-5 p-5 sm:p-6">
                        <div className="grid gap-4 sm:grid-cols-2">
                            <Field label="Tanggal" error={errors.transaction_date} required>
                                <Input
                                    type="date"
                                    value={data.transaction_date}
                                    onChange={(event) => setData('transaction_date', event.target.value)}
                                />
                            </Field>

                            <Field label="No. PO / Surat Jalan" error={errors.reference_no} required>
                                <Input
                                    type="text"
                                    value={data.reference_no}
                                    onChange={(event) => setData('reference_no', event.target.value)}
                                    placeholder="Contoh: PO-2026-0142 / SJ-8821"
                                />
                            </Field>
                        </div>

                        <Field label="Item Tooling" error={errors.tool_id} required>
                            <ToolPickerCombobox
                                tools={tools}
                                selectedToolId={data.tool_id}
                                onSelect={(tool) => setData('tool_id', String(tool.id))}
                                onClear={() => setData('tool_id', '')}
                            />
                            {selectedTool && (
                                <div className="mt-2 flex flex-wrap items-center justify-between gap-2 rounded-lg border border-blue-200 bg-blue-50/70 px-3 py-2 text-xs text-slate-700">
                                    <span>
                                        Mesin: <b>{selectedTool.machine_name ?? '—'}</b> · Rak:{' '}
                                        <b>{selectedTool.rack_location ?? '—'}</b>
                                    </span>
                                    <span>
                                        Stok saat ini: <b className="text-blue-800">{formatInt(currentStock)} pcs</b>
                                    </span>
                                </div>
                            )}
                        </Field>

                        <div className="grid gap-4 sm:grid-cols-2">
                            <Field label="Supplier / Vendor" error={errors.supplier} required>
                                <Input
                                    type="text"
                                    value={data.supplier}
                                    onChange={(event) => setData('supplier', event.target.value)}
                                    placeholder="Nama PT / Vendor penyedia"
                                />
                            </Field>

                            <Field label="Jumlah diterima (pcs)" error={errors.qty} required>
                                <Input
                                    type="number"
                                    min={1}
                                    step={1}
                                    value={data.qty}
                                    onChange={(event) => setData('qty', event.target.value)}
                                    placeholder="0"
                                />
                                {selectedTool && parsedQty > 0 && (
                                    <p className="mt-1 text-xs font-medium text-emerald-700">
                                        Estimasi stok setelah diterima: {formatInt(currentStock)} →{' '}
                                        <b>{formatInt(nextStock)} pcs</b>
                                    </p>
                                )}
                            </Field>
                        </div>

                        <Field label="Catatan" error={errors.notes}>
                            <textarea
                                rows={3}
                                value={data.notes}
                                onChange={(event) => setData('notes', event.target.value)}
                                placeholder="Keterangan tambahan (opsional), misal: batch kedatangan, kondisi kemasan"
                                className="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900 placeholder:text-slate-400 focus:border-blue-600 focus:ring-2 focus:ring-blue-600/20 focus:outline-none"
                            />
                        </Field>

                        <div className="flex flex-wrap items-center justify-end gap-2 border-t border-slate-200 pt-4">
                            <Button
                                type="button"
                                variant="ghost"
                                onClick={() => reset('tool_id', 'supplier', 'qty', 'reference_no', 'notes')}
                                disabled={processing}
                            >
                                Reset Form
                            </Button>
                            <Button type="submit" disabled={processing}>
                                <PackagePlus className="size-4" />
                                {processing ? 'Menyimpan...' : 'Simpan Transaksi IN'}
                            </Button>
                        </div>
                    </form>
                </Card>
            </div>
        </AppLayout>
    );
}

function ToolPickerCombobox({ tools, selectedToolId, onSelect, onClear }) {
    const containerRef = useRef(null);
    const [open, setOpen] = useState(false);
    const [highlightIndex, setHighlightIndex] = useState(-1);

    const selectedTool = useMemo(
        () => tools.find((tool) => String(tool.id) === String(selectedToolId)) ?? null,
        [tools, selectedToolId],
    );

    const [query, setQuery] = useState(() => selectedTool?.tools_name_yes ?? '');

    useEffect(() => {
        setQuery(selectedTool?.tools_name_yes ?? '');
    }, [selectedTool]);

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
            const altName = (tool.tools_name ?? tool.item_name ?? '').toLowerCase();
            const machine = (tool.machine_name ?? '').toLowerCase();
            const rack = (tool.rack_location ?? '').toLowerCase();
            return (
                name.includes(keyword) ||
                altName.includes(keyword) ||
                machine.includes(keyword) ||
                rack.includes(keyword)
            );
        });
    }, [tools, query, selectedTool]);

    const handleSelect = (tool) => {
        setQuery(tool.tools_name_yes);
        setOpen(false);
        setHighlightIndex(-1);
        onSelect(tool);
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
                <Search className="pointer-events-none absolute left-3 size-4 text-slate-400" />
                <input
                    type="text"
                    value={query}
                    onFocus={() => setOpen(true)}
                    onChange={(event) => {
                        setQuery(event.target.value);
                        setOpen(true);
                        setHighlightIndex(-1);
                        if (selectedTool) onClear();
                    }}
                    onKeyDown={handleKeyDown}
                    placeholder="Cari & pilih Tools Name YES, mesin, atau rak..."
                    className={cn(
                        'w-full rounded-lg border bg-white py-2 pr-16 pl-9 text-sm text-slate-900 placeholder:text-slate-400 focus:border-blue-600 focus:ring-2 focus:ring-blue-600/20 focus:outline-none',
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
                                setHighlightIndex(-1);
                                onClear();
                            }}
                            title="Hapus pilihan"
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
                <div className="absolute right-0 left-0 z-30 mt-1 max-h-64 overflow-y-auto rounded-lg border border-slate-200 bg-white py-1 shadow-lg">
                    {filteredTools.length === 0 ? (
                        <div className="px-3 py-2.5 text-xs text-slate-500">Item tooling tidak ditemukan.</div>
                    ) : (
                        filteredTools.map((tool, idx) => {
                            const isSelected = String(tool.id) === String(selectedToolId);
                            const isHighlighted = idx === highlightIndex;
                            const stock = Number(tool.current_stock ?? tool.stock ?? tool.stock_qty ?? 0);

                            return (
                                <button
                                    key={tool.id}
                                    type="button"
                                    onClick={() => handleSelect(tool)}
                                    onMouseEnter={() => setHighlightIndex(idx)}
                                    className={cn(
                                        'flex w-full items-center justify-between gap-3 px-3 py-2 text-left transition',
                                        isHighlighted ? 'bg-blue-50' : 'hover:bg-slate-50',
                                        isSelected && 'bg-blue-50/80',
                                    )}
                                >
                                    <div className="min-w-0">
                                        <p className="truncate font-mono text-xs font-bold text-slate-900">
                                            {tool.tools_name_yes}
                                        </p>
                                        <p className="truncate text-[11px] text-slate-500">
                                            {tool.machine_name ?? '—'} · Rak {tool.rack_location ?? '—'} · Stok:{' '}
                                            {formatInt(stock)} pcs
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