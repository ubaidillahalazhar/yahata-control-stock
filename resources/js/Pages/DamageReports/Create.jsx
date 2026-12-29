import { useForm, usePage } from '@inertiajs/react';
import {
    Check,
    Hammer,
    MapPin,
    Minus,
    PackagePlus,
    Plus,
    Search,
    Send,
    TriangleAlert,
    X,
} from 'lucide-react';
import { useEffect, useMemo, useRef, useState } from 'react';
import ShotCountCompare from '@/Components/ShotCountCompare';
import StatusBadge from '@/Components/StatusBadge';
import ToolCombobox from '@/Components/ToolCombobox';
import { Button, Card, Field, Input, Textarea, cn } from '@/Components/ui';
import AppLayout from '@/Layouts/AppLayout';
import PicLayout from '@/Layouts/PicLayout';
import { formatInt } from '@/lib/format';
import { compareCounter, confirmMessage } from '@/lib/shotCount';
import { readStorage, STORAGE_KEYS, writeStorage } from '@/lib/storage';

const DAMAGE_REASONS = [
    { value: 'CHIPPING', label: 'Chipping/Gompal', desc: 'CHIPPING · Mata potong cuil atau gompal' },
    { value: 'BROKEN', label: 'Broken/Patah', desc: 'BROKEN · Part patah atau putus saat proses' },
    { value: 'WEAR_NORMAL', label: 'Wear/Aus Normal', desc: 'WEAR_NORMAL · Keausan wajar karena pemakaian' },
    { value: 'SETUP_ERROR', label: 'Setup Error', desc: 'SETUP_ERROR · Kesalahan setting mesin atau pemasangan' },
    { value: 'HABIS_LIFETIME', label: 'Habis Lifetime', desc: 'HABIS_LIFETIME · Mencapai batas maksimal shot count' },
    { value: 'PECAH_CRACK', label: 'Pecah/Crack', desc: 'PECAH_CRACK · Retak atau pecah pada bodi tooling' },
    { value: 'UNDER_LIFETIME', label: 'Under Lifetime', desc: 'UNDER_LIFETIME · Rusak sebelum mencapai target life time' },
    { value: 'SCRATCH', label: 'Scratch', desc: 'SCRATCH · Baret atau goresan pada permukaan kerja' },
    { value: 'BURRY', label: 'Burry', desc: 'BURRY · Timbul gram tajam atau hasil potong berlebih' },
    { value: 'OTHERS', label: 'Others', desc: 'OTHERS · Alasan lain (wajib isi detail di Catatan)' },
];

const ACTION_ICONS = { REPLACE_NEW: PackagePlus, REGRIND_REPAIR: Hammer };
const SHIFTS = [1, 2, 3];

