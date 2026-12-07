import { Head } from '@inertiajs/react';
import { LogIn, ShieldAlert, UserPlus } from 'lucide-react';
import { Button, Card } from '@/Components/ui';
import logoYahata from '@/assets/logo-yahata.jpeg';

/**
 * Hasil SSO yang ditolak (mis. NIK belum terdaftar). Sengaja tanpa dashboard apa pun:
 * hanya peringatan + tautan registrasi / login biasa.
 * Di dalam iframe YOS, tautan dibuka di tab baru agar YOS tetap terbuka.
 */
export default function SsoRejected({ message, canRegister }) {
    const inFrame = typeof window !== 'undefined' && window.self !== window.top;
    const linkProps = inFrame ? { target: '_blank', rel: 'noopener' } : {};

    return (
        <div className="flex min-h-screen flex-col items-center justify-center bg-slate-900 px-4 py-10">
            <Head title="Tidak dapat masuk — Yahata Control Stock" />

            <div className="w-full max-w-md">
                <div className="mb-6 flex flex-col items-center text-center">
                    <div className="mb-3 flex size-14 items-center justify-center overflow-hidden rounded-2xl bg-white p-1.5 shadow-lg">
                        <img src={logoYahata} alt="Logo PT. Yahata Fastener Indonesia" className="size-full object-contain" />
                    </div>
                    <p className="text-xs font-bold tracking-widest text-blue-400 uppercase">
                        PT. Yahata Fastener Indonesia
                    </p>
                    <h1 className="mt-1 text-2xl font-extrabold tracking-tight text-white">Control Stock Tooling</h1>
                </div>

                <Card className="p-6 sm:p-7">
                    <div className="flex items-start gap-3 rounded-lg bg-red-50 p-4 text-red-800">
                        <ShieldAlert className="mt-0.5 size-5 shrink-0 text-red-600" aria-hidden="true" />
                        <div>
                            <p className="text-sm font-bold">Tidak dapat masuk ke Control Stock</p>
                            <p className="mt-1 text-sm">{message}</p>
                        </div>
                    </div>

                    {canRegister && (
                        <p className="mt-4 text-sm text-slate-600">
                            Belum punya akun? Daftarkan akun dengan NIK Anda. Setelah disetujui admin, menu ini bisa
                            dibuka langsung dari Superapps.
                        </p>
                    )}

                    <div className="mt-5 flex flex-col gap-2 sm:flex-row">
                        {canRegister && (
                            <Button as="a" href="/register" className="flex-1" {...linkProps}>
                                <UserPlus className="size-4" /> Daftar akun
                            </Button>
                        )}
                        <Button as="a" href="/login" variant="outline" className="flex-1" {...linkProps}>
                            <LogIn className="size-4" /> Login biasa
                        </Button>
                    </div>
                </Card>
            </div>
        </div>
    );
}
