import { router } from '@inertiajs/react';
import { Html5Qrcode } from 'html5-qrcode';
import { Camera, ScanLine, X } from 'lucide-react';
import { useCallback, useEffect, useId, useRef, useState } from 'react';

// Tetap cocok walau domain/slash rusak atau berubah huruf kecil,
// tapi menolak jika setelah angka masih ada karakter nyasar (mencegah salah box).
const TOKEN_REGEX = /(BX-[A-Z]\d{1,2}-\d+|TL-\d{4,})(?![0-9A-Za-z-])/i;
const LIKELY_QR_REGEX = /(yahata|render|control-stock|\/q\/|bx-|tl-|https?:)/i;

function extractQrToken(raw) {
    const cleaned = String(raw || '').trim();
    const match = cleaned.match(TOKEN_REGEX);
    return match ? match[1].toUpperCase() : null;
}

export default function QrScannerInput({
    className = '',
    placeholder = 'Scan QR box/tool (mis. BX-A04-1)...',
    variant = 'light',
    autoFocus = false,
    enableGlobalCapture = true,
    showCameraButton = true,
    inlineError = false,
}) {
    const [value, setValue] = useState('');
    const [error, setError] = useState('');
    const [cameraOpen, setCameraOpen] = useState(false);
    const inputRef = useRef(null);
    const isDark = variant === 'dark';

    const handleRawScan = useCallback((raw) => {
        const cleaned = String(raw || '').trim();
        if (!cleaned) return;

        const token = extractQrToken(cleaned);

        if (token) {
            setError('');
            setValue('');
            router.visit(`/q/${encodeURIComponent(token)}`);
            return;
        }

        const preview = cleaned.length > 48 ? `${cleaned.slice(0, 48)}…` : cleaned;
        setValue('');
        setError(`Hasil scan terpotong atau tidak dikenali ("${preview}"). Silakan scan ulang.`);
        inputRef.current?.focus();
    }, []);

    const handleSubmit = (e) => {
        e.preventDefault();
        handleRawScan(value);
    };

    const closeCamera = useCallback(() => {
        setCameraOpen(false);
    }, []);

    const handleCameraScan = useCallback(
        (decodedText) => {
            setCameraOpen(false);
            handleRawScan(decodedText);
        },
        [handleRawScan],
    );

    // Tangkap tembakan scanner Bluetooth/USB otomatis meski kursor belum di kolom input
    useEffect(() => {
        if (!enableGlobalCapture || cameraOpen) return;

        let buffer = '';
        let lastKeyTime = 0;

        const onKeyDown = (e) => {
            const target = e.target;
            const isEditable =
                target &&
                (target.tagName === 'INPUT' ||
                    target.tagName === 'TEXTAREA' ||
                    target.tagName === 'SELECT' ||
                    target.isContentEditable);

            // Shortcut "/" untuk langsung memfokuskan kolom scan
            if (!isEditable && !e.ctrlKey && !e.metaKey && !e.altKey && e.key === '/' && buffer === '') {
                e.preventDefault();
                inputRef.current?.focus();
                return;
            }

            if (isEditable || e.ctrlKey || e.metaKey || e.altKey) {
                return;
            }

            if (e.key === 'Escape') {
                buffer = '';
                setError('');
                return;
            }

            const now = Date.now();
            const gap = now - lastKeyTime;

            if (e.key === 'Enter' || e.key === 'Tab') {
                const looksLikeScan =
                    gap <= 800 &&
                    buffer.length >= 4 &&
                    (TOKEN_REGEX.test(buffer) || LIKELY_QR_REGEX.test(buffer));

                if (looksLikeScan) {
                    e.preventDefault();
                    e.stopPropagation();
                    const payload = buffer;
                    buffer = '';
                    handleRawScan(payload);
                    return;
                }

                buffer = '';
                return;
            }

            if (e.key.length === 1) {
                if (gap > 400) {
                    buffer = '';
                }
                buffer += e.key;
                lastKeyTime = now;
            }
        };

        window.addEventListener('keydown', onKeyDown, true);
        return () => window.removeEventListener('keydown', onKeyDown, true);
    }, [enableGlobalCapture, cameraOpen, handleRawScan]);

    return (
        <div className={`relative ${className}`}>
            <form onSubmit={handleSubmit} className="flex items-center gap-1.5">
                <div className="relative min-w-0 flex-1">
                    <ScanLine
                        aria-hidden="true"
                        className={`pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2 ${
                            isDark ? 'text-slate-400' : 'text-slate-400'
                        }`}
                    />
                    <input
                        ref={inputRef}
                        type="text"
                        value={value}
                        autoFocus={autoFocus}
                        onChange={(e) => {
                            setValue(e.target.value);
                            if (error) setError('');
                        }}
                        placeholder={placeholder}
                        autoComplete="off"
                        autoCorrect="off"
                        autoCapitalize="off"
                        spellCheck={false}
                        className={
                            isDark
                                ? 'h-9 w-full rounded-lg border border-slate-700 bg-slate-800/90 pr-3 pl-8 text-sm text-white placeholder:text-slate-400 focus:border-blue-400 focus:ring-2 focus:ring-blue-400/25 focus:outline-hidden'
                                : 'h-9 w-full rounded-lg border border-slate-300 bg-white pr-3 pl-8 text-sm text-slate-800 placeholder:text-slate-400 focus:border-blue-500 focus:ring-2 focus:ring-blue-500/20 focus:outline-hidden'
                        }
                    />
                </div>

                {showCameraButton && (
                    <button
                        type="button"
                        onClick={() => {
                            setError('');
                            setCameraOpen(true);
                        }}
                        title="Scan menggunakan kamera"
                        aria-label="Scan menggunakan kamera"
                        className={
                            isDark
                                ? 'inline-flex size-9 shrink-0 items-center justify-center rounded-lg border border-slate-700 bg-slate-800 text-slate-200 transition hover:bg-slate-700 hover:text-white'
                                : 'inline-flex size-9 shrink-0 items-center justify-center rounded-lg border border-slate-300 bg-white text-slate-700 transition hover:bg-slate-100 hover:text-slate-900'
                        }
                    >
                        <Camera className="size-4" />
                    </button>
                )}

                <button
                    type="submit"
                    className={
                        isDark
                            ? 'h-9 shrink-0 rounded-lg bg-blue-600 px-3 text-xs font-bold text-white transition hover:bg-blue-500'
                            : 'h-9 shrink-0 rounded-lg bg-slate-900 px-3 text-xs font-bold text-white transition hover:bg-slate-800'
                    }
                >
                    Buka
                </button>
            </form>

            {error && (
                <div
                    role="alert"
                    className={
                        inlineError
                            ? 'mt-2 flex items-start justify-between gap-2 rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs font-medium text-rose-700'
                            : 'absolute top-full left-0 z-50 mt-1.5 flex w-full min-w-64 items-start justify-between gap-2 rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs font-medium text-rose-700 shadow-lg'
                    }
                >
                    <span>{error}</span>
                    <button
                        type="button"
                        onClick={() => setError('')}
                        aria-label="Tutup peringatan"
                        className="shrink-0 text-rose-500 hover:text-rose-800"
                    >
                        <X className="size-3.5" />
                    </button>
                </div>
            )}

            {cameraOpen && <CameraQrModal onClose={closeCamera} onScan={handleCameraScan} />}
        </div>
    );
}