export default function Create({ tools, selectedToolId, scope, reasons = [], actions }) {
    const authUser = usePage().props.auth?.user ?? null;
    const isAdmin = Boolean(authUser?.is_admin);
    // PIC melapor atas nama akunnya sendiri; hanya admin yang boleh mengisi nama operator lain.
    const operatorLocked = Boolean(authUser && !isAdmin);
    const savedShift = Number(readStorage(STORAGE_KEYS.shift));

    const { data, setData, post, processing, errors, transform } = useForm({
        tool_id: selectedToolId ?? '',
        operator_name: operatorLocked ? authUser.name : readStorage(STORAGE_KEYS.operatorName),
        shift: SHIFTS.includes(savedShift) ? savedShift : '',
        qty_replaced: 1,
        actual_shot_count: '',
        count_pending: false,
        damage_reason: '',
        action: 'REPLACE_NEW',
        notes: '',
        station_ids: [],
        replaced_at: '',
    });

    const isReplace = data.action === 'REPLACE_NEW';
    const countPending = isReplace && data.count_pending;
    const isOthers = data.damage_reason === 'OTHERS';

    const reasonOptions = useMemo(() => {
        const knownValues = new Set(DAMAGE_REASONS.map((item) => item.value));
        const extraFromBackend = reasons
            .filter((item) => !knownValues.has(item.value))
            .map((item) => ({
                value: item.value,
                label: item.label,
                desc: item.value,
            }));
        return [...DAMAGE_REASONS, ...extraFromBackend];
    }, [reasons]);

    const hasScope = Boolean(scope?.machine || scope?.rack);
    const [scoped, setScoped] = useState(hasScope);

    const scopedTools = useMemo(
        () =>
            tools.filter(
                (tool) =>
                    (!scope?.machine || tool.machine_name === scope.machine) &&
                    (!scope?.rack || tool.rack_location === scope.rack),
            ),
        [tools, scope],
    );
    const options = scoped && scopedTools.length > 0 ? scopedTools : tools;

    const tool = useMemo(() => tools.find((item) => item.id === Number(data.tool_id)) ?? null, [tools, data.tool_id]);
    const qty = Math.max(0, Number.parseInt(data.qty_replaced, 10) || 0);
    const cutsStock = actions.find((action) => action.value === data.action)?.cuts_stock ?? false;
    const stockAfter = tool ? tool.current_stock - (cutsStock ? qty : 0) : null;
    const insufficient = Boolean(tool && cutsStock && stockAfter < 0);
    const shotCount = Number(data.actual_shot_count);
    const lifeUsage =
        tool && data.actual_shot_count !== '' && !countPending && tool.life_time > 0
            ? Math.round((shotCount / tool.life_time) * 100)
            : null;
    // Multi-station: PIC mencentang station yang diganti; life per station.
    const stations = tool?.stations ?? [];
    const multiStation = stations.length > 1;
    const pickedStations = multiStation ? stations.filter((station) => data.station_ids.includes(station.id)) : stations;
    const trackedPicked = pickedStations.filter((station) => station.life_tracked);
    // Station belum dilacak: laporan ini hanya MENGAKTIFKAN life — tidak ada angka sistem untuk dibandingkan.
    const tracked = pickedStations.length > 0 ? trackedPicked.length > 0 : tool?.life_tracked !== false;
    // Angka sistem pembanding counter = station terlama (life terbesar) di antara yang diganti.
    const systemLife =
        trackedPicked.length > 0 ? Math.max(...trackedPicked.map((station) => station.life_used)) : (tool?.life_used ?? 0);
    // Hanya ganti baru yang menutup siklus life → hanya itu yang dibandingkan dengan sistem.
    const comparison =
        tool && tracked && isReplace && !countPending ? compareCounter(data.actual_shot_count, systemLife) : null;

    const chooseTool = (id) => setData((current) => ({ ...current, tool_id: id, station_ids: [] }));
    const toggleStation = (stationId) =>
        setData((current) => {
            const next = current.station_ids.includes(stationId)
                ? current.station_ids.filter((id) => id !== stationId)
                : [...current.station_ids, stationId];

            // Qty diganti mengikuti jumlah station (masih bisa diubah manual).
            return { ...current, station_ids: next, qty_replaced: Math.max(1, next.length) };
        });

    const submit = (event) => {
        event.preventDefault();

        if (comparison?.confirm && !window.confirm(confirmMessage(comparison))) {
            return;
        }
        if (!operatorLocked) {
            writeStorage(STORAGE_KEYS.operatorName, data.operator_name);
        }
        writeStorage(STORAGE_KEYS.shift, data.shift);
        // Centang "count belum dibawa" hanya berlaku untuk ganti baru.
        transform((payload) => ({
            ...payload,
            count_pending: countPending,
            actual_shot_count: countPending ? null : payload.actual_shot_count,
            station_ids: isReplace && multiStation ? payload.station_ids : [],
            replaced_at: isReplace ? payload.replaced_at : '',
        }));
        post('/damage-reports', { preserveScroll: true });
    };

    const formContent = (
        <div className="mx-auto max-w-xl">
            {!isAdmin && (
                <div className="mb-4">
                    <h1 className="text-lg font-extrabold tracking-tight text-slate-900 sm:text-xl">
                        Laporan Kerusakan &amp; Penggantian Part
                    </h1>
                    <p className="text-xs text-slate-500 sm:text-sm">
                        Pilih item tooling yang rusak dan lengkapi detail penggantian part.
                    </p>
                </div>
            )}

            <form onSubmit={submit} className="space-y-4 pb-28">
                <Section number={1} title="Item Tooling">
                    {hasScope && (
                        <div className="mb-3 flex flex-wrap items-center gap-2 text-xs">
                            <span className="inline-flex items-center gap-1 rounded-full bg-blue-50 px-2.5 py-1 font-semibold text-blue-800">
                                <MapPin className="size-3.5" />
                                {[scope.machine && `Mesin ${scope.machine}`, scope.rack && `Rak ${scope.rack}`]
                                    .filter(Boolean)
                                    .join(' · ')}
                                <span className="text-blue-500">({scopedTools.length} item)</span>
                            </span>
                            <button
                                type="button"
                                onClick={() => setScoped(!scoped)}
                                className="font-semibold text-blue-700 underline"
                            >
                                {scoped ? 'Tampilkan semua item' : 'Batasi ke QR ini'}
                            </button>
                        </div>
                    )}
                    <ToolCombobox
                        tools={options}
                        value={data.tool_id}
                        onChange={chooseTool}
                        invalid={Boolean(errors.tool_id)}
                        size="lg"
                    />
                    {errors.tool_id && <p className="mt-1 text-xs font-semibold text-red-600">{errors.tool_id}</p>}

                    {tool && (
                        <div className="mt-3 grid grid-cols-3 gap-2 rounded-lg bg-slate-50 p-3 text-center">
                            <Mini
                                label="Stok"
                                value={formatInt(tool.current_stock)}
                                strong={tool.status_info === 'ORDER' ? 'text-red-600' : 'text-slate-900'}
                            />
                            <Mini label="Min (E)" value={formatInt(tool.min_stock_e)} />
                            <div className="flex flex-col items-center justify-center gap-1">
                                <span className="text-[10px] font-semibold text-slate-500 uppercase">Status</span>
                                <StatusBadge status={tool.status_info} />
                            </div>
                            <p className="col-span-3 text-xs text-slate-500">
                                {tool.tools_name} · Step {tool.step ?? '—'} · Life time {formatInt(tool.life_time)} pcs
                            </p>
                        </div>
                    )}
                </Section>

                <Section number={2} title="Operator & Shift">
                    <div className="space-y-4">
                        <Field
                            label="Nama Operator"
                            required
                            error={errors.operator_name}
                            hint={operatorLocked ? 'Sesuai akun yang sedang login' : undefined}
                        >
                            <Input
                                value={data.operator_name}
                                onChange={(event) => setData('operator_name', event.target.value)}
                                invalid={Boolean(errors.operator_name)}
                                placeholder="Nama lengkap"
                                autoComplete="name"
                                readOnly={operatorLocked}
                                className={cn(
                                    'h-12 text-base',
                                    operatorLocked && 'bg-slate-100 font-semibold text-slate-700',
                                )}
                            />
                        </Field>
                        <Field label="Shift" required error={errors.shift}>
                            <div className="grid grid-cols-3 gap-2">
                                {SHIFTS.map((shift) => (
                                    <button
                                        key={shift}
                                        type="button"
                                        onClick={() => setData('shift', shift)}
                                        aria-pressed={data.shift === shift}
                                        className={cn(
                                            'min-h-12 rounded-lg border text-base font-bold transition',
                                            data.shift === shift
                                                ? 'border-blue-600 bg-blue-600 text-white'
                                                : 'border-slate-300 bg-white text-slate-700',
                                        )}
                                    >
                                        Shift {shift}
                                    </button>
                                ))}
                            </div>
                        </Field>
                    </div>
                </Section>

                <Section number={3} title="Detail Kerusakan">
                    <div className="space-y-4">
                        {tool && multiStation && isReplace && (
                            <Field
                                label="Station yang diganti"
                                required
                                error={errors.station_ids ?? errors['station_ids.0']}
                                hint={`Tool ini terpasang di ${stations.length} station — centang yang diganti saja`}
                            >
                                <div className="grid grid-cols-2 gap-2 sm:grid-cols-3">
                                    {stations.map((station) => {
                                        const active = data.station_ids.includes(station.id);

                                        return (
                                            <button
                                                key={station.id}
                                                type="button"
                                                onClick={() => toggleStation(station.id)}
                                                aria-pressed={active}
                                                className={cn(
                                                    'flex min-h-11 flex-col items-start rounded-lg border px-3 py-2 text-left transition',
                                                    active
                                                        ? 'border-blue-600 bg-blue-50 ring-2 ring-blue-600/30'
                                                        : 'border-slate-300 bg-white',
                                                )}
                                            >
                                                <span className="flex w-full items-center justify-between text-base font-bold">
                                                    {station.code}
                                                    <span
                                                        className={cn(
                                                            'flex size-5 items-center justify-center rounded border text-xs',
                                                            active
                                                                ? 'border-blue-600 bg-blue-600 text-white'
                                                                : 'border-slate-300',
                                                        )}
                                                    >
                                                        {active ? '✓' : ''}
                                                    </span>
                                                </span>
                                                <span className="text-[11px] text-slate-500 tabular-nums">
                                                    {station.life_tracked
                                                        ? `Life ${station.life_usage_percent}% · ${formatInt(station.life_used)} pcs`
                                                        : 'Belum dilacak'}
                                                </span>
                                            </button>
                                        );
                                    })}
                                </div>
                            </Field>
                        )}
                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                            <Field label="Qty Diganti" required error={errors.qty_replaced}>
                                <div className="flex items-stretch">
                                    <button
                                        type="button"
                                        onClick={() => setData('qty_replaced', Math.max(1, qty - 1))}
                                        className="flex min-h-12 w-11 shrink-0 items-center justify-center rounded-l-md border border-r-0 border-slate-300 bg-slate-50"
                                        aria-label="Kurangi"
                                    >
                                        <Minus className="size-4" />
                                    </button>
                                    <Input
                                        type="number"
                                        inputMode="numeric"
                                        min={1}
                                        value={data.qty_replaced}
                                        onChange={(event) => setData('qty_replaced', event.target.value)}
                                        invalid={Boolean(errors.qty_replaced)}
                                        className="h-12 rounded-none text-center text-lg font-bold"
                                    />
                                    <button
                                        type="button"
                                        onClick={() => setData('qty_replaced', qty + 1)}
                                        className="flex min-h-12 w-11 shrink-0 items-center justify-center rounded-r-md border border-l-0 border-slate-300 bg-slate-50"
                                        aria-label="Tambah"
                                    >
                                        <Plus className="size-4" />
                                    </button>
                                </div>
                            </Field>
                            <Field
                                label={tracked ? 'Aktual Shot Count' : 'Aktual Shot Count (opsional)'}
                                required={!countPending && tracked}
                                error={errors.actual_shot_count}
                                hint={
                                    countPending
                                        ? 'Diisi nanti dari Riwayat'
                                        : !tracked && data.actual_shot_count === ''
                                          ? 'Boleh kosong untuk tool lama'
                                          : lifeUsage !== null
                                            ? `${lifeUsage}% dari life time`
                                            : 'Angka counter mesin'
                                }
                            >
                                <Input
                                    type="number"
                                    inputMode="numeric"
                                    min={0}
                                    value={countPending ? '' : data.actual_shot_count}
                                    onChange={(event) => setData('actual_shot_count', event.target.value)}
                                    invalid={Boolean(errors.actual_shot_count)}
                                    placeholder={countPending ? 'menunggu' : 'mis. 185000'}
                                    disabled={countPending}
                                    className="h-12 text-base font-semibold tabular-nums disabled:bg-slate-100"
                                />
                            </Field>
                        </div>

                        {isReplace && (
                            <label className="flex min-h-11 items-start gap-2.5 rounded-lg border border-slate-200 bg-slate-50 px-3 py-2.5 text-sm">
                                <input
                                    type="checkbox"
                                    checked={data.count_pending}
                                    onChange={(event) => setData('count_pending', event.target.checked)}
                                    className="mt-0.5 size-4"
                                />
                                <span>
                                    <span className="font-semibold text-slate-800">Count belum dibawa</span>
                                    <span className="block text-xs text-slate-500">
                                        Laporan tetap disimpan dan stok tetap dipotong. Lengkapi angka counter nanti dari
                                        Riwayat Laporan (admin diberi peringatan setelah 24 jam).
                                    </span>
                                </span>
                            </label>
                        )}
                        {isReplace && (
                            <Field
                                label="Waktu penggantian (opsional)"
                                error={errors.replaced_at}
                                hint="Isi hanya bila laporan terlambat. Kosong = sekarang"
                            >
                                <Input
                                    type="datetime-local"
                                    value={data.replaced_at}
                                    onChange={(event) => setData('replaced_at', event.target.value)}
                                    invalid={Boolean(errors.replaced_at)}
                                    className="h-12 text-base"
                                />
                            </Field>
                        )}
                        {errors.count_pending && (
                            <p className="text-xs font-semibold text-red-600">{errors.count_pending}</p>
                        )}

                        {tool && tracked && isReplace && !countPending && (
                            <ShotCountCompare system={systemLife} comparison={comparison} mode="close" />
                        )}
                        {tool && !tracked && (
                            <p className="rounded-lg border border-sky-200 bg-sky-50 px-3 py-2.5 text-sm text-sky-900">
                                {isReplace ? (
                                    <>
                                        <b>Aktivasi life time:</b>{' '}
                                        {multiStation
                                            ? `station ${pickedStations.map((station) => station.code).join(', ') || 'yang dipilih'}`
                                            : 'tool ini'}{' '}
                                        belum dilacak. Setelah laporan Ganti Baru ini disimpan, life-nya mulai dihitung dari{' '}
                                        <b>0</b> sejak {data.replaced_at ? 'waktu penggantian' : 'saat ini'}.
                                    </>
                                ) : (
                                    <>
                                        Life tool ini <b>belum dilacak</b>. Pelacakan dimulai saat tool diganti baru
                                        (pilih tindakan Ganti Baru).
                                    </>
                                )}
                            </p>
                        )}

                        <Field label="Alasan Kerusakan" required error={errors.damage_reason}>
                            <ReasonCombobox
                                options={reasonOptions}
                                value={data.damage_reason}
                                onChange={(val) => setData('damage_reason', val)}
                                invalid={Boolean(errors.damage_reason)}
                            />
                        </Field>
                    </div>
                </Section>

                <Section number={4} title="Tindakan">
                    <div className="grid grid-cols-1 gap-2">
                        {actions.map((action) => {
                            const Icon = ACTION_ICONS[action.value] ?? Hammer;
                            const active = data.action === action.value;

                            return (
                                <button
                                    key={action.value}
                                    type="button"
                                    onClick={() => setData('action', action.value)}
                                    aria-pressed={active}
                                    className={cn(
                                        'flex min-h-13 items-center gap-3 rounded-lg border px-4 py-3 text-left transition',
                                        active
                                            ? 'border-blue-600 bg-blue-50 ring-2 ring-blue-600'
                                            : 'border-slate-300 bg-white',
                                    )}
                                >
                                    <Icon
                                        className={cn('size-6 shrink-0', active ? 'text-blue-700' : 'text-slate-500')}
                                        aria-hidden="true"
                                    />
                                    <span>
                                        <span className="block text-sm font-bold text-slate-900">{action.label}</span>
                                        <span className="block text-xs text-slate-500">
                                            {action.cuts_stock
                                                ? 'Stok otomatis dipotong sesuai qty'
                                                : 'Part diperbaiki, stok tidak berubah'}
                                        </span>
                                    </span>
                                </button>
                            );
                        })}
                    </div>
                    {errors.action && <p className="mt-1 text-xs font-semibold text-red-600">{errors.action}</p>}

                    {tool && cutsStock && (
                        <div
                            className={cn(
                                'mt-3 rounded-lg border px-4 py-3 text-sm',
                                insufficient
                                    ? 'border-red-300 bg-red-50 text-red-800'
                                    : 'border-emerald-300 bg-emerald-50 text-emerald-900',
                            )}
                        >
                            {insufficient ? (
                                <p className="flex items-center gap-2 font-semibold">
                                    <TriangleAlert className="size-4 shrink-0" /> Stok sistem hanya{' '}
                                    {formatInt(tool.current_stock)} pcs. Hubungi admin gudang.
                                </p>
                            ) : (
                                <p>
                                    Stok akan berubah <b>{formatInt(tool.current_stock)}</b> →{' '}
                                    <b>{formatInt(stockAfter)}</b> pcs
                                    {stockAfter < tool.min_stock_e && (
                                        <span className="font-bold text-red-700"> (di bawah Min Stock → ORDER)</span>
                                    )}
                                </p>
                            )}
                        </div>
                    )}

                    <Field label="Catatan" required={isOthers} className="mt-4" error={errors.notes}>
                        <Textarea
                            rows={2}
                            value={data.notes}
                            onChange={(event) => setData('notes', event.target.value)}
                            required={isOthers}
                            placeholder={isOthers ? 'Wajib jelaskan detail alasan kerusakan...' : 'opsional'}
                        />
                    </Field>
                </Section>

                <div
                    className={cn(
                        'fixed inset-x-0 bottom-0 z-20 border-t border-slate-200 bg-white/95 px-4 pt-3 pb-[calc(0.75rem+env(safe-area-inset-bottom))] backdrop-blur',
                        isAdmin && 'lg:pl-64',
                    )}
                >
                    <div className="mx-auto flex max-w-xl gap-2">
                        {tool && (
                            <Button
                                variant="outline"
                                size="lg"
                                className="min-h-11"
                                onClick={() => setData('tool_id', '')}
                                aria-label="Ganti item"
                            >
                                <X className="size-5" />
                            </Button>
                        )}
                        <Button
                            type="submit"
                            size="lg"
                            className="min-h-11 flex-1"
                            loading={processing}
                            disabled={!tool || insufficient}
                        >
                            <Send className="size-5" /> Kirim Laporan
                        </Button>
                    </div>
                </div>
            </form>
        </div>
    );

    if (isAdmin) {
        return (
            <AppLayout title="Form Kerusakan (QR)" subtitle="Input laporan kerusakan & penggantian part tooling">
                {formContent}
            </AppLayout>
        );
    }

    return <PicLayout showMenuButton>{formContent}</PicLayout>;
}

