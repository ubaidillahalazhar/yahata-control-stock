<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\DamageReportController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\ExcelSyncController;
use App\Http\Controllers\ImportIssueController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\QrLabelController;
use App\Http\Controllers\QrResolverController;
use App\Http\Controllers\SsoController;
use App\Http\Controllers\StockOpnameController;
use App\Http\Controllers\StockTransactionController;
use App\Http\Controllers\ToolController;
use App\Http\Controllers\ToolStationController;
use App\Http\Controllers\ToolUsageController;
use App\Http\Controllers\UsageImportController;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

// 1. Halaman Tamu (Belum Login: Login & Registrasi PIC — registrasi menunggu persetujuan admin)
Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [AuthController::class, 'login'])->name('login.store');
    Route::get('/register', [AuthController::class, 'showRegister'])->name('register');
    Route::post('/register', [AuthController::class, 'register'])->name('register.store');
});

// 1b. "Pintu" Superapps (SSO). Di luar grup guest: PC bersama yang masih login orang lain
//     tetap bisa berganti akun. Maks 10 percobaan/menit per IP (sesuai panduan Superapps).
Route::get('/sso', [SsoController::class, 'show'])->name('sso.show');
Route::post('/sso', [SsoController::class, 'store'])->middleware('throttle:10,1')->name('sso.store');
Route::get('/sso/ditolak', [SsoController::class, 'rejected'])->name('sso.rejected');

