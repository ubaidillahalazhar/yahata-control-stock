<?php

use App\Http\Controllers\Api\SuperappsDashboardController;
use App\Http\Controllers\Api\ToolingApiController;
use Illuminate\Support\Facades\Route;

// REST API read-only → /api/v1/...
// TIDAK publik: wajib kunci API (X-Superapps-Key) + opsional filter IP server Superapps,
// dibatasi 60 permintaan/menit. Tidak terkena filter WiFi kantor karena dipanggil server Superapps.
Route::prefix('v1')->name('api.')->middleware(['superapps.key', 'throttle:60,1'])->group(function (): void {
    // "Jendela" Superapps: angka ringkasan dashboard saja.
    Route::get('superapps/dashboard', SuperappsDashboardController::class)->name('superapps.dashboard');

    Route::get('tools', [ToolingApiController::class, 'index'])->name('tools.index');
    Route::get('tools/summary', [ToolingApiController::class, 'summary'])->name('tools.summary');
    Route::get('tools/{tool}', [ToolingApiController::class, 'show'])->whereNumber('tool')->name('tools.show');
});
