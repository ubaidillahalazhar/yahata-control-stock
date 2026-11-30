import { router } from '@inertiajs/react';
import { Pencil, Plus, RotateCcw, Trash2 } from 'lucide-react';
import { useState } from 'react';
import LifeBar from '@/Components/LifeBar';
import StatusBadge from '@/Components/StatusBadge';
import { Button, Input } from '@/Components/ui';
import { formatInt } from '@/lib/format';
import { lifeSummary } from '@/lib/life';

/**
 * Station tempat tool dipasang (multi-station): life, siklus & aktivasi per station.
 * Status baris master = station terburuk. Admin bisa menambah / mengubah nama / menghapus station
 * dan mengaktifkan / memulai siklus baru per station.
 */
export default function StationPanel({ toolId, stations, lifeTime, isAdmin, onReset }) {
    const [adding, setAdding] = useState(false);
    const [code, setCode] = useState('');
    const [editing, setEditing] = useState(null);
    const [busy, setBusy] = useState(false);
    const multi = stations.length > 1;

    if (!multi && !isAdmin) {
        return null;
    }

    const done = {
        preserveScroll: true,
        onStart: () => setBusy(true),
        onFinish: () => setBusy(false),
    };

    return (
        <div className="border-t border-slate-200 px-5 py-4 text-sm">
            <div className="mb-2 flex items-center justify-between gap-2">
                <p className="text-[11px] font-bold tracking-wide text-slate-500 uppercase">
                    Station ({formatInt(stations.length)})
                    {multi && <span className="ml-1 font-normal normal-case">· status tool = station terburuk</span>}
                </p>
                {isAdmin && !adding && (
                    <Button variant="ghost" size="xs" onClick={() => setAdding(true)}>
                        <Plus className="size-3.5" /> Tambah
                    </Button>
                )}
            </div>

            <ul className="divide-y divide-slate-100 rounded-md border border-slate-200">
                {stations.map((station) => {
                    const life = lifeSummary(lifeTime, station.life_used, station.life_tracked);

                    return (
                        <li key={station.id} className="space-y-1.5 px-3 py-2">
                            <div className="flex items-center justify-between gap-2">
                                {editing?.id === station.id ? (
                                    <form
                                        className="flex flex-1 items-center gap-1.5"
                                        onSubmit={(event) => {
                                            event.preventDefault();
                                            router.patch(`/stations/${station.id}`, { code: editing.code }, {
                                                ...done,
                                                onSuccess: () => setEditing(null),
                                            });
                                        }}
                                    >
                                        <Input
                                            value={editing.code}
                                            onChange={(event) => setEditing({ ...editing, code: event.target.value })}
                                            className="h-8 w-24 font-bold"
                                            autoFocus
                                        />
                                        <Button type="submit" size="xs" loading={busy}>
                                            Simpan
                                        </Button>
                                        <Button type="button" variant="ghost" size="xs" onClick={() => setEditing(null)}>
                                            Batal
                                        </Button>
                                    </form>
                                ) : (
                                    <p className="flex items-center gap-2">
                                        <span className="text-base font-bold">{station.code}</span>
                                        <StatusBadge status={life.status} />
                                    </p>
                                )}
                                {isAdmin && editing?.id !== station.id && (
                                    <div className="flex shrink-0 items-center gap-1">
                                        <Button
                                            variant="ghost"
                                            size="xs"
                                            onClick={() => onReset(station)}
                                            title={station.life_tracked ? 'Mulai siklus baru station ini' : 'Aktifkan life station ini'}
                                        >
                                            <RotateCcw className="size-3.5" /> {station.life_tracked ? 'Siklus Baru' : 'Aktifkan'}
                                        </Button>
                                        <Button
                                            variant="ghost"
                                            size="xs"
                                            onClick={() => setEditing({ id: station.id, code: station.code })}
                                            title="Ubah nama station"
                                        >
                                            <Pencil className="size-3.5" />
                                        </Button>
                                        {multi && (
                                            <Button
                                                variant="ghost"
                                                size="xs"
                                                disabled={station.has_history}
                                                title={
                                                    station.has_history
                                                        ? 'Sudah punya riwayat life — tidak bisa dihapus (ubah namanya bila salah)'
                                                        : 'Hapus station'
                                                }
                                                onClick={() =>
                                                    window.confirm(`Hapus station ${station.code}?`) &&
                                                    router.delete(`/stations/${station.id}`, done)
                                                }
                                            >
                                                <Trash2 className="size-3.5" />
                                            </Button>
                                        )}
                                    </div>
                                )}
                            </div>
                            {station.life_tracked ? (
                                <>
                                    <LifeBar life={life} lifeTime={lifeTime} />
                                    <p className="text-[11px] text-slate-500">
                                        Siklus ke-{formatInt(station.cycle_no)} · sejak {station.life_started_display} · sisa{' '}
                                        {formatInt(life.remaining)} pcs
                                    </p>
                                </>
                            ) : (
                                <p className="text-[11px] text-slate-500">
                                    Belum dilacak — aktif saat station ini diganti lewat form kerusakan.
                                </p>
                            )}
                        </li>
                    );
                })}
            </ul>

            {isAdmin && adding && (
                <form
                    className="mt-2 flex items-center gap-1.5"
                    onSubmit={(event) => {
                        event.preventDefault();
                        router.post(`/tools/${toolId}/stations`, { code }, {
                            ...done,
                            onSuccess: () => {
                                setAdding(false);
                                setCode('');
                            },
                        });
                    }}
                >
                    <Input
                        value={code}
                        onChange={(event) => setCode(event.target.value)}
                        placeholder="mis. 7#"
                        className="h-8 w-28 font-bold"
                        autoFocus
                    />
                    <Button type="submit" size="xs" loading={busy} disabled={code.trim() === ''}>
                        Tambah station
                    </Button>
                    <Button
                        type="button"
                        variant="ghost"
                        size="xs"
                        onClick={() => {
                            setAdding(false);
                            setCode('');
                        }}
                    >
                        Batal
                    </Button>
                </form>
            )}
            {isAdmin && (
                <p className="mt-2 text-[11px] text-slate-400">
                    Station otomatis dari kolom Step. Setelah diubah di sini, import master tidak menimpanya lagi.
                </p>
            )}
        </div>
    );
}
