import { router, usePage } from '@inertiajs/react';
import { useEffect } from 'react';

/**
 * Sedang tampil di dalam Superapps/YOS (iframe)?
 * Dua syarat: server mencatat login lewat /sso?embed=1, DAN halaman benar-benar di dalam iframe.
 * Jadi membuka sistem ini langsung di tab biasa selalu memakai tampilan normal.
 */
export function useEmbedded() {
    const { props } = usePage();

    return Boolean(props.embed) && typeof window !== 'undefined' && window.self !== window.top;
}

/**
 * Di dalam YOS, "jendela" hanya menampilkan halaman yang sedang dibuka.
 * Begitu user membuka halaman LAIN (kartu, detail, transaksi, dst.), seluruh tab
 * pindah ke Control Stock (tampilan penuh dengan sidebar) di halaman yang diklik.
 * Filter/sort/paginasi di halaman yang sama dan aksi POST (modal) tetap di dalam jendela.
 */
export function useEmbedBreakout(embedded) {
    useEffect(() => {
        if (!embedded) {
            return undefined;
        }

        return router.on('before', (event) => {
            const visit = event.detail.visit;

            if (visit.prefetch || visit.method !== 'get' || visit.url.pathname === window.location.pathname) {
                return;
            }

            event.preventDefault();
            window.top.location.href = visit.url.href;
        });
    }, [embedded]);
}
