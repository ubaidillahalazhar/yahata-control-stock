import { useForm } from '@inertiajs/react';
import { CircleCheck, Gauge, TriangleAlert } from 'lucide-react';
import { useState } from 'react';
import { Button, Card, CardHeader, Stat, cn } from '@/Components/ui';
import { formatInt } from '@/lib/format';
import { lifeSummary, toneOf } from '@/lib/life';

const heldCount = (row) => Object.keys(row.held_tools ?? {}).length;

/** Baris ini punya tool yang ditahan (sudah tercakup count laporan Ganti Baru). */
const isHeld = (row) => heldCount(row) > 0;

/**
 * Review hasil upload Production Report sebelum diterapkan. 1 baris = 1 cycle per hari.
 * All-or-nothing: bila ada baris file yang salah (untuk mesin di master), tombol Terapkan nonaktif.
 * Tool yang ditahan tidak dimasukkan kecuali dicentang "Tetap masukkan".
 */
export default function UsageImportReview({ preview, onClose }) {
    const [included, setIncluded] = useState(() => new Set());
    const [onlyHeld, setOnlyHeld] = useState(false);
    const form = useForm({ token: preview.token, include_rows: [] });
    const hasErrors = preview.summary.error_rows > 0;

    const toggle = (rowNumber) =>
        setIncluded((current) => {
            const next = new Set(current);
            next.has(rowNumber) ? next.delete(rowNumber) : next.add(rowNumber);
            return next;
        });

    /** Jumlah baris pemakaian (per tool) yang ditulis dari satu baris review. */
    const writesOf = (row) => row.writes + (included.has(row.row) ? heldCount(row) : 0);
    const entries = preview.rows.reduce((sum, row) => sum + writesOf(row), 0);

    // life_used_after dari server = tanpa baris ditahan; tambahkan yang dicentang "Tetap masukkan".
    const toolImpact = preview.tools.map((tool) => {
        const extra = preview.rows
            .filter((row) => included.has(row.row))
            .map((row) => row.held_tools[tool.tool_id])
            .filter((held) => held && tool.tracked && held.to > tool.cycle_start_at)
            .reduce((sum, held) => sum + held.qty, 0);

        return {
            ...tool,
            before: lifeSummary(tool.life_time, tool.life_used_before, tool.tracked),
            after: lifeSummary(tool.life_time, tool.life_used_after + extra, tool.tracked),
        };
    });

    const overLimit = toolImpact.filter((tool) => tool.after.percent > 100).length;
    const rows = onlyHeld ? preview.rows.filter(isHeld) : preview.rows;
    const applyErrors = Object.values(form.errors);

    const apply = () => {
        form.transform((data) => ({ ...data, include_rows: [...included] }));
        form.post('/sync/usage-apply', { preserveScroll: true, preserveState: true, onSuccess: onClose });
    };

    return (
        <Card className="mt-5">
            <CardHeader
                icon={Gauge}
                title={`Review Import Production Report · mulai ${preview.start_label}`}
                subtitle={`File: ${preview.file_name} · belum ada data yang dimasukkan`}
                actions={
                    <label className="flex items-center gap-2 text-sm font-semibold text-slate-700">
                        <input
                            type="checkbox"
                            checked={onlyHeld}
                            onChange={(event) => setOnlyHeld(event.target.checked)}
                            className="size-4"
                        />
                        Hanya baris ditahan
                    </label>
                }
            />

            <div className="grid grid-cols-2 gap-2 border-b border-slate-200 p-4 sm:grid-cols-3 lg:grid-cols-6">
                <Stat label="Baris cycle" value={formatInt(preview.summary.rows)} />
                <Stat
                    label="Bermasalah"
                    value={formatInt(preview.summary.error_rows)}
                    valueClassName={hasErrors ? 'text-red-600' : undefined}
                />
                <Stat
                    label="Ditahan"
                    value={formatInt(preview.summary.held_rows)}
                    valueClassName={preview.summary.held_rows ? 'text-amber-700' : undefined}
                />
                <Stat label="Baru" value={formatInt(preview.summary.new_rows)} valueClassName="text-emerald-700" />
                <Stat
                    label="Update (berubah / sama)"
                    value={`${formatInt(preview.summary.changed_rows)} / ${formatInt(preview.summary.same_rows)}`}
                    valueClassName={preview.summary.changed_rows ? 'text-blue-700' : undefined}
                />
                <Stat label="Akan ditulis" value={`${formatInt(entries)} baris`} />
            </div>

            {hasErrors && (
                <>
                    <Notice tone="red">
                        {formatInt(preview.summary.error_rows)} baris bermasalah — TIDAK ADA yang dimasukkan. Perbaiki baris ini
                        di file Production Report, lalu upload ulang.
                    </Notice>
                    <ul className="max-h-48 space-y-1 overflow-auto border-b border-slate-200 px-4 py-3 text-xs text-red-700">
                        {preview.errors.map((item) => (
                            <li key={item.row}>
                                <b>Baris {item.row}</b> · {item.machine_name} · {item.part_no}: {item.reasons.join('; ')}
                            </li>
                        ))}
                    </ul>
                </>
            )}
            {preview.summary.changed_rows > 0 && (
                <Notice tone="blue">
                    {formatInt(preview.summary.changed_rows)} baris sudah pernah diimport dengan jumlah atau jam akhir berbeda
                    — data lama <b>diupdate</b> ke angka file ini.
                </Notice>
            )}
            {preview.summary.locked_rows > 0 && (
                <Notice tone="amber">
                    {formatInt(preview.summary.locked_rows)} baris pernah dikoreksi admin — angka koreksi <b>tidak ditimpa</b>
                    {preview.summary.flagged > 0 &&
                        `. ${formatInt(preview.summary.flagged)} di antaranya ditandai "perlu dicek" karena hitungan sistem berubah`}
                    .
                </Notice>
            )}
            {preview.other_inputs && (
                <Notice tone="amber">
                    Ada {formatInt(preview.other_inputs.rows)} input pemakaian lain (manual / import lama, total{' '}
                    {formatInt(preview.other_inputs.total_qty)} pcs) sejak {preview.start_label} untuk {formatInt(preview.other_inputs.tools)}{' '}
                    tool yang sama. Input itu <b>tidak ikut diganti</b> — cek di menu Life Time Tool agar tidak terhitung
                    dobel.
                </Notice>
            )}
            {!hasErrors && preview.summary.held_rows > 0 && (
                <Notice tone="amber">
                    Baris kuning ditahan: jamnya sudah tercakup count di laporan kerusakan Ganti Baru. Tidak dimasukkan,
                    kecuali Anda centang "Tetap masukkan".
                </Notice>
            )}
            <p className="border-b border-slate-200 px-4 py-2 text-xs text-slate-500">
                {formatInt(preview.summary.tools)} tool terdampak · {formatInt(preview.summary.readings)} angka per jam dibaca ·{' '}
                {formatInt(preview.summary.blank_machine_rows)} baris tanpa Machine dilewati.
            </p>
            {(preview.summary.inactive_tools > 0 || preview.summary.inactive_rows > 0) && (
                <p className="border-b border-slate-200 bg-slate-50 px-4 py-2 text-xs text-slate-600">
                    Dilewati karena <b>life belum aktif</b>: {formatInt(preview.summary.inactive_tools)} tool
                    {preview.summary.inactive_rows > 0 && ` · ${formatInt(preview.summary.inactive_rows)} baris tanpa tool aktif`}.
                    Angka mesinnya tetap disimpan 3 bulan, jadi pemakaian masuk otomatis saat life tool diaktifkan.
                </p>
            )}
            {preview.summary.before_start_rows > 0 && (
                <p className="border-b border-slate-200 px-4 py-2 text-xs text-slate-500">
                    Tidak dihitung: {formatInt(preview.summary.before_start_rows)} angka sebelum {preview.start_label} (yang
                    terakhir dipakai sebagai patokan cycle yang masih berjalan).
                </p>
            )}

            <div className="max-h-[480px] overflow-auto">
                <table className="w-full min-w-[960px] text-sm">
                    <thead className="sticky top-0 bg-slate-800 text-[11px] font-bold tracking-wide text-white uppercase">
                        <tr>
                            <th className="px-3 py-2 text-left">No.</th>
                            <th className="px-3 py-2 text-left">Mesin / Part No.</th>
                            <th className="px-3 py-2 text-left">Tanggal / Jam</th>
                            <th className="px-3 py-2 text-right">Q'ty (pcs)</th>
                            <th className="px-3 py-2 text-left">Operator</th>
                            <th className="px-3 py-2 text-left">Status</th>
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-100">
                        {rows.length === 0 && (
                            <tr>
                                <td colSpan={6} className="px-3 py-8 text-center text-slate-500">
                                    Tidak ada baris.
                                </td>
                            </tr>
                        )}
                        {rows.map((row) => {
                            const held = heldCount(row);

                            return (
                                <tr key={row.row} className={cn(held > 0 && 'bg-amber-50/60')}>
                                    <td className="px-3 py-2 text-slate-500 tabular-nums">{row.row}</td>
                                    <td className="px-3 py-2">
                                        <p className="font-bold">{row.machine_name}</p>
                                        <p className="font-mono text-xs text-slate-500">
                                            {row.part_no} · {formatInt(row.recorded_tools)} dari {formatInt(row.tools_count)} tool
                                            dicatat
                                        </p>
                                    </td>
                                    <td className="px-3 py-2 whitespace-nowrap">
                                        <p>{row.date_display}</p>
                                        <p className="text-xs text-slate-500 tabular-nums">{row.time_display}</p>
                                    </td>
                                    <td className="px-3 py-2 text-right font-bold whitespace-nowrap tabular-nums">
                                        {formatInt(row.qty)}
                                    </td>
                                    <td className="px-3 py-2 font-semibold">{row.pic_name ?? '—'}</td>
                                    <td className="px-3 py-2 text-xs">
                                        <RowStatus row={row} />
                                        {held > 0 && (
                                            <div className="mt-1 space-y-1">
                                                <p className="font-semibold text-amber-800">
                                                    {held} dari {row.tools_count} tool ditahan — sudah tercakup count laporan Ganti Baru (
                                                    {[...new Set(Object.values(row.held_tools).map((item) => item.until))].join(', ')})
                                                </p>
                                                <label className="flex items-center gap-1.5 font-semibold text-slate-700">
                                                    <input
                                                        type="checkbox"
                                                        checked={included.has(row.row)}
                                                        onChange={() => toggle(row.row)}
                                                        disabled={hasErrors}
                                                        className="size-3.5"
                                                    />
                                                    Tetap masukkan
                                                </label>
                                            </div>
                                        )}
                                        {row.partial_tools > 0 && (
                                            <p className="mt-1 text-slate-500">
                                                {formatInt(row.partial_tools)} tool hanya dihitung sejak life-nya aktif di tengah baris ini.
                                            </p>
                                        )}
                                        {row.locked_tools > 0 && (
                                            <p className="mt-1 text-slate-500">
                                                {formatInt(row.locked_tools)} tool memakai angka koreksi admin.
                                            </p>
                                        )}
                                    </td>
                                </tr>
                            );
                        })}
                    </tbody>
                </table>
            </div>

            {preview.skipped.length > 0 && (
                <details className="border-t border-slate-200 p-4">
                    <summary className="cursor-pointer text-xs font-bold tracking-wide text-slate-500 uppercase">
                        Dilewati — tidak ada di master ({formatInt(preview.summary.skipped_rows)} baris)
                    </summary>
                    <div className="mt-2 overflow-auto rounded-md border border-slate-200">
                        <table className="w-full min-w-[640px] text-sm">
                            <thead className="bg-slate-50 text-[11px] font-bold text-slate-600 uppercase">
                                <tr>
                                    <th className="px-3 py-2 text-left">Machine Name</th>
                                    <th className="px-3 py-2 text-left">Part No.</th>
                                    <th className="px-3 py-2 text-left">Alasan</th>
                                    <th className="px-3 py-2 text-right">Baris</th>
                                    <th className="px-3 py-2 text-right">Total pcs</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100">
                                {preview.skipped.map((item) => (
                                    <tr key={`${item.machine_name}|${item.part_no}`}>
                                        <td className="px-3 py-2 font-semibold">{item.machine_name}</td>
                                        <td className="px-3 py-2 font-mono text-xs">{item.part_no}</td>
                                        <td className="px-3 py-2 text-xs text-slate-600">{item.reason}</td>
                                        <td className="px-3 py-2 text-right tabular-nums">{formatInt(item.rows)}</td>
                                        <td className="px-3 py-2 text-right tabular-nums">{formatInt(item.qty)}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </details>
            )}

            {toolImpact.length > 0 && (
                <div className="border-t border-slate-200 p-4">
                    <p className="mb-2 text-xs font-bold tracking-wide text-slate-500 uppercase">
                        Dampak ke Life Time ({formatInt(toolImpact.length)} tool)
                    </p>
                    {overLimit > 0 && (
                        <p className="mb-2 flex items-center gap-2 rounded-md bg-red-50 px-3 py-2 text-xs font-semibold text-red-800">
                            <TriangleAlert className="size-4 shrink-0" />
                            {overLimit} tool akan melewati 100% life time. Biasanya ada Ganti Tool yang belum diinput —
                            input dulu di aplikasi (detail tool → Ganti Tool), lalu upload ulang file yang sama.
                        </p>
                    )}
                    <div className="max-h-64 overflow-auto rounded-md border border-slate-200">
                        <table className="w-full min-w-[640px] text-sm">
                            <thead className="sticky top-0 bg-slate-50 text-[11px] font-bold text-slate-600 uppercase">
                                <tr>
                                    <th className="px-3 py-2 text-left">Tools Name YES</th>
                                    <th className="px-3 py-2 text-right">Life Time</th>
                                    <th className="px-3 py-2 text-right">Sekarang</th>
                                    <th className="px-3 py-2 text-right">Setelah import</th>
                                    <th className="px-3 py-2 text-left">Status Life</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100">
                                {toolImpact.map((tool) => (
                                    <tr key={tool.tool_id}>
                                        <td className="px-3 py-2">
                                            <p className="font-mono text-[13px] font-bold">{tool.tools_name_yes}</p>
                                            <p className="text-xs text-slate-500">
                                                {tool.tools_name} · {tool.machine_name}
                                                {tool.cycle_start_display && ` · dilacak sejak ${tool.cycle_start_display}`}
                                            </p>
                                        </td>
                                        <td className="px-3 py-2 text-right tabular-nums">{formatInt(tool.life_time)}</td>
                                        <td className={cn('px-3 py-2 text-right tabular-nums', toneOf(tool.before.level).text)}>
                                            {tool.before.percent}%
                                        </td>
                                        <td
                                            className={cn(
                                                'px-3 py-2 text-right font-bold tabular-nums',
                                                toneOf(tool.after.level).text,
                                            )}
                                        >
                                            {tool.after.percent}%
                                            <span className="block text-[11px] font-normal text-slate-500">
                                                {formatInt(tool.after.used)} pcs
                                            </span>
                                        </td>
                                        <td className="px-3 py-2 text-xs font-bold">
                                            {tool.before.status !== tool.after.status ? (
                                                <span className="text-red-700">
                                                    {tool.before.status} → {tool.after.status}
                                                </span>
                                            ) : (
                                                <span className={toneOf(tool.after.level).text}>{tool.after.status}</span>
                                            )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </div>
            )}

            <div className="flex flex-wrap items-center justify-end gap-2 border-t border-slate-200 bg-slate-50 p-4">
                {applyErrors.length > 0 && (
                    <ul className="mr-auto text-xs font-semibold text-red-600">
                        {applyErrors.slice(0, 3).map((message) => (
                            <li key={message}>{message}</li>
                        ))}
                    </ul>
                )}
                <Button variant="ghost" onClick={onClose}>
                    Batal
                </Button>
                <Button
                    variant="success"
                    onClick={apply}
                    loading={form.processing}
                    disabled={hasErrors || !preview.token}
                >
                    <Gauge className="size-4" />{' '}
                    {entries > 0 ? `Terapkan ${formatInt(entries)} Baris Pemakaian` : 'Simpan Angka Mesin'}
                </Button>
            </div>
        </Card>
    );
}

function RowStatus({ row }) {
    if (row.status === 'inactive') {
        return <span className="font-semibold text-slate-500">Dilewati — life tool belum aktif</span>;
    }

    if (row.status === 'held') {
        return null;
    }

    if (row.status === 'locked') {
        return <span className="font-semibold text-amber-800">Dikoreksi admin — tidak ditimpa</span>;
    }

    if (row.status === 'same') {
        return <span className="font-semibold text-slate-500">Update (sama) — dilewati</span>;
    }

    if (row.status === 'changed') {
        return (
            <span className="font-semibold text-blue-700">
                Update (berubah: {row.old_qty !== null ? formatInt(row.old_qty) : '—'} → {formatInt(row.qty)})
            </span>
        );
    }

    return (
        <span className="inline-flex items-center gap-1 font-semibold text-emerald-700">
            <CircleCheck className="size-3.5" /> Baru
        </span>
    );
}

const NOTICE_TONES = {
    red: 'border-red-200 bg-red-50 text-red-800 font-semibold text-sm',
    amber: 'border-amber-200 bg-amber-50 text-amber-900 text-xs',
    blue: 'border-blue-200 bg-blue-50 text-blue-900 text-xs',
};

function Notice({ tone, children }) {
    return (
        <p className={cn('flex items-center gap-2 border-b px-4 py-2', NOTICE_TONES[tone])}>
            <TriangleAlert className="size-4 shrink-0" />
            <span>{children}</span>
        </p>
    );
}
