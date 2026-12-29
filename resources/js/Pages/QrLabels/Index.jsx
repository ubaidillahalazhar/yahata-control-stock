import { Head, router, useForm, usePage } from '@inertiajs/react';
import {
    ArrowLeftRight,
    Box,
    Grid3X3,
    History,
    Link2,
    MapPin,
    MoveRight,
    Printer,
    QrCode,
    Search,
    TriangleAlert,
    Upload,
} from 'lucide-react';
import { QRCodeSVG } from 'qrcode.react';
import { useMemo, useState } from 'react';
import { Button, Card, EmptyState, Input, Select, cn } from '@/Components/ui';
import AppLayout from '@/Layouts/AppLayout';
import PicLayout from '@/Layouts/PicLayout';
import { resolveQrBase } from '@/lib/urls';

const MODES = [
    { value: 'layout', label: 'Layout Box (Excel)', icon: Box },
    { value: 'item', label: 'Per Item Tooling', icon: QrCode },
];

const LABELS_PER_PAGE = 14;

const PRINT_STYLES = `
@media print {
    html,
    body {
        margin: 0 !important;
        padding: 0 !important;
        background: #ffffff !important;
        -webkit-print-color-adjust: exact;
        print-color-adjust: exact;
    }

    .qr-print-sheet {
        page: qr-label;
        display: grid !important;
        grid-template-columns: repeat(2, 90mm) !important;
        grid-template-rows: repeat(7, 35mm) !important;
        column-gap: 6mm !important;
        row-gap: 4mm !important;
        justify-content: center !important;
        align-content: start !important;
        width: 210mm !important;
        height: 296mm !important;
        padding: 13mm 12mm !important;
        margin: 0 auto !important;
        box-sizing: border-box !important;
        overflow: hidden !important;
        background: #ffffff !important;
        break-after: page;
        page-break-after: always;
    }

    .qr-print-sheet:last-child {
        break-after: auto;
        page-break-after: auto;
    }

    .qr-label-card {
        width: 90mm !important;
        height: 35mm !important;
        box-sizing: border-box !important;
        padding: 2.5mm 3mm !important;
        gap: 2.5mm !important;
        border: 0.35mm solid #0f172a !important;
        border-radius: 0 !important;
        overflow: hidden !important;
        background: #ffffff !important;
        break-inside: avoid;
        page-break-inside: avoid;
    }

    .qr-label-svg {
        width: 27mm !important;
        height: 27mm !important;
        flex-shrink: 0 !important;
    }

    .qr-label-company {
        font-size: 6pt !important;
        line-height: 1.15 !important;
        letter-spacing: 0.04em !important;
        white-space: nowrap !important;
        overflow: hidden !important;
        text-overflow: ellipsis !important;
    }

    .qr-label-caption {
        font-size: 5.5pt !important;
        line-height: 1.15 !important;
        margin-bottom: 0.6mm !important;
        white-space: nowrap !important;
        overflow: hidden !important;
        text-overflow: ellipsis !important;
    }

    .qr-label-title {
        font-size: 8pt !important;
        line-height: 1.15 !important;
        display: -webkit-box !important;
        -webkit-line-clamp: 2 !important;
        -webkit-box-orient: vertical !important;
        overflow: hidden !important;
    }

    .qr-label-lines {
        margin-top: 0.6mm !important;
    }

    .qr-label-line {
        font-size: 6.75pt !important;
        line-height: 1.2 !important;
        white-space: nowrap !important;
        overflow: hidden !important;
        text-overflow: ellipsis !important;
    }
}
`;

