<?php

namespace App\Http\Controllers;

use App\Http\Resources\ToolingResource;
use App\Models\DamageReport;
use App\Models\StockTransaction;
use App\Models\StorageBox;
use App\Models\ToolsInventory;
use App\Models\ToolUsageLog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class QrResolverController extends Controller
{
    public function show(Request $request, string $token): Response|RedirectResponse
    {
        $normalized = strtoupper(trim($token));

        if ($normalized !== $token) {
            return redirect()->route('qr.show', ['token' => $normalized]);
        }

        $box = StorageBox::query()
            ->with(['rackSlot', 'tools.stations'])
            ->whereRaw('UPPER(qr_token) = ?', [$normalized])
            ->first();

        if ($box) {
            $tools = $box->tools;
            $toolIds = $tools->pluck('id')->all();

            return Inertia::render('Qr/Show', [
                'kind' => 'box',
                'token' => $box->qr_token,
                'box' => [
                    'id' => $box->id,
                    'qr_token' => $box->qr_token,
                    'part_label' => $box->part_label,
                    'short_label' => $box->short_label,
                    'qty_box' => $box->qty_box,
                    'slot_qty_spec' => $box->slot_qty_spec,
                    'slot_code' => $box->rackSlot?->slot_code ?? 'Belum ditempatkan',
                    'zone_name' => $box->rackSlot?->zone_name ?? '—',
                    'bay_group' => $box->rackSlot?->bay_group ?? '—',
                    'notes' => $box->notes,
                ],
                'tools' => ToolingResource::collection($tools)->resolve($request),
                'history' => $this->loadHistory($toolIds),
            ]);
        }

        $tool = ToolsInventory::query()
            ->with(['stations', 'storageBoxes.rackSlot'])
            ->whereRaw('UPPER(qr_token) = ?', [$normalized])
            ->firstOrFail();

        $primaryBox = $tool->storageBoxes->first();

        return Inertia::render('Qr/Show', [
            'kind' => 'tool',
            'token' => $tool->qr_token,
            'box' => $primaryBox ? [
                'id' => $primaryBox->id,
                'qr_token' => $primaryBox->qr_token,
                'part_label' => $primaryBox->part_label,
                'short_label' => $primaryBox->short_label,
                'qty_box' => $primaryBox->qty_box,
                'slot_qty_spec' => $primaryBox->slot_qty_spec,
                'slot_code' => $primaryBox->rackSlot?->slot_code ?? $tool->rack_location ?? '—',
                'zone_name' => $primaryBox->rackSlot?->zone_name ?? '—',
                'bay_group' => $primaryBox->rackSlot?->bay_group ?? '—',
                'notes' => $primaryBox->notes,
            ] : null,
            'tools' => ToolingResource::collection(collect([$tool]))->resolve($request),
            'history' => $this->loadHistory([$tool->id]),
        ]);
    }

    /**
     * @param  list<int>  $toolIds
     * @return array{transactions: list<array<string, mixed>>, damages: list<array<string, mixed>>, usages: list<array<string, mixed>>}
     */
    private function loadHistory(array $toolIds): array
    {
        if (empty($toolIds)) {
            return ['transactions' => [], 'damages' => [], 'usages' => []];
        }

        $enumLabel = static function (mixed $enum): string {
            if ($enum === null) {
                return '—';
            }
            if (is_object($enum)) {
                if (method_exists($enum, 'label')) {
                    return (string) $enum->label();
                }

                return (string) ($enum->value ?? $enum->name);
            }

            return (string) $enum;
        };

        $transactions = StockTransaction::query()
            ->with('tool:id,tools_name_yes')
            ->whereIn('tool_id', $toolIds)
            ->orderByDesc('transaction_date')
            ->orderByDesc('id')
            ->limit(20)
            ->get()
            ->map(fn (StockTransaction $tx) => [
                'id' => $tx->id,
                'date' => ($tx->transaction_date ?? $tx->created_at)?->format('d/m/Y'),
                'type' => is_object($tx->type) ? ($tx->type->value ?? $tx->type->name) : (string) $tx->type,
                'type_label' => $enumLabel($tx->type),
                'tool_name' => $tx->tool?->tools_name_yes ?? '—',
                'qty_change' => $tx->qty_change,
                'stock_before' => $tx->stock_before,
                'stock_after' => $tx->stock_after,
                'pic_name' => $tx->pic_name ?? '—',
                'reference_no' => $tx->reference_no,
                'notes' => $tx->notes,
            ])
            ->all();

        $damages = DamageReport::query()
            ->with('tool:id,tools_name_yes')
            ->whereIn('tool_id', $toolIds)
            ->orderByDesc('reported_at')
            ->limit(15)
            ->get()
            ->map(fn (DamageReport $dr) => [
                'id' => $dr->id,
                'report_no' => $dr->report_no ?? "#{$dr->id}",
                'date' => $dr->reported_at?->format('d/m/Y H:i'),
                'tool_name' => $dr->tool?->tools_name_yes ?? '—',
                'operator_name' => $dr->operator_name,
                'shift' => $dr->shift,
                'qty_replaced' => $dr->qty_replaced,
                'reason' => $enumLabel($dr->damage_reason),
                'action' => $enumLabel($dr->action),
                'stock_after' => $dr->stock_after,
                'count_pending' => $dr->count_pending,
                'notes' => $dr->notes,
            ])
            ->all();

        $usages = ToolUsageLog::query()
            ->with('tool:id,tools_name_yes')
            ->whereIn('tool_id', $toolIds)
            ->active()
            ->orderByDesc('usage_date')
            ->orderByDesc('id')
            ->limit(15)
            ->get()
            ->map(fn (ToolUsageLog $ul) => [
                'id' => $ul->id,
                'date' => $ul->usage_date?->format('d/m/Y'),
                'tool_name' => $ul->tool?->tools_name_yes ?? '—',
                'type_label' => $enumLabel($ul->type),
                'qty' => $ul->qty,
                'life_used_after' => $ul->life_used_after,
                'pic_name' => $ul->pic_name,
                'notes' => $ul->notes,
            ])
            ->all();

        return [
            'transactions' => $transactions,
            'damages' => $damages,
            'usages' => $usages,
        ];
    }
}