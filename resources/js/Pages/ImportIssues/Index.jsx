import { Link } from '@inertiajs/react';
import { CircleCheck, FileSpreadsheet, FileWarning, Search } from 'lucide-react';
import { useDeferredValue, useMemo, useState } from 'react';
import { Button, Card, CardHeader, EmptyState, Input } from '@/Components/ui';
import AppLayout from '@/Layouts/AppLayout';
import { formatInt } from '@/lib/format';

export default function Index({ issues, referenceNo, importedAt }) {
    const [query, setQuery] = useState('');
    const deferredQuery = useDeferredValue(query);

    const visible = useMemo(() => {
        const tokens = deferredQuery.trim().toLowerCase().split(/\s+/).filter(Boolean);

        if (tokens.length === 0) return issues;

        return issues.filter((issue) => {
            const haystack = [
                issue.excel_row,
                issue.no,
                issue.tools_name_yes,
                issue.machine_name,
                issue.part_no,
                ...issue.problems.flatMap((problem) => [problem.label, problem.reason]),
            ]
                .filter(Boolean)
                .join(' ')
                .toLowerCase();

            return tokens.every((token) => haystack.includes(token));
        });
    }, [issues, deferredQuery]);

    return (
        <AppLayout
            title="Excel Belum Lengkap"
            subtitle={
                referenceNo
                    ? `Hasil import terakhir ${referenceNo} · ${importedAt} — perbaiki di Excel lalu upload ulang`
                    : 'Baris Excel master yang datanya belum lengkap akan tampil di sini setelah import'
            }
            actions={
                <Button as={Link} href="/sync" size="sm">
                    <FileSpreadsheet className="size-4" /> Upload Ulang Excel
                </Button>
            }
        >
            <Card>
                {issues.length === 0 ? (
                    <EmptyState
                        icon={CircleCheck}
                        title="Semua data Excel lengkap"
                        description="Tidak ada baris yang ditahan pada import terakhir."
                    />
                ) : (
                    <>
                        <CardHeader icon={FileWarning} title={`${formatInt(issues.length)} baris belum lengkap`} />

                        <div className="relative border-b border-slate-200 p-4">
                            <Search className="pointer-events-none absolute top-1/2 left-7 size-4 -translate-y-1/2 text-slate-400" />
                            <Input
                                type="search"
                                value={query}
                                onChange={(event) => setQuery(event.target.value)}
                                placeholder="Cari Tools Name YES, machine, part no, atau data yang belum lengkap…"
                                aria-label="Cari baris belum lengkap"
                                className="pl-9"
                            />
                        </div>

                        {visible.length === 0 ? (
                            <EmptyState icon={Search} title="Tidak ada baris yang cocok" />
                        ) : (
                            <div className="max-h-[68vh] overflow-auto">
                                <table className="w-full min-w-[760px] border-collapse text-sm">
                                    <thead className="sticky top-0 z-10 bg-slate-800 text-[11px] font-bold tracking-wide text-white uppercase">
                                        <tr>
                                            <th className="px-3 py-2.5 text-left whitespace-nowrap" title="Nomor baris di Excel">
                                                Baris Excel
                                            </th>
                                            <th className="px-3 py-2.5 text-left" title="Kolom No. di tabel">
                                                No.
                                            </th>
                                            <th className="px-3 py-2.5 text-left">Tools Name YES</th>
                                            <th className="px-3 py-2.5 text-left">Machine</th>
                                            <th className="px-3 py-2.5 text-left">Part No</th>
                                            <th className="px-3 py-2.5 text-left">Data Belum Lengkap</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {visible.map((issue) => (
                                            <tr key={issue.id} className="border-b border-slate-100 align-top hover:bg-blue-50/50">
                                                <td className="px-3 py-2 font-mono text-xs font-bold text-slate-500">
                                                    {issue.excel_row}
                                                </td>
                                                <td className="px-3 py-2 font-mono text-xs text-slate-700">{issue.no ?? '—'}</td>
                                                <td className="px-3 py-2 font-mono text-[13px] font-bold text-slate-900">
                                                    {issue.tools_name_yes ?? '—'}
                                                </td>
                                                <td className="px-3 py-2 whitespace-nowrap">{issue.machine_name ?? '—'}</td>
                                                <td className="px-3 py-2 font-mono text-xs">{issue.part_no ?? '—'}</td>
                                                <td className="px-3 py-2 text-red-700">
                                                    {issue.problems.map((problem) => (
                                                        <p key={problem.field}>
                                                            <b>{problem.label}</b> {problem.reason}
                                                        </p>
                                                    ))}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        )}
                    </>
                )}
            </Card>
        </AppLayout>
    );
}
