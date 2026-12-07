import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    ClipboardList,
    FileSpreadsheet,
    FileWarning,
    Gauge,
    History,
    KeyRound,
    LayoutDashboard,
    LogOut,
    Menu,
    PackagePlus,
    QrCode,
    ReceiptText,
    ScanLine,
    UserCog,
    X,
} from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { NotificationBell, NotificationToasts, openNotification } from '@/Components/AdminNotifications';
import { useEmbedded } from '@/lib/embed';
import FlashMessages from '@/Components/FlashMessages';
import { cn } from '@/Components/ui';
import logoYahata from '@/assets/logo-yahata.jpeg';
import { useAdminFeed } from '@/lib/adminFeed';

const NAV_SECTIONS = [
    {
        title: 'Monitoring',
        items: [
            {
                href: '/',
                label: 'Dashboard Stok',
                icon: LayoutDashboard,
                adminOnly: true,
                isActive: (path) => path === '/' || path.startsWith('/tools'),
            },
            {
                href: '/audit-log',
                label: 'Audit Log Stok',
                icon: History,
                adminOnly: true,
                isActive: (path) => path.startsWith('/audit-log'),
            },
        ],
    },
    {
        title: 'Transaksi',
        items: [
            {
                href: '/transactions/in',
                label: 'Transaksi IN',
                icon: PackagePlus,
                adminOnly: true,
                isActive: (path) => path === '/transactions/in',
            },
            {
                href: '/transactions/in/history',
                label: 'Riwayat Transaksi IN',
                icon: ReceiptText,
                adminOnly: true,
                isActive: (path) => path.startsWith('/transactions/in/history'),
            },
            {
                href: '/damage-reports/create',
                label: 'Form Kerusakan (QR)',
                icon: ScanLine,
                isActive: (path) => path === '/damage-reports/create',
            },
            {
                href: '/damage-reports',
                label: 'Riwayat Kerusakan',
                icon: ClipboardList,
                isActive: (path) => path.startsWith('/damage-reports') && path !== '/damage-reports/create',
            },
            {
                href: '/tool-usages',
                label: 'Riwayat Pemakaian Life Time (Day)',
                icon: Gauge,
                adminOnly: true,
                isActive: (path) => path.startsWith('/tool-usages'),
            },
        ],
    },
    {
        title: 'Master Data',
        items: [
            {
                href: '/sync',
                label: 'Sinkronisasi Excel',
                icon: FileSpreadsheet,
                adminOnly: true,
                isActive: (path) => path.startsWith('/sync'),
            },
            {
                href: '/import-issues',
                label: 'Excel Belum Lengkap',
                icon: FileWarning,
                adminOnly: true,
                isActive: (path) => path.startsWith('/import-issues'),
            },
            {
                href: '/qr-labels',
                label: 'Label QR Code',
                icon: QrCode,
                adminOnly: true,
                isActive: (path) => path.startsWith('/qr-labels'),
            },
        ],
    },
    {
        title: 'Pengaturan',
        adminOnly: true,
        items: [
            {
                href: '/accounts',
                label: 'Pengaturan Akun',
                icon: UserCog,
                adminOnly: true,
                badgeKey: 'pending_accounts',
                isActive: (path) => path.startsWith('/accounts'),
            },
        ],
    },
];

