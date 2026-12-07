import { usePage } from '@inertiajs/react';

/**
 * Sedang tampil di dalam Superapps/YOS (iframe)?
 * Dua syarat: server mencatat login lewat /sso?embed=1, DAN halaman benar-benar di dalam iframe.
 * Jadi membuka sistem ini langsung di tab biasa selalu memakai tampilan normal.
 */
export function useEmbedded() {
    const { props } = usePage();

    return Boolean(props.embed) && typeof window !== 'undefined' && window.self !== window.top;
}
