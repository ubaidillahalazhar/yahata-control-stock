import { Head, router } from '@inertiajs/react';
import { Loader2 } from 'lucide-react';
import { useEffect } from 'react';

// Tiket dibaca SEKALI saat modul halaman dimuat, lalu langsung dihapus dari alamat
// (tidak tersisa di riwayat browser). Sengaja di luar komponen & dijaga `sent`:
// tiket hanya sekali pakai, jadi tidak boleh terkirim dua kali.
const tiket =
    typeof window !== 'undefined' && window.location.pathname === '/sso'
        ? decodeURIComponent(window.location.hash.match(/tiket=([^&]+)/)?.[1] ?? '')
        : '';

// /sso?embed=1 → dibuka di dalam Superapps/YOS (iframe): ikut dikirim agar tampil tanpa sidebar.
const embed = typeof window !== 'undefined' && new URLSearchParams(window.location.search).get('embed') === '1';

if (typeof window !== 'undefined' && window.location.hash) {
    window.history.replaceState(window.history.state, '', window.location.pathname);
}

let sent = false;

export default function Sso() {
    useEffect(() => {
        if (sent) {
            return;
        }

        sent = true;
        router.post('/sso', { tiket, embed }, { replace: true });
    }, []);

    return (
        <div className="flex min-h-screen flex-col items-center justify-center gap-3 bg-slate-900 px-4 text-center">
            <Head title="Masuk dari Superapps" />
            <Loader2 className="size-8 animate-spin text-blue-400" aria-hidden="true" />
            <p className="text-sm font-semibold text-white">Memproses masuk dari Superapps…</p>
            <p className="text-xs text-slate-400">Jangan tutup halaman ini.</p>
        </div>
    );
}
