import { Head, Link, usePage } from '@inertiajs/react';
import {
    ArrowLeftRight,
    Box,
    ClipboardList,
    Gauge,
    MapPin,
    PackageCheck,
    QrCode,
    ScanLine,
    TriangleAlert,
    Wrench,
} from 'lucide-react';
import { useState } from 'react';
import QrScannerInput from '@/Components/QrScannerInput';
import { Button, Card, EmptyState, cn } from '@/Components/ui';
import AppLayout from '@/Layouts/AppLayout';
import PicLayout from '@/Layouts/PicLayout';
import { formatInt, formatSigned } from '@/lib/format';

const HISTORY_TABS = [
    { key: 'transactions', label: 'Mutasi Stok', icon: ArrowLeftRight },
    { key: 'damages', label: 'Kerusakan', icon: Wrench },
    { key: 'usages', label: 'Life Time', icon: Gauge },
];

export default function Show({ kind, token, box, tools, history }) {
    const { auth } = usePage().props;
    const isAdmin = auth?.user?.role === 'admin' || Boolean(auth?.user?.is_admin);
    const [tab, setTab] = useState('transactions');

    const body = (
        <div className="space-y-4">
            {/* Scan QR Berikutnya */}
            <Card className="border-blue-200 bg-white p-3.5 sm:p-4">
                <div className="mb-2 flex items-center gap-2">
                    <span className="flex size-7 shrink-0 items-center justify-center rounded-md bg-blue-100 text-blue-700">
                        <ScanLine className="size-4" />
                    </span>
                    <p className="text-xs font-extrabold text-slate-900 sm:text-sm">
                        Scan QR Box / Tooling Berikutnya
                    </p>
                </div>
                <QrScannerInput
                    inlineError
                    placeholder="Tembak scanner Bluetooth/USB atau ketik kode (mis. BX-A04-1)..."
                />
            </Card>

            {/* Header Lokasi & Identitas Box QR */}
            <Card className="overflow-hidden border-slate-300">
                <div className="bg-slate-900 px-4 py-3.5 text-white sm:px-5">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <div className="flex items-center gap-2">
                            <span className="inline-flex size-8 items-center justify-center rounded-lg bg-blue-600">
                                <QrCode className="size-4" />
                            </span>
                            <div>
                                <p className="font-mono text-[11px] font-bold tracking-wider text-blue-300">
                                    {token} · {kind === 'box' ? 'BOX PART' : 'ITEM TOOLING'}
                                </p>
                                <h2 className="text-base font-extrabold leading-snug wrap-break-word sm:text-lg">
                                    {box ? box.part_label : tools[0]?.tools_name_yes ?? token}
                                </h2>
                            </div>
                        </div>
                        {box && (
                            <span className="inline-flex items-center gap-1 rounded-md bg-white/10 px-2.5 py-1 text-xs font-bold">
                                <Box className="size-3.5" /> {box.qty_box} Box
                                {box.slot_qty_spec?.includes('.') && (
                                    <span className="text-slate-300">({box.slot_qty_spec})</span>
                                )}
                            </span>
                        )}
                    </div>
                </div>

                {box && (
                    <div className="flex flex-wrap items-center justify-between gap-2 bg-slate-50 px-4 py-2.5 text-xs text-slate-700 sm:px-5">
                        <span className="inline-flex items-center gap-1.5 font-semibold">
                            <MapPin className="size-4 text-emerald-600" />
                            <span>{box.zone_name}</span>
                            <span className="text-slate-400">·</span>
                            <span className="rounded bg-slate-900 px-2 py-0.5 font-mono text-[11px] font-bold text-white">
                                Rak {box.slot_code}
                            </span>
                        </span>
                        {box.short_label && box.short_label !== box.part_label && (
                            <span className="text-slate-500">Kode ringkas: {box.short_label}</span>
                        )}
                    </div>
                )}
            </Card>

            {/* Daftar Stok Item Tooling Terkait */}
            <section className="space-y-3">
                <div className="flex items-center justify-between">
                    <h3 className="flex items-center gap-1.5 text-sm font-extrabold text-slate-900">
                        <PackageCheck className="size-4 text-blue-600" />
                        Stok Tooling Saat Ini ({tools.length})
                    </h3>
                    {isAdmin && (
                        <Link
                            href="/qr-labels"
                            className="text-xs font-semibold text-blue-700 hover:underline"
                        >
                            Kelola Relayout / Kaitkan
                        </Link>
                    )}
                </div>

                {tools.length === 0 ? (
                    <Card>
                        <EmptyState
                            icon={Box}
                            title="Box belum dikaitkan ke item Control Stock"
                            description="Admin dapat mengaitkan part pada box ini melalui menu Label QR Code → Layout Box (Excel) agar stok & riwayat tampil otomatis."
                        />
                    </Card>
                ) : (
                    <div className="grid gap-3 md:grid-cols-2">
                        {tools.map((tool) => {
                            const isOrder = tool.status_info === 'ORDER';
                            return (
                                <Card
                                    key={tool.id}
                                    className={cn(
                                        'border-l-4 p-4',
                                        tool.is_empty
                                            ? 'border-l-red-600'
                                            : isOrder
                                              ? 'border-l-amber-500'
                                              : 'border-l-emerald-600',
                                    )}
                                >
                                    <div className="flex items-start justify-between gap-2">
                                        <div className="min-w-0">
                                            <p className="font-mono text-sm font-extrabold wrap-break-word text-slate-900">
                                                {tool.tools_name_yes}
                                            </p>
                                            <p className="mt-0.5 text-xs text-slate-600">
                                                {tool.tools_name} · Step {tool.step ?? '—'}
                                            </p>
                                            <p className="text-[11px] text-slate-500">
                                                {tool.machine_name ?? '—'} · Part No: {tool.part_no ?? '—'}
                                            </p>
                                        </div>
                                        <span
                                            className={cn(
                                                'shrink-0 rounded-full px-2 py-0.5 text-[10px] font-extrabold uppercase',
                                                tool.is_empty
                                                    ? 'bg-red-100 text-red-700'
                                                    : isOrder
                                                      ? 'bg-amber-100 text-amber-800'
                                                      : 'bg-emerald-100 text-emerald-800',
                                            )}
                                        >
                                            {tool.is_empty ? 'HABIS' : tool.status_info}
                                        </span>
                                    </div>

                                    <div className="mt-3 grid grid-cols-3 gap-2 rounded-lg bg-slate-50 p-2.5 text-center">
                                        <div>
                                            <p className="text-[10px] font-semibold text-slate-500">Stok Fisik</p>
                                            <p
                                                className={cn(
                                                    'text-base font-extrabold tabular-nums',
                                                    tool.is_empty ? 'text-red-600' : 'text-slate-900',
                                                )}
                                            >
                                                {formatInt(tool.current_stock)}
                                            </p>
                                        </div>
                                        <div>
                                            <p className="text-[10px] font-semibold text-slate-500">Min Stock</p>
                                            <p className="text-base font-extrabold tabular-nums text-slate-700">
                                                {formatInt(tool.min_stock_e)}
                                            </p>
                                        </div>
                                        <div>
                                            <p className="text-[10px] font-semibold text-slate-500">Life Time</p>
                                            <p
                                                className={cn(
                                                    'text-sm font-extrabold tabular-nums',
                                                    tool.life_level === 'red'
                                                        ? 'text-red-600'
                                                        : tool.life_level === 'yellow'
                                                          ? 'text-amber-600'
                                                          : 'text-slate-700',
                                                )}
                                            >
                                                {tool.life_tracked ? `${tool.life_usage_percent}%` : '—'}
                                            </p>
                                        </div>
                                    </div>

                                    <div className="mt-3 flex flex-wrap gap-2">
                                        <Link
                                            href={`/damage-reports/create?tool_id=${tool.id}`}
                                            className="inline-flex min-h-10 flex-1 items-center justify-center gap-1.5 rounded-lg bg-red-600 px-3 py-2 text-xs font-bold text-white transition hover:bg-red-700"
                                        >
                                            <TriangleAlert className="size-4" />
                                            Lapor Kerusakan
                                        </Link>
                                    </div>
                                </Card>
                            );
                        })}
                    </div>
                )}
            </section>

            {/* Riwayat (Mutasi Stok / Kerusakan / Life Time) */}
            {tools.length > 0 && (
                <Card className="overflow-hidden">
                    <div className="flex flex-wrap items-center justify-between gap-2 border-b border-slate-200 px-4 py-3">
                        <h3 className="flex items-center gap-1.5 text-sm font-extrabold text-slate-900">
                            <ClipboardList className="size-4 text-slate-600" />
                            Riwayat Item
                        </h3>
                        <div className="flex gap-1 rounded-lg bg-slate-100 p-1">
                            {HISTORY_TABS.map(({ key, label, icon: Icon }) => (
                                <button
                                    key={key}
                                    type="button"
                                    onClick={() => setTab(key)}
                                    className={cn(
                                        'inline-flex items-center gap-1 rounded-md px-2.5 py-1.5 text-xs font-bold transition',
                                        tab === key
                                            ? 'bg-white text-slate-900 shadow-xs'
                                            : 'text-slate-600 hover:text-slate-900',
                                    )}
                                >
                                    <Icon className="size-3.5" />
                                    {label}
                                </button>
                            ))}
                        </div>
                    </div>

                    <div className="divide-y divide-slate-100">
                        {tab === 'transactions' &&
                            (history.transactions.length === 0 ? (
                                <p className="p-5 text-center text-xs text-slate-500">Belum ada riwayat mutasi stok.</p>
                            ) : (
                                history.transactions.map((tx) => (
                                    <div key={tx.id} className="flex items-center justify-between gap-3 px-4 py-3 text-xs">
                                        <div className="min-w-0">
                                            <p className="font-bold text-slate-900">
                                                {tx.type_label}{' '}
                                                <span className="font-normal text-slate-500">· {tx.date}</span>
                                            </p>
                                            <p className="truncate text-slate-600">
                                                {tx.tool_name} · PIC: {tx.pic_name}
                                                {tx.reference_no ? ` · Ref: ${tx.reference_no}` : ''}
                                            </p>
                                        </div>
                                        <div className="shrink-0 text-right tabular-nums">
                                            <p
                                                className={cn(
                                                    'font-extrabold',
                                                    tx.qty_change > 0
                                                        ? 'text-emerald-700'
                                                        : tx.qty_change < 0
                                                          ? 'text-red-600'
                                                          : 'text-slate-700',
                                                )}
                                            >
                                                {formatSigned(tx.qty_change)}
                                            </p>
                                            <p className="text-[11px] text-slate-500">
                                                {tx.stock_before} → {tx.stock_after}
                                            </p>
                                        </div>
                                    </div>
                                ))
                            ))}

                        {tab === 'damages' &&
                            (history.damages.length === 0 ? (
                                <p className="p-5 text-center text-xs text-slate-500">Belum ada laporan kerusakan.</p>
                            ) : (
                                history.damages.map((dr) => (
                                    <div key={dr.id} className="flex items-start justify-between gap-3 px-4 py-3 text-xs">
                                        <div className="min-w-0">
                                            <p className="font-bold text-slate-900">
                                                {dr.report_no} · Shift {dr.shift}{' '}
                                                <span className="font-normal text-slate-500">· {dr.date}</span>
                                            </p>
                                            <p className="text-slate-600">
                                                {dr.operator_name} · {dr.reason} → {dr.action}
                                            </p>
                                            {dr.notes && <p className="mt-0.5 text-slate-500">{dr.notes}</p>}
                                        </div>
                                        <div className="shrink-0 text-right tabular-nums">
                                            <p className="font-extrabold text-red-600">-{dr.qty_replaced}</p>
                                            <p className="text-[11px] text-slate-500">Sisa: {dr.stock_after}</p>
                                        </div>
                                    </div>
                                ))
                            ))}

                        {tab === 'usages' &&
                            (history.usages.length === 0 ? (
                                <p className="p-5 text-center text-xs text-slate-500">Belum ada input life time.</p>
                            ) : (
                                history.usages.map((ul) => (
                                    <div key={ul.id} className="flex items-center justify-between gap-3 px-4 py-3 text-xs">
                                        <div className="min-w-0">
                                            <p className="font-bold text-slate-900">
                                                {ul.type_label}{' '}
                                                <span className="font-normal text-slate-500">· {ul.date}</span>
                                            </p>
                                            <p className="truncate text-slate-600">
                                                {ul.tool_name} · PIC: {ul.pic_name}
                                            </p>
                                        </div>
                                        <div className="shrink-0 text-right tabular-nums">
                                            <p className="font-extrabold text-blue-700">{formatInt(ul.qty)} shot</p>
                                            <p className="text-[11px] text-slate-500">
                                                Total: {formatInt(ul.life_used_after)}
                                            </p>
                                        </div>
                                    </div>
                                ))
                            ))}
                    </div>
                </Card>
            )}

            <div className="flex justify-center pt-1">
                <Button asChild variant="outline" size="sm">
                    <Link href={isAdmin ? '/' : '/pic/dashboard'}>Kembali ke Dashboard</Link>
                </Button>
            </div>
        </div>
    );

    if (isAdmin) {
        return (
            <AppLayout
                title="Detail Scan QR"
                subtitle={`Stok & riwayat terkini untuk ${token}`}
                showScanner={false}
            >
                {body}
            </AppLayout>
        );
    }

    return (
        <PicLayout showMenuButton showScanner={false}>
            <Head title={`Scan ${token}`} />
            {body}
        </PicLayout>
    );
}