export default function Index({ slots = [], boxes = [], tools = [], relayoutLogs = [] }) {
    const { app, auth } = usePage().props;
    const isAdmin = Boolean(auth?.user?.is_admin);
    const { base, isLocal } = useMemo(() => resolveQrBase(app?.url), [app?.url]);

    const [mode, setMode] = useState('layout');
    const [rowGroup, setRowGroup] = useState('ALL');
    const [bayGroup, setBayGroup] = useState('ALL');
    const [machine, setMachine] = useState('ALL');
    const [query, setQuery] = useState('');
    const [showSlotOnSticker, setShowSlotOnSticker] = useState(false);
    const [shortQrMode, setShortQrMode] = useState(false);
    const [showDenah, setShowDenah] = useState(true);
    const [showRelayout, setShowRelayout] = useState(false);
    const [linkingBox, setLinkingBox] = useState(null);
    const [linkSearch, setLinkSearch] = useState('');

    // Form Relayout Admin
    const moveForm = useForm({ box_id: boxes[0]?.id ?? '', target_slot_id: slots[0]?.id ?? '', reason: '' });
    const swapForm = useForm({ box_a_id: boxes[0]?.id ?? '', box_b_id: boxes[1]?.id ?? '', reason: '' });
    const zoneForm = useForm({ scope: 'all', target_value: '', zone_name: '', reason: '' });
    const importForm = useForm({ file: null, zone_name: 'Ruang Tooling Utama', reset_old: false });

    const bayGroups = useMemo(() => [...new Set(slots.map((s) => s.bay_group))], [slots]);
    const machines = useMemo(() => [...new Set(tools.map((t) => t.machine_name).filter(Boolean))].sort(), [tools]);
    const zones = useMemo(() => [...new Set(slots.map((s) => s.zone_name).filter(Boolean))], [slots]);

    const filteredBoxes = useMemo(() => {
        const tokens = query.toLowerCase().split(/\s+/).filter(Boolean);
        return boxes.filter((box) => {
            const haystack = [box.qr_token, box.slot_code, box.part_label, box.short_label, box.zone_name]
                .filter(Boolean)
                .join(' ')
                .toLowerCase();

            return (
                (rowGroup === 'ALL' || box.row_group === rowGroup) &&
                (bayGroup === 'ALL' || box.bay_group === bayGroup) &&
                tokens.every((token) => haystack.includes(token))
            );
        });
    }, [boxes, rowGroup, bayGroup, query]);

    const filteredTools = useMemo(() => {
        const tokens = query.toLowerCase().split(/\s+/).filter(Boolean);
        return tools.filter((tool) => {
            const haystack = [tool.tools_name_yes, tool.tools_name, tool.part_no, tool.rack_location, tool.qr_token]
                .filter(Boolean)
                .join(' ')
                .toLowerCase();

            return (
                (machine === 'ALL' || tool.machine_name === machine) &&
                tokens.every((token) => haystack.includes(token))
            );
        });
    }, [tools, machine, query]);

    const activeItems = mode === 'layout' ? filteredBoxes : filteredTools;
    const count = activeItems.length;

    const pages = useMemo(() => {
        const chunks = [];
        for (let i = 0; i < activeItems.length; i += LABELS_PER_PAGE) {
            chunks.push(activeItems.slice(i, i + LABELS_PER_PAGE));
        }

        return chunks;
    }, [activeItems]);

    const denahRows = useMemo(() => {
        return ['A', 'B', 'C', 'D'].map((letter) => ({
            letter,
            bays: [`${letter}1-${letter}6`, `${letter}7-${letter}12`, `${letter}13-${letter}18`].map((bay) => ({
                bay,
                slots: slots.filter((s) => s.bay_group === bay),
            })),
        }));
    }, [slots]);

    const printAction = (
        <Button size="sm" onClick={() => window.print()} disabled={count === 0} className="min-h-10 sm:min-h-0">
            <Printer className="size-4" /> Cetak {count} Label
        </Button>
    );

    const submitMoveBox = (event) => {
        event.preventDefault();
        if (!moveForm.data.box_id) return;
        moveForm.post(`/qr-labels/boxes/${moveForm.data.box_id}/move`, {
            preserveScroll: true,
            onSuccess: () => moveForm.setData('reason', ''),
        });
    };

    const submitSwapBoxes = (event) => {
        event.preventDefault();
        swapForm.post('/qr-labels/boxes/swap', {
            preserveScroll: true,
            onSuccess: () => swapForm.setData('reason', ''),
        });
    };

    const submitMoveZone = (event) => {
        event.preventDefault();
        zoneForm.post('/qr-labels/zones/move', {
            preserveScroll: true,
            onSuccess: () => zoneForm.reset('zone_name', 'reason'),
        });
    };

    const submitImport = (event) => {
        event.preventDefault();
        importForm.post('/qr-labels/layout/import', {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => importForm.setData('file', null),
        });
    };

    const saveBoxToolLinks = () => {
        if (!linkingBox) return;
        router.post(
            `/qr-labels/boxes/${linkingBox.id}/tools`,
            { tool_ids: linkingBox.tool_ids },
            { preserveScroll: true, onSuccess: () => setLinkingBox(null) },
        );
    };

    const toggleToolInBox = (toolId) => {
        setLinkingBox((prev) => {
            if (!prev) return prev;
            const exists = prev.tool_ids.includes(toolId);
            return {
                ...prev,
                tool_ids: exists ? prev.tool_ids.filter((id) => id !== toolId) : [...prev.tool_ids, toolId],
            };
        });
    };

    const modalTools = useMemo(() => {
        const q = linkSearch.trim().toLowerCase();
        if (!q) return tools.slice(0, 60);
        return tools
            .filter((t) =>
                [t.tools_name_yes, t.tools_name, t.part_name, t.part_no]
                    .filter(Boolean)
                    .join(' ')
                    .toLowerCase()
                    .includes(q),
            )
            .slice(0, 60);
    }, [tools, linkSearch]);

    const content = (
        <>
            <style>{PRINT_STYLES}</style>

            {/* Toolbar Filter */}
            <Card className="mb-4 print:hidden">
                <div className="flex flex-col gap-3 p-3.5 sm:p-4 lg:flex-row lg:items-center">
                    <div className="grid grid-cols-2 rounded-md border border-slate-300 bg-slate-50 p-0.5 sm:inline-flex">
                        {MODES.map(({ value, label, icon: Icon }) => (
                            <button
                                key={value}
                                type="button"
                                onClick={() => {
                                    setMode(value);
                                    setQuery('');
                                }}
                                aria-pressed={mode === value}
                                className={cn(
                                    'inline-flex min-h-9.5 items-center justify-center gap-1.5 rounded px-3 py-1.5 text-xs font-bold sm:min-h-0',
                                    mode === value ? 'bg-slate-800 text-white' : 'text-slate-600 hover:bg-white',
                                )}
                            >
                                <Icon className="size-4 shrink-0" /> <span>{label}</span>
                            </button>
                        ))}
                    </div>

                    {mode === 'layout' ? (
                        <>
                            <Select
                                value={rowGroup}
                                onChange={(e) => {
                                    setRowGroup(e.target.value);
                                    setBayGroup('ALL');
                                }}
                                className="h-10 text-base md:h-9 md:text-sm lg:w-36"
                            >
                                <option value="ALL">Semua Baris</option>
                                {['A', 'B', 'C', 'D'].map((r) => (
                                    <option key={r} value={r}>
                                        Baris {r}
                                    </option>
                                ))}
                            </Select>
                            <Select
                                value={bayGroup}
                                onChange={(e) => setBayGroup(e.target.value)}
                                className="h-10 text-base md:h-9 md:text-sm lg:w-40"
                            >
                                <option value="ALL">Semua Blok</option>
                                {bayGroups
                                    .filter((b) => rowGroup === 'ALL' || b.startsWith(rowGroup))
                                    .map((bay) => (
                                        <option key={bay} value={bay}>
                                            {bay}
                                        </option>
                                    ))}
                            </Select>
                        </>
                    ) : (
                        <Select
                            value={machine}
                            onChange={(e) => setMachine(e.target.value)}
                            className="h-10 text-base md:h-9 md:text-sm lg:w-56"
                        >
                            <option value="ALL">Semua Mesin</option>
                            {machines.map((item) => (
                                <option key={item} value={item}>
                                    {item}
                                </option>
                            ))}
                        </Select>
                    )}

                    <div className="relative flex-1">
                        <Search className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-slate-400" />
                        <Input
                            type="search"
                            value={query}
                            onChange={(e) => setQuery(e.target.value)}
                            placeholder={
                                mode === 'layout'
                                    ? 'Cari token BX-A07 / slot / nama part…'
                                    : 'Cari Tools Name YES / token / part no…'
                            }
                            className="h-10 pl-9 text-base md:h-9 md:text-sm"
                        />
                    </div>
                </div>

                {/* Opsi Tampilan Stiker & Tombol Relayout */}
                <div className="flex flex-wrap items-center justify-between gap-2 border-t border-slate-200 px-4 py-2 text-xs text-slate-600">
                    <div className="flex flex-wrap items-center gap-3">
                        <label className="inline-flex cursor-pointer items-center gap-1.5 font-medium text-blue-800">
                            <input
                                type="checkbox"
                                checked={shortQrMode}
                                onChange={(e) => setShortQrMode(e.target.checked)}
                                className="rounded border-slate-300"
                            />
                            Mode QR Token Pendek (stabil utk Bluetooth Windows)
                        </label>
                        {mode === 'layout' && (
                            <>
                                <label className="inline-flex cursor-pointer items-center gap-1.5 font-medium">
                                    <input
                                        type="checkbox"
                                        checked={showSlotOnSticker}
                                        onChange={(e) => setShowSlotOnSticker(e.target.checked)}
                                        className="rounded border-slate-300"
                                    />
                                    Tampilkan slot awal di stiker
                                </label>
                                <button
                                    type="button"
                                    onClick={() => setShowDenah((v) => !v)}
                                    className="inline-flex items-center gap-1 font-semibold text-blue-700 hover:underline"
                                >
                                    <Grid3X3 className="size-3.5" />
                                    {showDenah ? 'Sembunyikan Denah' : 'Tampilkan Denah'}
                                </button>
                            </>
                        )}
                        {isAdmin && (
                            <button
                                type="button"
                                onClick={() => setShowRelayout((v) => !v)}
                                className="inline-flex items-center gap-1 rounded-md bg-slate-900 px-2.5 py-1 font-bold text-white hover:bg-slate-700"
                            >
                                <MoveRight className="size-3.5" />
                                {showRelayout ? 'Tutup Kelola Relayout' : 'Kelola Relayout & Import Excel'}
                            </button>
                        )}
                    </div>
                    <span className="font-medium">
                        Cetak: <b>9 × 3,5 cm</b> ({LABELS_PER_PAGE}/A4 · {pages.length} hal) · Ruang:{' '}
                        <b>{zones.join(', ') || '—'}</b>
                    </span>
                </div>

                <div
                    className={cn(
                        'border-t px-4 py-2 text-xs',
                        shortQrMode
                            ? 'border-blue-200 bg-blue-50 text-blue-900'
                            : isLocal
                              ? 'border-amber-200 bg-amber-50 text-amber-900'
                              : 'border-slate-200 text-slate-500',
                    )}
                >
                    {shortQrMode ? (
                        <>
                            Isi QR: <span className="font-mono font-bold">BX-xxxx / TL-xxxx</span> — mode token pendek
                            (lebih stabil untuk scanner Bluetooth di Windows &amp; tidak tergantung APP_URL). Scan lewat
                            kolom atau tombol kamera di dalam aplikasi.
                        </>
                    ) : (
                        <>
                            {isLocal && <TriangleAlert className="mr-1 inline size-4" />}
                            Base URL QR: <span className="font-mono font-bold">{base}/q/...</span>
                            {isLocal &&
                                ' — masih localhost. Set APP_URL ke IP server sebelum mencetak stiker permanen agar bisa dibuka HP operator.'}
                        </>
                    )}
                </div>
            </Card>

            {/* Panel Kelola Relayout & Import Excel (Admin) */}
            {isAdmin && showRelayout && (
                <div className="mb-5 grid gap-4 lg:grid-cols-2 print:hidden">
                    <Card className="p-4">
                        <h3 className="mb-3 flex items-center gap-1.5 text-sm font-extrabold text-slate-900">
                            <MoveRight className="size-4 text-blue-600" /> Pindah Box ke Slot Lain
                        </h3>
                        <form onSubmit={submitMoveBox} className="space-y-2.5">
                            <Select
                                value={moveForm.data.box_id}
                                onChange={(e) => moveForm.setData('box_id', e.target.value)}
                            >
                                {boxes.map((b) => (
                                    <option key={b.id} value={b.id}>
                                        {b.qr_token} ({b.slot_code}) — {b.part_label}
                                    </option>
                                ))}
                            </Select>
                            <Select
                                value={moveForm.data.target_slot_id}
                                onChange={(e) => moveForm.setData('target_slot_id', e.target.value)}
                            >
                                {slots.map((s) => (
                                    <option key={s.id} value={s.id}>
                                        Rak {s.slot_code} ({s.zone_name}) —{' '}
                                        {s.status === 'free' ? 'FREE' : `${s.boxes.length} box`}
                                    </option>
                                ))}
                            </Select>
                            <Input
                                value={moveForm.data.reason}
                                onChange={(e) => moveForm.setData('reason', e.target.value)}
                                placeholder="Catatan alasan relayout (opsional)…"
                            />
                            <Button type="submit" size="sm" disabled={moveForm.processing}>
                                Pindahkan Box
                            </Button>
                        </form>
                    </Card>

                    <Card className="p-4">
                        <h3 className="mb-3 flex items-center gap-1.5 text-sm font-extrabold text-slate-900">
                            <ArrowLeftRight className="size-4 text-emerald-600" /> Tukar Posisi 2 Box
                        </h3>
                        <form onSubmit={submitSwapBoxes} className="space-y-2.5">
                            <Select
                                value={swapForm.data.box_a_id}
                                onChange={(e) => swapForm.setData('box_a_id', e.target.value)}
                            >
                                {boxes.map((b) => (
                                    <option key={b.id} value={b.id}>
                                        {b.qr_token} ({b.slot_code}) — {b.part_label}
                                    </option>
                                ))}
                            </Select>
                            <Select
                                value={swapForm.data.box_b_id}
                                onChange={(e) => swapForm.setData('box_b_id', e.target.value)}
                            >
                                {boxes.map((b) => (
                                    <option key={b.id} value={b.id}>
                                        {b.qr_token} ({b.slot_code}) — {b.part_label}
                                    </option>
                                ))}
                            </Select>
                            <Input
                                value={swapForm.data.reason}
                                onChange={(e) => swapForm.setData('reason', e.target.value)}
                                placeholder="Catatan alasan tukar (opsional)…"
                            />
                            <Button type="submit" size="sm" disabled={swapForm.processing}>
                                Tukar Posisi
                            </Button>
                        </form>
                    </Card>

                    <Card className="p-4">
                        <h3 className="mb-3 flex items-center gap-1.5 text-sm font-extrabold text-slate-900">
                            <MapPin className="size-4 text-amber-600" /> Pindah Ruang / Zona Massal
                        </h3>
                        <form onSubmit={submitMoveZone} className="space-y-2.5">
                            <div className="grid grid-cols-2 gap-2">
                                <Select
                                    value={zoneForm.data.scope}
                                    onChange={(e) =>
                                        zoneForm.setData({
                                            ...zoneForm.data,
                                            scope: e.target.value,
                                            target_value: '',
                                        })
                                    }
                                >
                                    <option value="all">Semua 72 Slot</option>
                                    <option value="row">Per Baris (A/B/C/D)</option>
                                    <option value="bay">Per Blok (A1-A6…)</option>
                                </Select>
                                {zoneForm.data.scope === 'row' && (
                                    <Select
                                        value={zoneForm.data.target_value}
                                        onChange={(e) => zoneForm.setData('target_value', e.target.value)}
                                    >
                                        <option value="">Pilih Baris</option>
                                        {['A', 'B', 'C', 'D'].map((r) => (
                                            <option key={r} value={r}>
                                                Baris {r}
                                            </option>
                                        ))}
                                    </Select>
                                )}
                                {zoneForm.data.scope === 'bay' && (
                                    <Select
                                        value={zoneForm.data.target_value}
                                        onChange={(e) => zoneForm.setData('target_value', e.target.value)}
                                    >
                                        <option value="">Pilih Blok</option>
                                        {bayGroups.map((bay) => (
                                            <option key={bay} value={bay}>
                                                {bay}
                                            </option>
                                        ))}
                                    </Select>
                                )}
                            </div>
                            <Input
                                value={zoneForm.data.zone_name}
                                onChange={(e) => zoneForm.setData('zone_name', e.target.value)}
                                placeholder="Nama ruang baru (mis. Ruang Tooling Gedung B)"
                                required
                            />
                            <Input
                                value={zoneForm.data.reason}
                                onChange={(e) => zoneForm.setData('reason', e.target.value)}
                                placeholder="Catatan perpindahan ruang (opsional)…"
                            />
                            <Button type="submit" size="sm" disabled={zoneForm.processing}>
                                Update Ruang Massal
                            </Button>
                        </form>
                    </Card>

                    <Card className="p-4">
                        <h3 className="mb-3 flex items-center gap-1.5 text-sm font-extrabold text-slate-900">
                            <Upload className="size-4 text-slate-700" /> Import / Reset Layout Excel
                        </h3>
                        <form onSubmit={submitImport} className="space-y-2.5">
                            <input
                                type="file"
                                accept=".xlsx,.xls"
                                onChange={(e) => importForm.setData('file', e.target.files?.[0] ?? null)}
                                className="block w-full rounded-md border border-slate-300 bg-white px-3 py-1.5 text-xs"
                                required
                            />
                            <Input
                                value={importForm.data.zone_name}
                                onChange={(e) => importForm.setData('zone_name', e.target.value)}
                                placeholder="Nama ruang default"
                                required
                            />
                            <label className="flex cursor-pointer items-center gap-2 text-xs text-slate-700">
                                <input
                                    type="checkbox"
                                    checked={importForm.data.reset_old}
                                    onChange={(e) => importForm.setData('reset_old', e.target.checked)}
                                />
                                Reset &amp; hapus layout/lokasi rak lama (histori transaksi tetap aman)
                            </label>
                            <Button type="submit" size="sm" disabled={importForm.processing}>
                                Upload Excel Layout
                            </Button>
                        </form>
                    </Card>

                    {relayoutLogs.length > 0 && (
                        <Card className="p-4 lg:col-span-2">
                            <h3 className="mb-2 flex items-center gap-1.5 text-sm font-extrabold text-slate-900">
                                <History className="size-4 text-slate-600" /> Riwayat Relayout Terakhir
                            </h3>
                            <div className="max-h-48 divide-y divide-slate-100 overflow-y-auto text-xs">
                                {relayoutLogs.map((log) => (
                                    <div key={log.id} className="flex flex-wrap items-center justify-between gap-2 py-1.5">
                                        <div>
                                            <span className="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-[10px] font-bold uppercase text-slate-700">
                                                {log.action}
                                            </span>{' '}
                                            {log.box_token && <span className="font-mono font-bold">{log.box_token}</span>}{' '}
                                            {log.from_slot_code && log.to_slot_code && (
                                                <span>
                                                    ({log.from_slot_code} → {log.to_slot_code})
                                                </span>
                                            )}{' '}
                                            <span className="text-slate-600">{log.reason}</span>
                                        </div>
                                        <span className="text-[11px] text-slate-500">
                                            {log.user_name} · {log.created_at}
                                        </span>
                                    </div>
                                ))}
                            </div>
                        </Card>
                    )}
                </div>
            )}

            {/* Denah Visual Slot Rak (Ala Sheet3) */}
            {mode === 'layout' && showDenah && slots.length > 0 && (
                <Card className="mb-5 overflow-x-auto p-4 print:hidden">
                    <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
                        <h3 className="text-sm font-extrabold text-slate-900">
                            Denah Layout Rak ({slots.length} Slot · {boxes.length} Box QR)
                        </h3>
                        <span className="text-xs text-slate-500">
                            Hijau = Terhubung Control Stock · Kuning = Belum dikaitkan item · Abu = FREE
                        </span>
                    </div>
                    <div className="min-w-205 space-y-3">
                        {denahRows.map(({ letter, bays }) => (
                            <div key={letter} className="grid grid-cols-[2rem_1fr_1fr_1fr] gap-2">
                                <div className="flex items-center justify-center rounded-md bg-slate-900 text-sm font-black text-white">
                                    {letter}
                                </div>
                                {bays.map(({ bay, slots: baySlots }) => (
                                    <div key={bay} className="rounded-lg border border-slate-200 bg-slate-50 p-2">
                                        <p className="mb-1.5 text-center text-[11px] font-extrabold text-slate-600">
                                            {bay}
                                        </p>
                                        <div className="space-y-1">
                                            {baySlots.map((slot) => (
                                                <div
                                                    key={slot.id}
                                                    className={cn(
                                                        'flex items-start gap-2 rounded border px-2 py-1 text-[11px]',
                                                        slot.status === 'free'
                                                            ? 'border-dashed border-slate-300 bg-slate-100 text-slate-400'
                                                            : 'border-slate-200 bg-white text-slate-800',
                                                    )}
                                                >
                                                    <span className="w-8 shrink-0 font-mono font-bold text-slate-900">
                                                        {slot.slot_code}
                                                    </span>
                                                    <div className="flex min-w-0 flex-1 flex-wrap gap-1">
                                                        {slot.boxes.length === 0 ? (
                                                            <span className="italic">FREE</span>
                                                        ) : (
                                                            slot.boxes.map((b) => {
                                                                const linked = b.tool_ids.length > 0;
                                                                return (
                                                                    <button
                                                                        key={b.id}
                                                                        type="button"
                                                                        onClick={() => isAdmin && setLinkingBox(b)}
                                                                        title={`${b.qr_token} · ${b.qty_box} box · Klik untuk kaitkan item`}
                                                                        className={cn(
                                                                            'rounded px-1.5 py-0.5 text-left text-[10px] font-semibold',
                                                                            linked
                                                                                ? 'bg-emerald-50 text-emerald-800 ring-1 ring-emerald-200'
                                                                                : 'bg-amber-50 text-amber-900 ring-1 ring-amber-200',
                                                                        )}
                                                                    >
                                                                        {b.part_label} ({b.qty_box})
                                                                    </button>
                                                                );
                                                            })
                                                        )}
                                                    </div>
                                                </div>
                                            ))}
                                        </div>
                                    </div>
                                ))}
                            </div>
                        ))}
                    </div>
                </Card>
            )}

            {/* Grid Kartu / Cetak 9 × 3,5 cm */}
            {count === 0 ? (
                <Card>
                    <EmptyState
                        icon={QrCode}
                        title="Tidak ada label"
                        description={
                            mode === 'layout'
                                ? 'Import file LAYOUT TOOL STOCK NEW.xlsx terlebih dulu melalui tombol Kelola Relayout.'
                                : 'Ubah filter atau import master tooling terlebih dulu.'
                        }
                    />
                </Card>
            ) : (
                <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3 print:block">
                    {pages.map((pageItems, pageIndex) => (
                        <div key={pageIndex} className="qr-print-sheet contents">
                            {pageItems.map((item) => {
                                if (mode === 'layout') {
                                    const boxValue = shortQrMode ? item.qr_token : `${base}/q/${item.qr_token}`;
                                    return (
                                        <Label
                                            key={item.id}
                                            url={boxValue}
                                            caption={
                                                shortQrMode ? 'Scan di aplikasi Yahata' : 'Scan cek stok, riwayat & lapor'
                                            }
                                            title={item.part_label}
                                            lines={[
                                                `${item.qr_token} · ${item.qty_box} Box${item.slot_qty_spec?.includes('.') ? ` (${item.slot_qty_spec})` : ''}`,
                                                showSlotOnSticker
                                                    ? `Rak ${item.slot_code} · ${item.zone_name}`
                                                    : item.short_label && item.short_label !== item.part_label
                                                      ? `Kode: ${item.short_label}`
                                                      : 'Label box statis (update di sistem)',
                                                item.tools_count > 0
                                                    ? `${item.tools_count} item tooling terhubung`
                                                    : 'Belum terhubung item',
                                            ]}
                                            action={
                                                isAdmin && (
                                                    <button
                                                        type="button"
                                                        onClick={() => setLinkingBox(item)}
                                                        className="mt-1 inline-flex items-center gap-1 rounded bg-slate-100 px-1.5 py-0.5 text-[10px] font-bold text-slate-700 hover:bg-slate-200 print:hidden"
                                                    >
                                                        <Link2 className="size-3" /> Kaitkan ({item.tools_count})
                                                    </button>
                                                )
                                            }
                                        />
                                    );
                                }

                                const toolToken = item.qr_token || `TL-${String(item.id).padStart(4, '0')}`;
                                const toolValue = shortQrMode ? toolToken : `${base}/q/${toolToken}`;
                                return (
                                    <Label
                                        key={item.id}
                                        url={toolValue}
                                        caption={
                                            shortQrMode ? 'Scan di aplikasi Yahata' : 'Scan cek stok, riwayat & lapor'
                                        }
                                        title={item.tools_name_yes}
                                        lines={[
                                            `${item.tools_name} · Step ${item.step ?? '—'}`,
                                            `${item.machine_name ?? '—'} · Rak ${item.rack_location ?? '—'}`,
                                            item.qr_token || item.part_no,
                                        ]}
                                    />
                                );
                            })}
                        </div>
                    ))}
                </div>
            )}

            {/* Modal Kaitkan Item Tooling ke Box */}
            {linkingBox && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/60 p-4 print:hidden">
                    <div className="flex max-h-[85vh] w-full max-w-xl flex-col rounded-xl bg-white shadow-xl">
                        <div className="border-b border-slate-200 px-4 py-3">
                            <p className="font-mono text-xs font-bold text-blue-700">
                                {linkingBox.qr_token} · Rak {linkingBox.slot_code}
                            </p>
                            <h3 className="text-base font-extrabold text-slate-900">
                                Kaitkan Tooling ke {linkingBox.part_label}
                            </h3>
                        </div>
                        <div className="p-4">
                            <Input
                                value={linkSearch}
                                onChange={(e) => setLinkSearch(e.target.value)}
                                placeholder="Cari Tools Name YES / part name / part no…"
                                className="mb-3"
                            />
                            <div className="max-h-72 divide-y divide-slate-100 overflow-y-auto rounded-lg border border-slate-200">
                                {modalTools.map((tool) => {
                                    const checked = linkingBox.tool_ids.includes(tool.id);
                                    return (
                                        <label
                                            key={tool.id}
                                            className="flex cursor-pointer items-center gap-2.5 px-3 py-2 text-xs hover:bg-slate-50"
                                        >
                                            <input
                                                type="checkbox"
                                                checked={checked}
                                                onChange={() => toggleToolInBox(tool.id)}
                                            />
                                            <div className="min-w-0 flex-1">
                                                <p className="font-mono font-bold text-slate-900">
                                                    {tool.tools_name_yes}
                                                </p>
                                                <p className="truncate text-slate-500">
                                                    {tool.part_name ?? tool.tools_name} · {tool.machine_name ?? '—'} ·
                                                    Stok {tool.current_stock}
                                                </p>
                                            </div>
                                        </label>
                                    );
                                })}
                            </div>
                        </div>
                        <div className="flex items-center justify-between border-t border-slate-200 px-4 py-3">
                            <span className="text-xs font-semibold text-slate-600">
                                {linkingBox.tool_ids.length} item dipilih
                            </span>
                            <div className="flex gap-2">
                                <Button variant="outline" size="sm" onClick={() => setLinkingBox(null)}>
                                    Batal
                                </Button>
                                <Button size="sm" onClick={saveBoxToolLinks}>
                                    Simpan Kaitan
                                </Button>
                            </div>
                        </div>
                    </div>
                </div>
            )}
        </>
    );

    if (isAdmin) {
        return (
            <AppLayout
                title="Label QR Code"
                subtitle="QR statis per box/item → cek stok & riwayat → form laporan kerusakan. Aman saat relayout."
                actions={printAction}
            >
                {content}
            </AppLayout>
        );
    }

    return (
        <PicLayout showMenuButton>
            <Head title="Label QR Code" />
            <div className="mb-5 flex flex-wrap items-center justify-between gap-3 print:hidden">
                <div>
                    <h1 className="text-lg font-extrabold tracking-tight text-slate-900 sm:text-xl">
                        Label QR Code Tooling
                    </h1>
                    <p className="text-xs text-slate-500 sm:text-sm">
                        Scan label QR untuk cek stok, riwayat, dan lanjut laporan kerusakan.
                    </p>
                </div>
                {printAction}
            </div>
            {content}
        </PicLayout>
    );
}

function Label({ url, caption, title, lines, action = null }) {
    const { props } = usePage();

    return (
        <div className="qr-label-card flex break-inside-avoid items-center gap-3 rounded-md border-2 border-slate-900 bg-white p-3 print:rounded-none">
            <QRCodeSVG value={url} size={108} level="M" className="qr-label-svg shrink-0" />
            <div className="min-w-0 flex-1">
                <p className="qr-label-company text-[9px] font-black tracking-widest text-slate-500 uppercase">
                    {props.app?.company ?? 'PT. Yahata Fastener Indonesia'}
                </p>
                <p className="qr-label-caption mb-1 text-[10px] font-bold text-blue-700 uppercase">{caption}</p>
                <p className="qr-label-title font-mono text-sm leading-tight font-extrabold wrap-break-word text-slate-900">
                    {title}
                </p>
                <div className="qr-label-lines">
                    {lines.filter(Boolean).map((line, index) => (
                        <p key={`${index}-${line}`} className="qr-label-line text-xs text-slate-700">
                            {line}
                        </p>
                    ))}
                </div>
                {action}
            </div>
        </div>
    );
}