function CameraQrModal({ onClose, onScan }) {
    const rawId = useId();
    const readerId = `qr-reader-${rawId.replace(/[^a-zA-Z0-9_-]/g, '')}`;
    const [camError, setCamError] = useState('');
    const [starting, setStarting] = useState(true);
    const handledRef = useRef(false);

    useEffect(() => {
        let cancelled = false;
        let scanner = null;

        const stopScanner = async (instance) => {
            if (!instance) return;
            try {
                if (instance.isScanning) {
                    await instance.stop();
                }
            } catch {
                // Stream sudah berhenti
            }
            try {
                instance.clear();
            } catch {
                // Abaikan error pembersihan DOM
            }
        };

        const start = async () => {
            if (!window.isSecureContext || !navigator.mediaDevices?.getUserMedia) {
                if (!cancelled) {
                    setCamError('Kamera hanya bisa diakses melalui HTTPS (mis. Render) atau localhost.');
                    setStarting(false);
                }
                return;
            }

            try {
                scanner = new Html5Qrcode(readerId);

                const onDecoded = (decodedText) => {
                    if (handledRef.current || cancelled) return;
                    handledRef.current = true;
                    void stopScanner(scanner).finally(() => {
                        onScan(decodedText);
                    });
                };

                const config = {
                    fps: 10,
                    qrbox: { width: 220, height: 220 },
                    aspectRatio: 1,
                };

                try {
                    await scanner.start({ facingMode: 'environment' }, config, onDecoded, () => {});
                } catch {
                    // Fallback untuk webcam PC/laptop Windows tanpa metadata facingMode
                    const cameras = await Html5Qrcode.getCameras();
                    if (!cameras || cameras.length === 0) {
                        throw new Error('Tidak ada kamera yang terdeteksi pada perangkat ini.');
                    }
                    await scanner.start(cameras[0].id, config, onDecoded, () => {});
                }

                if (cancelled) {
                    await stopScanner(scanner);
                    return;
                }

                setStarting(false);
            } catch (err) {
                if (!cancelled) {
                    const message = err?.message || 'Gagal membuka kamera.';
                    const isDenied =
                        message.toLowerCase().includes('permission') || message.toLowerCase().includes('denied');
                    setCamError(
                        isDenied
                            ? 'Izin kamera ditolak browser. Aktifkan izin kamera pada ikon pengaturan di address bar.'
                            : message,
                    );
                    setStarting(false);
                }
            }
        };

        const timer = window.setTimeout(() => {
            if (!cancelled) void start();
        }, 0);

        const onKeyDown = (e) => {
            if (e.key === 'Escape') {
                onClose();
            }
        };
        window.addEventListener('keydown', onKeyDown);

        return () => {
            cancelled = true;
            window.clearTimeout(timer);
            window.removeEventListener('keydown', onKeyDown);
            void stopScanner(scanner);
        };
    }, [readerId, onClose, onScan]);

    return (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/75 p-4 print:hidden">
            <div className="w-full max-w-sm overflow-hidden rounded-2xl bg-white text-slate-900 shadow-2xl">
                <div className="flex items-center justify-between border-b border-slate-200 px-4 py-3">
                    <div className="flex items-center gap-2">
                        <Camera className="size-4 text-blue-600" />
                        <h3 className="text-sm font-extrabold">Scan QR via Kamera</h3>
                    </div>
                    <button
                        type="button"
                        onClick={onClose}
                        aria-label="Tutup kamera"
                        className="inline-flex size-8 items-center justify-center rounded-lg text-slate-500 hover:bg-slate-100 hover:text-slate-900"
                    >
                        <X className="size-4" />
                    </button>
                </div>

                <div className="p-4">
                    <div
                        id={readerId}
                        className="mx-auto min-h-60 w-full overflow-hidden rounded-xl bg-slate-900"
                    />
                    {starting && !camError && (
                        <p className="mt-2 text-center text-xs text-slate-500">Membuka kamera…</p>
                    )}
                    {camError && (
                        <p className="mt-3 rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs font-medium text-rose-700">
                            {camError}
                        </p>
                    )}
                    <p className="mt-2 text-center text-[11px] text-slate-500">
                        Arahkan kamera ke stiker QR box (`BX-...`) atau tool (`TL-...`).
                    </p>
                </div>
            </div>
        </div>
    );
}