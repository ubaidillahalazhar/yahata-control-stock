import { router, usePage } from '@inertiajs/react';
import { Ban, FileSpreadsheet, Filter, Gauge, History, X } from 'lucide-react';
import { useCallback, useState } from 'react';
import Modal from '@/Components/Modal';
import Pagination from '@/Components/Pagination';
import ToolCombobox from '@/Components/ToolCombobox';
import UsageForm, { CancelBatchForm, CancelUsageForm, CorrectUsageForm } from '@/Components/UsageForm';
import UsageLogTable from '@/Components/UsageLogTable';
import { Button, Card, CardHeader, EmptyState, Field, Input, Select } from '@/Components/ui';
import AppLayout from '@/Layouts/AppLayout';
import PicLayout from '@/Layouts/PicLayout';
import { formatInt } from '@/lib/format';
import { LIFE_TONES } from '@/lib/life';
import { cleanParams } from '@/lib/urls';

const EMPTY_FILTERS = { tool_id: '', batch: '', from: '', to: '', type: '', state: '', sort: '' };

/** Tanggal hari ini (zona waktu lokal) format Y-m-d. */
function todayIso() {
    const now = new Date();
    const pad = (value) => String(value).padStart(2, '0');

    return `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())}`;
}

export default function Index({ tools, logs, filters, totals, batches = [], changeWindowHours = 24 }) {
    const isAdmin = Boolean(usePage().props.auth?.user?.is_admin);
    const [form, setForm] = useState({ ...EMPTY_FILTERS, ...filters });
    const [cancelling, setCancelling] = useState(null);
    const closeCancel = useCallback(() => setCancelling(null), []);
    const [correcting, setCorrecting] = useState(null);
    const closeCorrect = useCallback(() => setCorrecting(null), []);
    const [inputOpen, setInputOpen] = useState(false);
    const closeInput = useCallback(() => setInputOpen(false), []);
    const [batchCancelOpen, setBatchCancelOpen] = useState(false);
    const closeBatchCancel = useCallback(() => setBatchCancelOpen(false), []);
    const activeBatch = filters.batch ?? '';
    const activeBatchLabel = batches.find((batch) => batch.value === activeBatch)?.label ?? activeBatch;
    const today = todayIso();
    const sort = form.sort === 'asc' ? 'asc' : 'desc';
    const { errors = {} } = usePage().props;

    const apply = (next) => {
        setForm(next);
        router.get('/tool-usages', cleanParams(next), { preserveState: true, preserveScroll: true, replace: true });
    };
    const change = (key) => (value) => apply({ ...form, [key]: value });
    // Urutan bukan filter: tidak ikut menentukan "tidak ada data yang cocok" / tombol Reset.
    const hasFilter = Object.entries(form).some(([key, value]) => key !== 'sort' && value !== '' && value !== null);
    const toggleSort = () => apply({ ...form, sort: sort === 'desc' ? 'asc' : '' });

    const content = (
        <>
            <Card className="min-w-0">
                <CardHeader
                    icon={History}
                    title="Riwayat Input Pemakaian Life Time (Day)"
                    subtitle={`Total pemakaian aktif (sesuai filter): ${formatInt(totals.qty)} pcs dari ${formatInt(totals.rows)} input`}
                    actions={
                        <ul className="flex flex-wrap gap-1.5 text-xs">
                            {Object.entries(LIFE_TONES).map(([key, tone]) => (
                                <li key={key} className={`rounded px-2 py-1 font-semibold ring-1 ring-inset ${tone.soft}`}>
                                    {tone.range} · {key === 'red' ? 'ORDER' : 'SECURE'}
                                </li>
                            ))}
                        </ul>
                    }
                />

                <div className="grid gap-3 border-b border-slate-200 p-4 sm:grid-cols-2 lg:grid-cols-4 xl:grid-cols-[minmax(240px,1.4fr)_minmax(180px,1fr)_145px_145px_135px_130px_auto] xl:items-end">
                    <div className="min-w-0 sm:col-span-2 lg:col-span-2 xl:col-span-1">
                        <Field label="Tool">
                            <ToolCombobox tools={tools} value={form.tool_id} onChange={change('tool_id')} />
                        </Field>
                    </div>
                    <div className="min-w-0 sm:col-span-2 lg:col-span-2 xl:col-span-1">
                        <Field label="Batch Excel">
                            <Select value={form.batch} onChange={(event) => change('batch')(event.target.value)}>
                                <option value="">Semua batch</option>
                                {batches.map((batch) => (
                                    <option key={batch.value} value={batch.value}>
                                        {batch.label} · {batch.created_at_display}
                                    </option>
                                ))}
                                {form.batch && !batches.some((batch) => batch.value === form.batch) && (
                                    <option value={form.batch}>{form.batch}</option>
                                )}
                            </Select>
                        </Field>
                    </div>
                    <div className="min-w-0">
                        <Field label="Day start">
                            <Input
                                type="date"
                                value={form.from}
                                max={form.to || today}
                                onChange={(event) => change('from')(event.target.value)}
                            />
                        </Field>
                    </div>
                    <div className="min-w-0">
                        <Field label="Day end" error={errors.to}>
                            <Input
                                type="date"
                                value={form.to || today}
                                min={form.from || undefined}
                                onChange={(event) => change('to')(event.target.value === today ? '' : event.target.value)}
                                title="Kosong = sampai hari ini"
                            />
                        </Field>
                    </div>
                    <div className="min-w-0">
                        <Field label="Jenis">
                            <Select value={form.type} onChange={(event) => change('type')(event.target.value)}>
                                <option value="">Semua</option>
                                <option value="USAGE">Pemakaian</option>
                                <option value="ADJUST">Koreksi Count</option>
                            </Select>
                        </Field>
                    </div>
                    <div className="min-w-0">
                        <Field label="Status">
                            <Select value={form.state} onChange={(event) => change('state')(event.target.value)}>
                                <option value="">Semua</option>
                                <option value="active">Aktif</option>
                                <option value="cancelled">Dibatalkan</option>
                                <option value="check">Perlu dicek</option>
                            </Select>
                        </Field>
                    </div>
                    <div className="sm:col-span-2 lg:col-span-4 lg:justify-self-end xl:col-span-1 xl:justify-self-auto">
                        <Button
                            variant="ghost"
                            onClick={() => apply({ ...EMPTY_FILTERS, sort: form.sort })}
                            disabled={!hasFilter}
                        >
                            <X className="size-4" /> Reset
                        </Button>
                    </div>
                </div>

                {activeBatch && (
                    <div className="flex flex-wrap items-center justify-between gap-2 border-b border-slate-200 bg-sky-50 px-4 py-2 text-sm text-sky-900">
                        <span className="flex items-center gap-2">
                            <FileSpreadsheet className="size-4" />
                            Import Excel <b>{activeBatchLabel}</b>
                            <span className="font-mono text-xs text-sky-700">({activeBatch})</span> · {formatInt(totals.rows)} input
                            aktif ·{' '}
                            {formatInt(totals.qty)} pcs
                        </span>
                        {isAdmin && totals.rows > 0 && (
                            <Button variant="outline-danger" size="xs" onClick={() => setBatchCancelOpen(true)}>
                                <Ban className="size-3.5" /> Batalkan seluruh batch
                            </Button>
                        )}
                    </div>
                )}

                {logs.data.length === 0 ? (
                    <EmptyState
                        icon={hasFilter ? Filter : History}
                        title={hasFilter ? 'Tidak ada input yang cocok' : 'Belum ada input pemakaian'}
                        description={hasFilter ? 'Ubah atau reset filter.' : 'Input pertama akan muncul di sini.'}
                    />
                ) : (
                    <div className="overflow-x-auto">
                        <UsageLogTable
                            logs={logs.data}
                            showTool
                            onCancel={setCancelling}
                            onCorrect={setCorrecting}
                            sort={sort}
                            onToggleSort={toggleSort}
                        />
                    </div>
                )}
                <Pagination meta={logs.meta} links={logs.links} />
            </Card>

            <Modal
                open={inputOpen}
                onClose={closeInput}
                title="Input Pemakaian Life Time"
                subtitle="1 input = 1 baris riwayat"
            >
                {inputOpen && (
                    <UsageForm tools={tools} initialToolId={form.tool_id || null} onSuccess={closeInput} />
                )}
            </Modal>

            <Modal open={batchCancelOpen} onClose={closeBatchCancel} title="Batalkan Batch Import" subtitle={activeBatchLabel}>
                {batchCancelOpen && activeBatch && (
                    <CancelBatchForm
                        batchNo={activeBatch}
                        batchLabel={activeBatchLabel}
                        activeRows={totals.rows}
                        totalQty={totals.qty}
                        onSuccess={closeBatchCancel}
                    />
                )}
            </Modal>

            <Modal
                open={cancelling !== null}
                onClose={closeCancel}
                title="Batalkan Input"
                subtitle={cancelling?.tool?.tools_name_yes}
            >
                {cancelling && <CancelUsageForm key={cancelling.id} log={cancelling} onSuccess={closeCancel} />}
            </Modal>

            <Modal
                open={correcting !== null}
                onClose={closeCorrect}
                title="Koreksi Input Pemakaian"
                subtitle={correcting?.tool?.tools_name_yes}
            >
                {correcting && <CorrectUsageForm key={correcting.id} log={correcting} onSuccess={closeCorrect} />}
            </Modal>
        </>
    );

    if (isAdmin) {
        return (
            <AppLayout
                title="Pemakaian Life Time (Day)"
                subtitle="Riwayat seluruh input pemakaian · salah jumlah / tanggal → Koreksi · ganti tool ada di Riwayat Kerusakan"
                actions={
                    <Button size="sm" onClick={() => setInputOpen(true)}>
                        <Gauge className="size-4" /> Input Pemakaian
                    </Button>
                }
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
                        Count Lifetime — Pemakaian Life Time (Day)
                    </h1>
                    <p className="text-xs text-slate-500 sm:text-sm">
                        Catat &amp; pantau pemakaian harian tooling · input Anda bisa dikoreksi / dibatalkan
                        maks. {changeWindowHours} jam setelah dicatat; lewat dari itu hubungi admin
                    </p>
                </div>
                <Button size="sm" onClick={() => setInputOpen(true)}>
                    <Gauge className="size-4" /> Input Pemakaian
                </Button>
            </div>
            {content}
        </PicLayout>
    );
}