export default function AppLayout({ title, subtitle, actions, children }) {
    const { url, props } = usePage();
    const path = url.split('?')[0];
    const [sidebarOpen, setSidebarOpen] = useState(false);

    // Di dalam Superapps/YOS: sidebar diganti baris menu ringkas; logo, akun & tombol keluar milik YOS.
    const embedded = useEmbedded();
    const company = props.app?.company ?? 'PT. Yahata Fastener Indonesia';
    const department = props.app?.department ?? 'Production Department';
    const authUser = props.auth?.user ?? null;
    const isAdmin = authUser?.role === 'admin' || Boolean(authUser?.is_admin);
    const { feed, toasts, dismissToast, markRead, markAllRead } = useAdminFeed(
        isAdmin,
        props.auth?.pending_accounts ?? 0,
    );
    const openItem = (item) => openNotification(item, markRead);
    const bell = (dark) =>
        isAdmin && <NotificationBell feed={feed} onOpenItem={openItem} onReadAll={markAllRead} dark={dark} />;

    const visibleSections = NAV_SECTIONS.filter((section) => !section.adminOnly || isAdmin)
        .map((section) => ({
            ...section,
            items: section.items.filter((item) => !item.adminOnly || isAdmin),
        }))
        .filter((section) => section.items.length > 0);

    const handleLogout = () => {
        router.post('/logout');
    };

    useEffect(() => setSidebarOpen(false), [url]);

    // Kunci scroll halaman belakang saat drawer sidebar terbuka di HP
    useEffect(() => {
        if (!sidebarOpen) return;
        const previousOverflow = document.body.style.overflow;
        document.body.style.overflow = 'hidden';
        return () => {
            document.body.style.overflow = previousOverflow;
        };
    }, [sidebarOpen]);

    // Sedang di halaman Akun dan jumlah registrasi menunggu berubah → muat ulang daftar akun saja.
    const pendingCount = feed.pending_accounts;
    const lastPending = useRef(pendingCount);
    useEffect(() => {
        if (lastPending.current !== pendingCount && path.startsWith('/accounts')) {
            router.reload({ only: ['users'] });
        }
        lastPending.current = pendingCount;
    }, [pendingCount, path]);

    return (
        <div className="min-h-dvh bg-slate-100 text-slate-900 print:bg-white">
            <Head title={title} />

            {embedded && <EmbeddedNav sections={visibleSections} path={path} feed={feed} auth={props.auth} />}

            {!embedded && (
                <>
                    {/* Top bar mobile (hanya tampil di bawah breakpoint lg) */}
                    <div className="sticky top-0 z-30 flex h-14 items-center justify-between border-b border-slate-800 bg-slate-900 px-3.5 text-white shadow-sm lg:hidden print:hidden">
                        <Brand compact />
                        <div className="flex items-center gap-1.5">
                            {bell(true)}
                            <button
                                type="button"
                                onClick={() => setSidebarOpen(true)}
                                className="inline-flex min-h-11 min-w-11 items-center justify-center rounded-lg text-slate-200 transition hover:bg-slate-800 hover:text-white"
                                aria-label="Buka menu navigasi"
                            >
                                <Menu className="size-5" />
                            </button>
                        </div>
                    </div>

                    {/* Backdrop gelap saat drawer sidebar terbuka di HP/Tablet */}
                    {sidebarOpen && (
                        <div
                            className="fixed inset-0 z-40 bg-slate-950/60 backdrop-blur-[1px] lg:hidden print:hidden"
                            onClick={() => setSidebarOpen(false)}
                            aria-hidden="true"
                        />
                    )}

                    {/* Sidebar: Off-canvas drawer di HP/Tablet, statis di PC (lg:) */}
                    <aside
                        className={cn(
                            'fixed inset-y-0 left-0 z-50 flex w-64 max-w-[85vw] flex-col bg-slate-900 text-slate-300 shadow-xl transition-transform duration-200 ease-in-out lg:translate-x-0 lg:shadow-none print:hidden',
                            sidebarOpen ? 'translate-x-0' : '-translate-x-full',
                        )}
                    >
                        <div className="flex h-16 shrink-0 items-center justify-between border-b border-slate-800 px-4">
                            <Brand />
                            <button
                                type="button"
                                onClick={() => setSidebarOpen(false)}
                                className="inline-flex min-h-11 min-w-11 items-center justify-center rounded-lg text-slate-300 transition hover:bg-slate-800 hover:text-white lg:hidden"
                                aria-label="Tutup menu navigasi"
                            >
                                <X className="size-5" />
                            </button>
                        </div>

                        <nav className="flex-1 space-y-6 overflow-y-auto overscroll-contain px-3 py-5">
                            {visibleSections.map((section) => (
                                <div key={section.title}>
                                    <p className="mb-2 px-3 text-[11px] font-bold tracking-wider text-slate-500 uppercase">
                                        {section.title}
                                    </p>
                                    <ul className="space-y-1">
                                        {section.items.map(({ href, label, icon: Icon, isActive, badgeKey }) => {
                                            const active = isActive(path);
                                            // Admin: angka badge ikut diperbarui polling notifikasi.
                                            const badge = badgeKey
                                                ? Number(feed[badgeKey] ?? props.auth?.[badgeKey] ?? 0)
                                                : 0;

                                            return (
                                                <li key={href}>
                                                    <Link
                                                        href={href}
                                                        className={cn(
                                                            'flex min-h-11 items-center gap-3 rounded-lg px-3 py-2 text-sm font-semibold transition-colors lg:min-h-0',
                                                            active
                                                                ? 'bg-blue-600 text-white shadow'
                                                                : 'hover:bg-slate-800 hover:text-white',
                                                        )}
                                                    >
                                                        <Icon className="size-4.5 shrink-0" aria-hidden="true" />
                                                        <span className="flex-1 leading-snug">{label}</span>
                                                        {badge > 0 && (
                                                            <span
                                                                className="rounded-full bg-amber-500 px-1.5 py-0.5 text-[10px] leading-none font-extrabold text-slate-950"
                                                                title={`${badge} akun menunggu persetujuan`}
                                                            >
                                                                {badge}
                                                            </span>
                                                        )}
                                                    </Link>
                                                </li>
                                            );
                                        })}
                                    </ul>
                                </div>
                            ))}
                        </nav>

                        {authUser && (
                            <div className="shrink-0 border-t border-slate-800 bg-slate-950/40 px-3.5 py-3">
                                <div className="flex items-center justify-between gap-2">
                                    <div className="min-w-0">
                                        <div className="flex items-center gap-1.5">
                                            <p className="truncate text-xs font-bold text-white">{authUser.name}</p>
                                            <span
                                                className={cn(
                                                    'shrink-0 rounded px-1.5 py-0.5 text-[10px] font-extrabold uppercase',
                                                    isAdmin
                                                        ? 'bg-amber-500/20 text-amber-300'
                                                        : 'bg-blue-500/20 text-blue-300',
                                                )}
                                            >
                                                {isAdmin ? 'Admin' : 'PIC Mesin'}
                                            </span>
                                        </div>
                                        <p className="truncate text-[11px] text-slate-400">
                                            {authUser.machine_name || authUser.username || authUser.email}
                                        </p>
                                    </div>
                                    <Link
                                        href="/account/pin"
                                        title={isAdmin ? 'Ganti password' : 'Ganti PIN'}
                                        aria-label={isAdmin ? 'Ganti password' : 'Ganti PIN'}
                                        className="inline-flex min-h-10 min-w-10 shrink-0 items-center justify-center rounded-lg border border-slate-700 text-slate-300 transition hover:bg-slate-800 hover:text-white lg:min-h-0 lg:min-w-0 lg:p-1.5"
                                    >
                                        <KeyRound className="size-3.5" />
                                    </Link>
                                    <button
                                        type="button"
                                        onClick={handleLogout}
                                        title="Keluar dari akun"
                                        className="inline-flex min-h-10 shrink-0 items-center gap-1 rounded-lg border border-slate-700 px-2.5 py-1.5 text-xs font-semibold text-slate-300 transition hover:border-red-500/50 hover:bg-red-950/50 hover:text-red-300 lg:min-h-0"
                                    >
                                        <LogOut className="size-3.5" /> Keluar
                                    </button>
                                </div>
                            </div>
                        )}

                        <div className="shrink-0 border-t border-slate-800 px-5 py-3.5 text-xs text-slate-500">
                            <p className="font-semibold text-slate-400">{company}</p>
                            <p>{department} · Control Stock Tool</p>
                        </div>
                    </aside>
                </>
            )}

            {/* Area Konten Utama (min-w-0 mencegah tabel lebar merusak viewport HP) */}
            <div className={cn('min-w-0 w-full print:pl-0', !embedded && 'lg:pl-64')}>
                <header className="border-b border-slate-200 bg-white print:hidden">
                    <div className="flex flex-wrap items-center justify-between gap-3 px-3.5 py-3.5 sm:gap-4 sm:px-6 sm:py-4 lg:px-8">
                        <div className="min-w-0 flex-1">
                            <h1 className="wrap-break-word text-lg font-extrabold tracking-tight text-slate-900 sm:truncate sm:text-xl">
                                {title}
                            </h1>
                            {subtitle && <p className="mt-0.5 text-xs text-slate-500 sm:text-sm">{subtitle}</p>}
                        </div>
                        {(actions || isAdmin) && (
                            <div className="flex w-full flex-wrap items-center gap-2 sm:w-auto sm:justify-end">
                                {actions}
                                <div className="hidden lg:block">{bell(false)}</div>
                            </div>
                        )}
                    </div>
                </header>

                <main className="min-w-0 px-3.5 py-4 sm:px-6 sm:py-6 lg:px-8 print:p-0">
                    <FlashMessages />
                    {children}
                </main>
            </div>

            {isAdmin && <NotificationToasts toasts={toasts} onOpenItem={openItem} onDismiss={dismissToast} />}
        </div>
    );
}

