<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Hanya dari jaringan kantor · {{ config('app.name') }}</title>
    <style>
        :root { color-scheme: dark; }
        * { box-sizing: border-box; }
        body {
            margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center;
            padding: 24px 16px; background: #0f172a; color: #e2e8f0;
            font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; line-height: 1.5;
        }
        main { width: 100%; max-width: 440px; background: #1e293b; border: 1px solid #334155; border-radius: 16px; padding: 28px 24px; }
        .tag { font-size: 12px; font-weight: 700; letter-spacing: .12em; text-transform: uppercase; color: #60a5fa; margin: 0; }
        h1 { font-size: 22px; margin: 6px 0 12px; color: #fff; }
        p { margin: 0 0 12px; font-size: 15px; color: #cbd5e1; }
        .ip { margin: 18px 0; padding: 12px 14px; background: #0f172a; border: 1px dashed #475569; border-radius: 10px; font-size: 14px; }
        .ip strong { display: block; font-family: ui-monospace, Consolas, monospace; font-size: 18px; color: #fbbf24; word-break: break-all; }
        ul { margin: 0; padding-left: 18px; font-size: 14px; color: #94a3b8; }
        li { margin-bottom: 4px; }
        details { margin-top: 18px; font-size: 13px; color: #94a3b8; }
        summary { cursor: pointer; }
        dl { margin: 8px 0 0; font-family: ui-monospace, Consolas, monospace; }
        dt { color: #cbd5e1; margin-top: 6px; }
        dd { margin: 0; word-break: break-all; }
    </style>
</head>
<body>
<main>
    <p class="tag">PT. Yahata Fastener Indonesia</p>
    <h1>Hanya bisa dibuka dari jaringan kantor</h1>
    <p>Aplikasi Control Stock Tooling hanya dapat diakses saat perangkat tersambung ke WiFi / jaringan kantor.</p>

    <div class="ip">
        IP perangkat Anda saat ini:
        <strong>{{ $ip }}</strong>
    </div>

    <ul>
        <li>Pastikan WiFi kantor aktif dan data seluler dimatikan, lalu muat ulang halaman.</li>
        <li>Sudah memakai WiFi kantor tetapi tetap muncul? Kirim IP di atas ke admin sistem.
            Kemungkinan IP internet kantor baru berganti.</li>
    </ul>

    @if (! empty($trace))
        <details>
            <summary>Info teknis (untuk admin)</summary>
            <dl>
                @foreach ($trace as $name => $value)
                    <dt>{{ $name }}</dt>
                    <dd>{{ \Illuminate\Support\Str::limit($value, 200) }}</dd>
                @endforeach
            </dl>
        </details>
    @endif
</main>
</body>
</html>
