<?php

namespace App\Http\Controllers;

use App\Models\ToolsInventory;
use App\Models\ToolStation;
use App\Services\ToolStationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Admin: atur station satu baris master (tambah / ubah nama / hapus). Setelah diubah, station
 * tool ini tidak lagi diselaraskan dari kolom Step saat import master.
 */
class ToolStationController extends Controller
{
    public function __construct(private readonly ToolStationService $stations) {}

    public function store(Request $request, ToolsInventory $tool): RedirectResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:'.ToolStationService::CODE_MAX]], [], ['code' => 'Nama station']);
        $station = $this->stations->add($tool, $data['code']);

        return back()->with('success', "Station {$station->code} ditambahkan — life station ini belum dilacak sampai diganti / diaktifkan.");
    }

    public function update(Request $request, ToolStation $station): RedirectResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:'.ToolStationService::CODE_MAX]], [], ['code' => 'Nama station']);
        $old = $station->code;
        $station = $this->stations->rename($station, $data['code']);

        return back()->with('success', "Station {$old} diubah menjadi {$station->code}.");
    }

    public function destroy(ToolStation $station): RedirectResponse
    {
        $code = $station->code;
        $this->stations->remove($station);

        return back()->with('success', "Station {$code} dihapus.");
    }
}