/** Menu ringkas mode tertanam: semua item sidebar dalam satu baris yang bisa digeser. */
function EmbeddedNav({ sections, path, feed, auth }) {
    const items = sections.flatMap((section) => section.items);

    return (
        <nav
            className="sticky top-0 z-30 border-b border-slate-200 bg-white print:hidden"
            aria-label="Menu Control Stock"
        >
            <ul className="flex gap-1 overflow-x-auto px-3.5 py-2 sm:px-6 lg:px-8">
                {items.map(({ href, label, icon: Icon, isActive, badgeKey }) => {
                    const active = isActive(path);
                    const badge = badgeKey ? Number(feed[badgeKey] ?? auth?.[badgeKey] ?? 0) : 0;

                    return (
                        <li key={href} className="shrink-0">
                            <Link
                                href={href}
                                className={cn(
                                    'flex items-center gap-2 rounded-lg px-3 py-1.5 text-xs font-semibold whitespace-nowrap transition-colors',
                                    active
                                        ? 'bg-blue-600 text-white shadow'
                                        : 'text-slate-600 hover:bg-slate-100 hover:text-slate-900',
                                )}
                            >
                                <Icon className="size-4 shrink-0" aria-hidden="true" />
                                {label}
                                {badge > 0 && (
                                    <span className="rounded-full bg-amber-500 px-1.5 py-0.5 text-[10px] leading-none font-extrabold text-slate-950">
                                        {badge}
                                    </span>
                                )}
                            </Link>
                        </li>
                    );
                })}
            </ul>
        </nav>
    );
}

function Brand({ compact = false }) {
    return (
        <Link href="/" className="flex min-w-0 items-center gap-3">
            <span className="flex size-9 shrink-0 items-center justify-center overflow-hidden rounded-lg bg-white p-1 shadow-xs">
                <img src={logoYahata} alt="Yahata" className="size-full object-contain" />
            </span>
            <span className="min-w-0 leading-tight">
                <span className="block truncate text-sm font-extrabold tracking-wider text-white">YAHATA</span>
                {!compact && (
                    <span className="block truncate text-[11px] font-medium text-slate-400">Control Stock Tool</span>
                )}
            </span>
        </Link>
    );
}
