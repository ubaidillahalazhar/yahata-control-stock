import { Link, router, usePage } from '@inertiajs/react';
import { ClipboardList, LayoutGrid, LogOut } from 'lucide-react';
import logoYahata from '@/assets/logo-yahata.jpeg';
import QrScannerInput from '@/Components/QrScannerInput';
import { useEmbedBreakout, useEmbedded } from '@/lib/embed';

export default function PicLayout({ children, showMenuButton = false, showScanner = true }) {
    const { auth, flash } = usePage().props;
    const user = auth?.user ?? {};
    // Di dalam Superapps/YOS: keluar dilakukan dari YOS, bukan dari sini.
    const embedded = useEmbedded();
    useEmbedBreakout(embedded);

    const operatorName = user.name || 'Operator PIC';
    const machineLine = user.machine_name || 'Process / Section';

    const handleLogout = () => {
        router.post('/logout');
    };

    return (
        <div className="min-h-dvh bg-slate-100/80 text-slate-900 print:min-h-0 print:bg-white">
            {/* HEADER PIC */}
            <header className="sticky top-0 z-30 border-b border-slate-800 bg-[#0f172a] text-white shadow-md print:hidden">
                <div className="mx-auto flex max-w-7xl flex-wrap items-center justify-between gap-x-2 gap-y-2.5 px-3.5 py-3 sm:gap-3 sm:px-6 sm:py-3.5">
                    {/* Kiri: Logo YFI + Nama Operator (Atas) & Process/Section (Bawah) */}
                    <Link
                        href="/pic/dashboard"
                        className="group order-1 flex min-w-0 flex-1 items-center gap-2.5 sm:gap-3.5 lg:flex-initial"
                    >
                        <div className="flex size-10 shrink-0 items-center justify-center overflow-hidden rounded-xl bg-white p-1 shadow-sm transition group-hover:scale-105 sm:size-11">
                            <img
                                src={logoYahata}
                                alt="Logo PT. Yahata Fastener Indonesia"
                                className="size-full object-contain"
                            />
                        </div>

                        <div className="min-w-0">
                            <p className="truncate text-[11px] font-bold tracking-wider text-slate-300 uppercase sm:text-xs">
                                {operatorName}
                            </p>
                            <div className="mt-0.5 flex items-center gap-1.5">
                                <span
                                    className="inline-flex size-2 shrink-0 rounded-full bg-emerald-400 ring-4 ring-emerald-400/20"
                                    title="Status Aktif"
                                />
                                <h1 className="truncate text-sm font-extrabold tracking-tight text-white sm:text-base">
                                    {machineLine}
                                </h1>
                            </div>
                        </div>
                    </Link>

                    {/* Tengah (PC) / Baris Bawah (HP & Tablet): Input Scan QR */}
                    {showScanner && (
                        <QrScannerInput
                            variant="dark"
                            placeholder="Scan QR box/tool..."
                            className="order-3 w-full lg:order-2 lg:mx-2 lg:max-w-sm lg:flex-1"
                        />
                    )}

                    {/* Kanan: Navigasi Menu (opsional di sub-halaman), Riwayat & Keluar */}
                    <div className="order-2 flex shrink-0 items-center gap-1.5 sm:gap-2.5 lg:order-3">
                        {showMenuButton && (
                            <Link
                                href="/pic/dashboard"
                                aria-label="Menu Utama"
                                title="Menu Utama"
                                className="inline-flex min-h-11 min-w-11 items-center justify-center gap-1.5 rounded-xl border border-slate-700/80 bg-slate-800/80 px-2.5 py-2 text-xs font-semibold text-slate-100 transition hover:border-slate-600 hover:bg-slate-700 sm:px-3"
                            >
                                <LayoutGrid className="size-4 shrink-0 text-emerald-400" />
                                <span className="hidden sm:inline">Menu</span>
                            </Link>
                        )}

                        <Link
                            href="/damage-reports"
                            aria-label="Riwayat"
                            title="Riwayat"
                            className="inline-flex min-h-11 min-w-11 items-center justify-center gap-1.5 rounded-xl border border-slate-700/80 bg-slate-800/80 px-2.5 py-2 text-xs font-semibold text-slate-100 transition hover:border-slate-600 hover:bg-slate-700 sm:px-3"
                        >
                            <ClipboardList className="size-4 shrink-0 text-blue-400" />
                            <span className="hidden min-[400px]:inline">Riwayat</span>
                        </Link>

                        {!embedded && (
                            <button
                                type="button"
                                onClick={handleLogout}
                                aria-label="Keluar"
                                title="Keluar"
                                className="inline-flex min-h-11 min-w-11 items-center justify-center gap-1.5 rounded-xl border border-slate-700/80 bg-slate-800/50 px-2.5 py-2 text-xs font-semibold text-slate-200 transition hover:border-red-500/40 hover:bg-red-500/15 hover:text-red-300 sm:px-3"
                            >
                                <LogOut className="size-4 shrink-0" />
                                <span className="hidden min-[400px]:inline">Keluar</span>
                            </button>
                        )}
                    </div>
                </div>
            </header>

            {/* Flash Message Global (Sukses / Error) */}
            {(flash?.success || flash?.error) && (
                <div className="mx-auto max-w-7xl px-4 pt-4 sm:px-6 print:hidden">
                    {flash?.success && (
                        <div className="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-xs font-semibold text-emerald-800 sm:text-sm">
                            {flash.success}
                        </div>
                    )}
                    {flash?.error && (
                        <div className="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-xs font-semibold text-red-800 sm:text-sm">
                            {flash.error}
                        </div>
                    )}
                </div>
            )}

            {/* Konten Halaman */}
            <main className="mx-auto max-w-7xl px-4 py-5 sm:px-6 sm:py-8 print:m-0 print:max-w-none print:p-0">
                {children}
            </main>
        </div>
    );
}