<?php

namespace App\Http\Controllers;

use App\Models\RackRelayoutLog;
use App\Models\RackSlot;
use App\Models\StorageBox;
use App\Models\ToolsInventory;
use App\Services\ToolLayoutImportService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class QrLabelController extends Controller
{
    public function index(): Response
    {
        // Pastikan setiap tool punya qr_token pendek untuk tab Per Item Tooling
        ToolsInventory::query()->whereNull('qr_token')->get()->each->ensureQrToken();

        $slots = RackSlot::query()
            ->with(['boxes.tools:id,tools_name_yes,current_stock,machine_name'])
            ->orderBy('row_group')
            ->orderBy('slot_number')
            ->get()
            ->map(fn (RackSlot $slot) => [
                'id' => $slot->id,
                'slot_code' => $slot->slot_code,
                'zone_name' => $slot->zone_name,
                'row_group' => $slot->row_group,
                'bay_group' => $slot->bay_group,
                'slot_number' => $slot->slot_number,
                'status' => $slot->status,
                'boxes' => $slot->boxes->map(fn (StorageBox $box) => [
                    'id' => $box->id,
                    'qr_token' => $box->qr_token,
                    'sub_index' => $box->sub_index,
                    'part_label' => $box->part_label,
                    'short_label' => $box->short_label,
                    'qty_box' => $box->qty_box,
                    'slot_qty_spec' => $box->slot_qty_spec,
                    'slot_code' => $slot->slot_code,
                    'zone_name' => $slot->zone_name,
                    'row_group' => $slot->row_group,
                    'bay_group' => $slot->bay_group,
                    'tool_ids' => $box->tools->pluck('id')->all(),
                    'tools_summary' => $box->tools->map(fn ($t) => [
                        'id' => $t->id,
                        'name' => $t->tools_name_yes,
                        'stock' => $t->current_stock,
                    ])->all(),
                ])->all(),
            ])->all();

        $boxes = StorageBox::query()
            ->with(['rackSlot', 'tools:id,tools_name_yes,current_stock'])
            ->where('status', 'active')
            ->get()
            ->sortBy([
                fn (StorageBox $b) => $b->rackSlot?->row_group ?? 'ZZ',
                fn (StorageBox $b) => $b->rackSlot?->slot_number ?? 999,
                fn (StorageBox $b) => $b->sub_index,
            ])
            ->values()
            ->map(fn (StorageBox $box) => [
                'id' => $box->id,
                'qr_token' => $box->qr_token,
                'rack_slot_id' => $box->rack_slot_id,
                'slot_code' => $box->rackSlot?->slot_code ?? '—',
                'zone_name' => $box->rackSlot?->zone_name ?? '—',
                'row_group' => $box->rackSlot?->row_group ?? '—',
                'bay_group' => $box->rackSlot?->bay_group ?? '—',
                'part_label' => $box->part_label,
                'short_label' => $box->short_label,
                'qty_box' => $box->qty_box,
                'slot_qty_spec' => $box->slot_qty_spec,
                'tool_ids' => $box->tools->pluck('id')->all(),
                'tools_count' => $box->tools->count(),
                'total_stock' => $box->tools->sum('current_stock'),
                'notes' => $box->notes,
            ])->all();

        $tools = ToolsInventory::query()
            ->ordered()
            ->get(['id', 'tools_name_yes', 'tools_name', 'part_name', 'part_no', 'machine_name', 'rack_location', 'step', 'qr_token', 'current_stock']);

        $logs = RackRelayoutLog::query()
            ->with(['box:id,qr_token,part_label', 'user:id,name'])
            ->latest()
            ->limit(25)
            ->get()
            ->map(fn (RackRelayoutLog $log) => [
                'id' => $log->id,
                'action' => $log->action,
                'box_token' => $log->box?->qr_token,
                'part_label' => $log->box?->part_label,
                'from_slot_code' => $log->from_slot_code,
                'to_slot_code' => $log->to_slot_code,
                'from_zone' => $log->from_zone,
                'to_zone' => $log->to_zone,
                'reason' => $log->reason,
                'user_name' => $log->user?->name ?? 'System',
                'created_at' => $log->created_at?->format('d/m/Y H:i'),
            ])->all();

        return Inertia::render('QrLabels/Index', [
            'slots' => $slots,
            'boxes' => $boxes,
            'tools' => $tools,
            'relayoutLogs' => $logs,
        ]);
    }

    public function importLayout(Request $request, ToolLayoutImportService $service): RedirectResponse
    {
        $validated = $request->validate([
            'file' => ['required', 'file', 'mimes:xlsx,xls', 'max:10240'],
            'zone_name' => ['required', 'string', 'max:100'],
            'reset_old' => ['nullable', 'boolean'],
        ]);

        $result = $service->importFromPath(
            filePath: $request->file('file')->getRealPath(),
            zoneName: $validated['zone_name'],
            resetOldData: (bool) ($validated['reset_old'] ?? false),
            userId: $request->user()?->id,
        );

        return back()->with(
            'success',
            "Layout diperbarui: {$result['slots']} slot ({$result['free_slots']} FREE), {$result['boxes']} box QR, {$result['total_physical_boxes']} box fisik.",
        );
    }

    public function moveBox(Request $request, StorageBox $box): RedirectResponse
    {
        $validated = $request->validate([
            'target_slot_id' => ['required', 'exists:rack_slots,id'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        DB::transaction(function () use ($box, $validated, $request): void {
            $oldSlot = $box->rackSlot;
            $newSlot = RackSlot::query()->lockForUpdate()->findOrFail($validated['target_slot_id']);

            if ($oldSlot?->id === $newSlot->id) {
                return;
            }

            $box->update(['rack_slot_id' => $newSlot->id]);
            $oldSlot?->refreshOccupancy();
            $newSlot->refreshOccupancy();

            $toolIds = $box->tools()->pluck('tools_inventory.id')->all();
            if (! empty($toolIds)) {
                ToolsInventory::query()->whereIn('id', $toolIds)->update(['rack_location' => $newSlot->slot_code]);
            }

            RackRelayoutLog::query()->create([
                'storage_box_id' => $box->id,
                'action' => 'move_box',
                'from_slot_code' => $oldSlot?->slot_code,
                'to_slot_code' => $newSlot->slot_code,
                'from_zone' => $oldSlot?->zone_name,
                'to_zone' => $newSlot->zone_name,
                'reason' => $validated['reason'] ?: 'Relayout box ke slot baru',
                'user_id' => $request->user()?->id,
            ]);
        });

        return back()->with('success', "Box {$box->qr_token} berhasil dipindah (QR tetap sama).");
    }

    public function swapBoxes(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'box_a_id' => ['required', 'different:box_b_id', 'exists:storage_boxes,id'],
            'box_b_id' => ['required', 'exists:storage_boxes,id'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        DB::transaction(function () use ($validated, $request): void {
            $boxA = StorageBox::query()->with('rackSlot', 'tools:id')->lockForUpdate()->findOrFail($validated['box_a_id']);
            $boxB = StorageBox::query()->with('rackSlot', 'tools:id')->lockForUpdate()->findOrFail($validated['box_b_id']);

            $slotA = $boxA->rackSlot;
            $slotB = $boxB->rackSlot;

            $boxA->update(['rack_slot_id' => $slotB?->id]);
            $boxB->update(['rack_slot_id' => $slotA?->id]);

            if ($slotB && $boxA->tools->isNotEmpty()) {
                ToolsInventory::query()->whereIn('id', $boxA->tools->pluck('id'))->update(['rack_location' => $slotB->slot_code]);
            }
            if ($slotA && $boxB->tools->isNotEmpty()) {
                ToolsInventory::query()->whereIn('id', $boxB->tools->pluck('id'))->update(['rack_location' => $slotA->slot_code]);
            }

            $slotA?->refreshOccupancy();
            $slotB?->refreshOccupancy();

            RackRelayoutLog::query()->create([
                'storage_box_id' => $boxA->id,
                'action' => 'swap_boxes',
                'from_slot_code' => $slotA?->slot_code,
                'to_slot_code' => $slotB?->slot_code,
                'from_zone' => $slotA?->zone_name,
                'to_zone' => $slotB?->zone_name,
                'reason' => trim("Tukar {$boxA->qr_token} ↔ {$boxB->qr_token}. ".($validated['reason'] ?? '')),
                'user_id' => $request->user()?->id,
            ]);
        });

        return back()->with('success', 'Posisi kedua box berhasil ditukar tanpa ganti stiker QR.');
    }

    public function moveZone(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'scope' => ['required', 'in:all,row,bay'],
            'target_value' => ['nullable', 'string', 'max:20'],
            'zone_name' => ['required', 'string', 'max:100'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $query = RackSlot::query();
        if ($validated['scope'] === 'row' && $validated['target_value']) {
            $query->where('row_group', $validated['target_value']);
        } elseif ($validated['scope'] === 'bay' && $validated['target_value']) {
            $query->where('bay_group', $validated['target_value']);
        }

        $previousZones = (clone $query)->pluck('zone_name')->unique()->implode(', ');
        $affected = $query->update(['zone_name' => $validated['zone_name']]);

        RackRelayoutLog::query()->create([
            'action' => 'move_zone',
            'from_zone' => $previousZones ?: '—',
            'to_zone' => $validated['zone_name'],
            'reason' => trim("{$affected} slot dipindah ruang ({$validated['scope']}: ".($validated['target_value'] ?? 'semua').'). '.($validated['reason'] ?? '')),
            'user_id' => $request->user()?->id,
        ]);

        return back()->with('success', "{$affected} slot rak berhasil dipindah ke {$validated['zone_name']}.");
    }

    public function syncBoxTools(Request $request, StorageBox $box): RedirectResponse
    {
        $validated = $request->validate([
            'tool_ids' => ['array'],
            'tool_ids.*' => ['integer', 'exists:tools_inventory,id'],
        ]);

        DB::transaction(function () use ($box, $validated, $request): void {
            $ids = $validated['tool_ids'] ?? [];
            $box->tools()->sync($ids);

            $slotCode = $box->rackSlot?->slot_code;
            if ($slotCode && ! empty($ids)) {
                ToolsInventory::query()->whereIn('id', $ids)->update(['rack_location' => $slotCode]);
            }

            RackRelayoutLog::query()->create([
                'storage_box_id' => $box->id,
                'action' => 'link_tools',
                'to_slot_code' => $slotCode,
                'reason' => 'Sinkronisasi '.count($ids).' item tooling pada box '.$box->qr_token,
                'user_id' => $request->user()?->id,
            ]);
        });

        return back()->with('success', "Item tooling pada box {$box->qr_token} berhasil diperbarui.");
    }
}