// 2. Wajib login + akun aktif (Admin & PIC)
Route::middleware(['auth', 'account.usable'])->group(function () {
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
    Route::get('/account/pin', [AuthController::class, 'editPin'])->name('account.pin.edit');
    Route::put('/account/pin', [AuthController::class, 'updatePin'])->name('account.pin.update');

    // Portal Menu Utama PIC (Layout 2x2 Grid)
    Route::get('/pic/dashboard', fn () => Inertia::render('Pic/Dashboard'))->name('pic.dashboard');
    Route::get('/pic/tools', [ToolController::class, 'picIndex'])->name('pic.tools');

    // Resolver QR Statis (Box / Item Tooling) & Label QR Code — dapat diakses oleh Admin & PIC
    Route::get('/q/{token}', [QrResolverController::class, 'show'])
        ->where('token', '[A-Za-z0-9\-]+')
        ->name('qr.show');
    Route::get('/qr-labels', [QrLabelController::class, 'index'])->name('qr-labels.index');

    // Module 3 — QR Damage & Part Replacement Form + History (PIC hanya melihat laporannya sendiri)
    Route::get('/damage-reports', [DamageReportController::class, 'index'])->name('damage-reports.index');
    Route::get('/damage-reports/export', [DamageReportController::class, 'export'])->name('damage-reports.export');
    Route::get('/damage-reports/create', [DamageReportController::class, 'create'])->name('damage-reports.create');
    Route::post('/damage-reports', [DamageReportController::class, 'store'])->name('damage-reports.store');
    Route::get('/damage-reports/{damageReport}', [DamageReportController::class, 'show'])
        ->whereNumber('damageReport')
        ->name('damage-reports.show');
    Route::post('/damage-reports/{damageReport}/count', [DamageReportController::class, 'fillCount'])
        ->whereNumber('damageReport')
        ->name('damage-reports.count');

    // Pemakaian Life Time (Day) — PIC & Admin. PIC hanya boleh batal / koreksi input
    // miliknya sendiri dalam 24 jam (dicek di ToolUsageController::authorizeChange).
    Route::get('/tool-usages', [ToolUsageController::class, 'index'])->name('tool-usages.index');
    Route::post('/tool-usages', [ToolUsageController::class, 'store'])->name('tool-usages.store');
    Route::post('/tool-usages/{usage}/cancel', [ToolUsageController::class, 'cancel'])
        ->whereNumber('usage')
        ->name('tool-usages.cancel');
    Route::post('/tool-usages/{usage}/correct', [ToolUsageController::class, 'correct'])
        ->whereNumber('usage')
        ->name('tool-usages.correct');

    // 3. Khusus Admin
    Route::middleware('admin')->group(function () {
        // Tinjau selisih negatif count laporan kerusakan vs sistem (data tidak diubah otomatis)
        Route::post('/damage-reports/{damageReport}/review', [DamageReportController::class, 'review'])
            ->whereNumber('damageReport')
            ->name('damage-reports.review');

        // Module 1 — Live Stock Control Dashboard & Tabel Control Stock
        Route::get('/', [DashboardController::class, 'index'])->name('dashboard');
        Route::get('/control-stock', [DashboardController::class, 'table'])->name('control-stock.index');
        Route::get('/tools/{tool}', [ToolController::class, 'show'])
            ->whereNumber('tool')
            ->name('tools.show');

        // Batalkan seluruh batch import Excel — khusus admin
        Route::post('/tool-usages/batches/{batch}/cancel', [ToolUsageController::class, 'cancelBatch'])
            ->where('batch', 'PLT-[0-9A-Za-z\-]+')
            ->name('tool-usages.cancel-batch');

        // Koreksi admin yang ditandai "perlu dicek" setelah hitung ulang Production Report
        Route::post('/tool-usages/{usage}/checked', [ToolUsageController::class, 'markChecked'])
            ->whereNumber('usage')
            ->name('tool-usages.checked');

        // Reset Life Time alat tetap dikunci khusus Admin
        Route::post('/tools/{tool}/life-reset', [ToolUsageController::class, 'reset'])
            ->whereNumber('tool')
            ->name('tools.life-reset');

        // Station per baris master (multi-station) — khusus Admin
        Route::post('/tools/{tool}/stations', [ToolStationController::class, 'store'])
            ->whereNumber('tool')
            ->name('tools.stations.store');
        Route::patch('/stations/{station}', [ToolStationController::class, 'update'])
            ->whereNumber('station')
            ->name('stations.update');
        Route::delete('/stations/{station}', [ToolStationController::class, 'destroy'])
            ->whereNumber('station')
            ->name('stations.destroy');

        // Module 2 — Transaksi IN (Form Penerimaan Barang), Riwayat & Slip Cetak
        Route::get('/transactions/in', [StockTransactionController::class, 'createIn'])->name('transactions.in.create');
        Route::post('/transactions/in', [StockTransactionController::class, 'storeIn'])->name('transactions.in.store');
        Route::get('/transactions/in/history', [StockTransactionController::class, 'historyIn'])->name('transactions.in.history');
        Route::get('/transactions/in/history/export', [StockTransactionController::class, 'exportHistoryIn'])->name('transactions.in.history.export');
        Route::get('/transactions/create', fn () => redirect()->route('transactions.in.create'))->name('transactions.create');
        Route::post('/transactions', [StockTransactionController::class, 'store'])->name('transactions.store');
        Route::get('/transactions/{stockTransaction}', [StockTransactionController::class, 'show'])
            ->whereNumber('stockTransaction')
            ->name('transactions.show');

        // Module 5 — Audit Log History
        Route::get('/audit-log', [AuditLogController::class, 'index'])->name('audit-log.index');
        Route::get('/audit-log/export', [AuditLogController::class, 'export'])->name('audit-log.export');

        // Module 4 — Sinkronisasi Excel: Master, Import Pemakaian Life Time (Day), Stock Opname (bulanan)
        Route::get('/sync', [ExcelSyncController::class, 'index'])->name('sync.index');
        Route::get('/import-issues', [ImportIssueController::class, 'index'])->name('import-issues.index');
        Route::post('/sync/master-import', [ExcelSyncController::class, 'importMaster'])->name('sync.master-import');
        Route::get('/sync/control-stock-export', [ExcelSyncController::class, 'exportControlStock'])->name('sync.control-stock-export');
        Route::get('/sync/master-template', [ExcelSyncController::class, 'masterTemplate'])->name('sync.master-template');
        Route::post('/sync/usage-preview', [UsageImportController::class, 'preview'])->name('usage-import.preview');
        Route::post('/sync/usage-apply', [UsageImportController::class, 'apply'])->name('usage-import.apply');
        Route::get('/sync/opname-template', [StockOpnameController::class, 'template'])->name('opname.template');
        Route::post('/sync/opname-preview', [StockOpnameController::class, 'preview'])->name('opname.preview');
        Route::post('/sync/opname-apply', [StockOpnameController::class, 'apply'])->name('opname.apply');

        // Fallback jika endpoint POST diakses langsung via GET / refresh browser
        Route::get('/sync/master-import', fn () => redirect()->route('sync.index'));
        Route::get('/sync/usage-preview', fn () => redirect()->route('sync.index'));
        Route::get('/sync/usage-apply', fn () => redirect()->route('sync.index'));
        Route::get('/sync/opname-preview', fn () => redirect()->route('sync.index'));
        Route::get('/sync/opname-apply', fn () => redirect()->route('sync.index'));

        // Label QR Code: import layout Excel, relayout box/ruang & kaitan item tooling — khusus Admin
        Route::post('/qr-labels/layout/import', [QrLabelController::class, 'importLayout'])->name('qr-labels.layout.import');
        Route::post('/qr-labels/boxes/swap', [QrLabelController::class, 'swapBoxes'])->name('qr-labels.boxes.swap');
        Route::post('/qr-labels/boxes/{box}/move', [QrLabelController::class, 'moveBox'])
            ->whereNumber('box')
            ->name('qr-labels.boxes.move');
        Route::post('/qr-labels/boxes/{box}/tools', [QrLabelController::class, 'syncBoxTools'])
            ->whereNumber('box')
            ->name('qr-labels.boxes.tools');
        Route::post('/qr-labels/zones/move', [QrLabelController::class, 'moveZone'])->name('qr-labels.zones.move');

        // Pengaturan Akun: tambah, edit, setujui/tolak registrasi PIC, nonaktifkan, reset PIN, hapus
        Route::get('/accounts', [AccountController::class, 'index'])->name('accounts.index');
        Route::post('/accounts', [AccountController::class, 'store'])->name('accounts.store');
        Route::put('/accounts/{user}', [AccountController::class, 'update'])->whereNumber('user')->name('accounts.update');
        Route::post('/accounts/{user}/status', [AccountController::class, 'updateStatus'])->whereNumber('user')->name('accounts.status');
        Route::post('/accounts/{user}/reset-secret', [AccountController::class, 'resetSecret'])->whereNumber('user')->name('accounts.reset-secret');
        Route::delete('/accounts/{user}', [AccountController::class, 'destroy'])
            ->whereNumber('user')
            ->name('accounts.destroy');

        // Lonceng notifikasi admin (dipanggil berkala oleh halaman → muncul tanpa refresh)
        Route::get('/notifications/feed', [NotificationController::class, 'feed'])->name('notifications.feed');
        Route::post('/notifications/read-all', [NotificationController::class, 'readAll'])->name('notifications.read-all');
        Route::post('/notifications/{notification}/read', [NotificationController::class, 'read'])
            ->whereUuid('notification')
            ->name('notifications.read');
    });
});