function ReasonCombobox({ options, value, onChange, invalid }) {
    const [open, setOpen] = useState(false);
    const [query, setQuery] = useState('');
    const [isFiltering, setIsFiltering] = useState(false);
    const containerRef = useRef(null);
    const inputRef = useRef(null);

    const selected = useMemo(() => options.find((item) => item.value === value) ?? null, [options, value]);

    const filtered = useMemo(() => {
        if (!isFiltering || !query.trim()) return options;
        const keyword = query.trim().toLowerCase();
        return options.filter(
            (item) =>
                item.label.toLowerCase().includes(keyword) ||
                item.value.toLowerCase().includes(keyword) ||
                (item.desc && item.desc.toLowerCase().includes(keyword)),
        );
    }, [options, query, isFiltering]);

    useEffect(() => {
        if (!open) return undefined;

        const handleOutsideClick = (event) => {
            if (containerRef.current && !containerRef.current.contains(event.target)) {
                setOpen(false);
                setIsFiltering(false);
                setQuery('');
            }
        };
        const handleKeyDown = (event) => {
            if (event.key === 'Escape') {
                setOpen(false);
                setIsFiltering(false);
                setQuery('');
            }
        };

        document.addEventListener('mousedown', handleOutsideClick);
        document.addEventListener('keydown', handleKeyDown);
        return () => {
            document.removeEventListener('mousedown', handleOutsideClick);
            document.removeEventListener('keydown', handleKeyDown);
        };
    }, [open]);

    const handleOpen = () => {
        setOpen(true);
        setIsFiltering(false);
        setQuery(selected ? selected.label : '');
    };

    const handleInputChange = (event) => {
        const nextQuery = event.target.value;
        setQuery(nextQuery);
        setIsFiltering(true);
        setOpen(true);
        if (value) {
            onChange('');
        }
    };

    const handleSelect = (optionValue) => {
        onChange(optionValue);
        setOpen(false);
        setIsFiltering(false);
        setQuery('');
    };

    const handleClear = () => {
        onChange('');
        setQuery('');
        setIsFiltering(false);
        setOpen(true);
        inputRef.current?.focus();
    };

    const displayValue = open ? query : selected ? selected.label : query;
    const showClear = Boolean(selected || query);

    return (
        <div ref={containerRef} className="relative">
            <div className="relative flex items-center">
                <Search className="pointer-events-none absolute left-3.5 size-4 text-slate-400" aria-hidden="true" />
                <input
                    ref={inputRef}
                    type="text"
                    role="combobox"
                    aria-expanded={open}
                    aria-autocomplete="list"
                    value={displayValue}
                    onFocus={handleOpen}
                    onClick={handleOpen}
                    onChange={handleInputChange}
                    placeholder="Cari alasan kerusakan (mis. Chipping, Broken, Lifetime)..."
                    className={cn(
                        'h-12 w-full rounded-lg border bg-white pr-10 pl-10 text-base transition placeholder:font-normal placeholder:text-slate-400 focus:outline-none md:text-sm',
                        selected && !isFiltering ? 'font-bold text-slate-900' : 'font-normal text-slate-900',
                        invalid
                            ? 'border-red-500 ring-1 ring-red-500'
                            : open
                              ? 'border-blue-600 ring-2 ring-blue-600/20'
                              : 'border-slate-300 hover:border-slate-400',
                    )}
                />
                {showClear && (
                    <button
                        type="button"
                        onClick={handleClear}
                        aria-label="Hapus alasan kerusakan"
                        className="absolute right-3 rounded p-1.5 text-slate-400 transition hover:bg-slate-100 hover:text-slate-600"
                    >
                        <X className="size-4" />
                    </button>
                )}
            </div>

            {open && (
                <ul
                    role="listbox"
                    className="absolute z-30 mt-1.5 max-h-64 w-full divide-y divide-slate-100 overflow-y-auto rounded-lg border border-slate-200 bg-white shadow-lg"
                >
                    {filtered.length === 0 ? (
                        <li className="px-3.5 py-3 text-center text-sm text-slate-500">
                            Alasan kerusakan tidak ditemukan.
                        </li>
                    ) : (
                        filtered.map((item, idx) => {
                            const isSelected = item.value === value;
                            return (
                                <li key={item.value} role="option" aria-selected={isSelected}>
                                    <button
                                        type="button"
                                        onClick={() => handleSelect(item.value)}
                                        className={cn(
                                            'flex min-h-11 w-full items-center justify-between gap-3 px-3.5 py-2.5 text-left transition',
                                            isSelected ? 'bg-blue-50/70' : 'hover:bg-slate-50',
                                        )}
                                    >
                                        <div className="min-w-0">
                                            <p className="truncate text-sm font-bold text-slate-900">{item.label}</p>
                                            <p className="mt-0.5 truncate text-xs text-slate-500">{item.desc}</p>
                                        </div>
                                        <div className="shrink-0 text-right">
                                            {isSelected ? (
                                                <span className="inline-flex items-center gap-1 rounded bg-blue-100 px-1.5 py-0.5 text-[10px] font-bold text-blue-700 uppercase">
                                                    <Check className="size-3" /> Dipilih
                                                </span>
                                            ) : (
                                                <span className="block text-[11px] font-bold tabular-nums text-slate-400">
                                                    #{String(idx + 1).padStart(2, '0')}
                                                </span>
                                            )}
                                        </div>
                                    </button>
                                </li>
                            );
                        })
                    )}
                </ul>
            )}
        </div>
    );
}

function Section({ number, title, children }) {
    return (
        <Card className="p-4">
            <h2 className="mb-3 flex items-center gap-2 text-sm font-extrabold tracking-wide text-slate-800 uppercase">
                <span className="flex size-6 items-center justify-center rounded-full bg-slate-900 text-xs text-white">
                    {number}
                </span>
                {title}
            </h2>
            {children}
        </Card>
    );
}

function Mini({ label, value, strong = 'text-slate-900' }) {
    return (
        <div>
            <p className="text-[10px] font-semibold text-slate-500 uppercase">{label}</p>
            <p className={cn('text-xl font-extrabold tabular-nums', strong)}>{value}</p>
        </div>
    );
}