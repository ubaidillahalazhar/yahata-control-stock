import { Link, router } from '@inertiajs/react';
import { ChevronLeft, ChevronRight, ChevronsUpDown } from 'lucide-react';
import { useEffect, useMemo, useRef, useState } from 'react';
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
                    <PageCombobox current={meta.current_page} last={meta.last_page} />
                    <PageLink href={links?.next}>
                        Berikutnya <ChevronRight className="size-4" />
                    </PageLink>
                </div>
            )}
        </div>
    );
}

const MAX_RESULTS = 60;

/**
 * Pilih halaman seperti kolom Tool: ketik nomor halaman (daftar menyaring) atau pilih dari daftar.
 * Enter = buka halaman yang disorot / nomor yang diketik.
 */
function PageCombobox({ current, last }) {
    const [query, setQuery] = useState('');
    const [open, setOpen] = useState(false);
    const [highlight, setHighlight] = useState(0);
    const containerRef = useRef(null);
    const inputRef = useRef(null);
    const listRef = useRef(null);

    const results = useMemo(() => {
        const digits = query.replace(/\D/g, '');
        const pages = Array.from({ length: last }, (_, index) => index + 1);
        const matches = digits ? pages.filter((page) => String(page).includes(digits)) : pages;

        // Yang diawali angka ketikan lebih dulu (ketik "1" → 1, 10, 11, … lalu 21, 31).
        return digits
            ? [...matches.filter((page) => String(page).startsWith(digits)), ...matches.filter((page) => !String(page).startsWith(digits))].slice(0, MAX_RESULTS)
            : matches;
    }, [query, last]);

    useEffect(() => {
        // Tanpa ketikan → sorot halaman sekarang.
        setHighlight(query ? 0 : Math.max(results.indexOf(current), 0));
    }, [query, results, current]);

    useEffect(() => {
        if (open) {
            listRef.current?.querySelector('[data-active="true"]')?.scrollIntoView({ block: 'nearest' });
        }
    }, [open, highlight]);

    useEffect(() => {
        const onPointerDown = (event) => {
            if (containerRef.current && !containerRef.current.contains(event.target)) {
                setOpen(false);
                setQuery('');
            }
        };

        document.addEventListener('mousedown', onPointerDown);

        return () => document.removeEventListener('mousedown', onPointerDown);
    }, []);

    const choose = (page) => {
        setOpen(false);
        setQuery('');
        inputRef.current?.blur();

        if (page && page !== current) {
            goToPage(page);
        }
    };

    const onKeyDown = (event) => {
        if (event.key === 'ArrowDown') {
            event.preventDefault();
            setOpen(true);
            setHighlight((index) => Math.min(index + 1, results.length - 1));
        } else if (event.key === 'ArrowUp') {
            event.preventDefault();
            setHighlight((index) => Math.max(index - 1, 0));
        } else if (event.key === 'Enter') {
            event.preventDefault();
            // Ketik "15" → 15 ada di urutan teratas & tersorot.
            choose(results[highlight]);
        } else if (event.key === 'Escape') {
            setOpen(false);
            setQuery('');
        }
    };

    return (
        <div ref={containerRef} className="relative flex items-center gap-1.5 px-1 text-slate-600">
            <div className="relative">
                <input
                    ref={inputRef}
                    type="text"
                    inputMode="numeric"
                    value={open ? query : String(current)}
                    placeholder={String(current)}
                    onChange={(event) => {
                        setQuery(event.target.value.replace(/\D/g, ''));
                        setOpen(true);
                    }}
                    onFocus={() => {
                        setQuery('');
                        setOpen(true);
                    }}
                    onKeyDown={onKeyDown}
                    autoComplete="off"
                    aria-label="Pilih halaman"
                    title="Ketik nomor halaman atau pilih dari daftar"
                    className="block h-8 w-20 rounded-md border border-slate-300 bg-white pr-7 pl-2.5 font-semibold text-slate-800 tabular-nums placeholder:text-slate-400 focus:border-blue-500 focus:ring-2 focus:ring-blue-500/30 focus:outline-none"
                />
                <ChevronsUpDown
                    className="pointer-events-none absolute top-1/2 right-2 size-3.5 -translate-y-1/2 text-slate-400"
                    aria-hidden="true"
                />
                {open && (
                    <ul
                        ref={listRef}
                        className="absolute right-0 bottom-full z-40 mb-1 max-h-60 w-28 overflow-y-auto rounded-md border border-slate-200 bg-white py-1 shadow-xl"
                    >
                        {results.length === 0 && (
                            <li className="px-3 py-2 text-center text-xs text-slate-500">Halaman tidak ada</li>
                        )}
                        {results.map((page, index) => (
                            <li key={page}>
                                <button
                                    type="button"
                                    data-active={index === highlight}
                                    onMouseDown={(event) => event.preventDefault()}
                                    onMouseEnter={() => setHighlight(index)}
                                    onClick={() => choose(page)}
                                    className={cn(
                                        'flex w-full items-center justify-between px-3 py-1.5 text-left text-sm tabular-nums',
                                        index === highlight ? 'bg-blue-50' : 'hover:bg-slate-50',
                                        page === current && 'border-l-4 border-blue-600 font-bold',
                                    )}
                                >
                                    {page}
                                    <span className="text-[11px] text-slate-400">/ {last}</span>
                                </button>
                            </li>
                        ))}
                        {results.length === MAX_RESULTS && (
                            <li className="px-3 py-1.5 text-center text-[11px] text-slate-400">Ketik lebih spesifik…</li>
                        )}
                    </ul>
                )}
            </div>
            <span className="tabular-nums">/ {last}</span>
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
