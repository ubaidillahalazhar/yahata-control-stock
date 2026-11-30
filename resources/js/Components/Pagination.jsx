import { Link, router } from '@inertiajs/react';
import { ChevronLeft, ChevronRight } from 'lucide-react';
import { formatInt } from '@/lib/format';
import { cn } from '@/Components/ui';

/**
 * Pagination untuk response Laravel API Resource ({ data, links, meta }).
 * Selain Sebelumnya / Berikutnya, halaman bisa dipilih langsung (mis. langsung ke 15 / 21).
 */
export default function Pagination({ meta, links }) {
    if (!meta || meta.total === 0) {
        return null;
    }

    return (
        <div className="flex flex-wrap items-center justify-between gap-3 border-t border-slate-200 px-4 py-3 text-sm print:hidden">
            <p className="text-slate-600">
                Menampilkan <b className="tabular-nums">{formatInt(meta.from)}</b>–
                <b className="tabular-nums">{formatInt(meta.to)}</b> dari{' '}
                <b className="tabular-nums">{formatInt(meta.total)}</b> data
            </p>
            {meta.last_page > 1 && (
                <div className="flex items-center gap-2">
                    <PageLink href={links?.prev}>
                        <ChevronLeft className="size-4" /> Sebelumnya
                    </PageLink>
                    <label className="flex items-center gap-1.5 px-1 text-slate-600">
                        <span className="sr-only">Pilih halaman</span>
                        <select
                            value={meta.current_page}
                            onChange={(event) => goToPage(event.target.value)}
                            className="h-8 rounded-md border border-slate-300 bg-white pr-7 pl-2 font-semibold text-slate-800 tabular-nums focus:border-blue-500 focus:ring-2 focus:ring-blue-500/30 focus:outline-none"
                            title="Pilih halaman"
                        >
                            {Array.from({ length: meta.last_page }, (_, index) => index + 1).map((page) => (
                                <option key={page} value={page}>
                                    {page}
                                </option>
                            ))}
                        </select>
                        <span className="tabular-nums">/ {meta.last_page}</span>
                    </label>
                    <PageLink href={links?.next}>
                        Berikutnya <ChevronRight className="size-4" />
                    </PageLink>
                </div>
            )}
        </div>
    );
}

/** Buka halaman tertentu dengan filter (query string) yang sedang aktif. */
function goToPage(page) {
    const url = new URL(window.location.href);
    url.searchParams.set('page', String(page));
    router.get(url.pathname + url.search, {}, { preserveScroll: true, preserveState: true });
}

function PageLink({ href, children }) {
    const className =
        'inline-flex h-8 items-center gap-1 rounded-md border border-slate-300 bg-white px-3 font-semibold';

    if (!href) {
        return <span className={cn(className, 'cursor-not-allowed text-slate-400')}>{children}</span>;
    }

    return (
        <Link href={href} preserveScroll preserveState className={cn(className, 'text-slate-700 hover:bg-slate-50')}>
            {children}
        </Link>
    );
}
