<?php

namespace App\Http\Controllers;

use App\Enums\UsageType;
use App\Http\Requests\CancelToolUsageRequest;
use App\Http\Requests\CorrectToolUsageRequest;
use App\Http\Requests\StoreToolUsageRequest;
use App\Http\Resources\ToolingResource;
use App\Http\Resources\ToolUsageLogResource;
use App\Models\MachineReading;
use App\Models\ToolsInventory;
use App\Models\ToolUsageLog;
use App\Models\UsageImportBatch;
use App\Services\ToolLifeService;
use App\Services\UsageAnomalyService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Pemakaian Life Time (Day) — input pemakaian harian (tanggal acak, 1 baris = 1 input).
 */
class ToolUsageController extends Controller
{
    public function __construct(private readonly ToolLifeService $life) {}

    public function index(Request $request): Response
    {
        $filters = array_filter($request->validate([
            'tool_id' => ['nullable', 'integer'],
            'batch' => ['nullable', 'string', 'max:40'],
            // Day start – Day end (Day end kosong = sampai hari ini).
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'sort' => ['nullable', Rule::in(['asc', 'desc'])],
            // Ganti Tool (RESET) tidak tampil di sini → lihat Riwayat Kerusakan / detail tool.
            'type' => ['nullable', Rule::in([UsageType::Usage->value, UsageType::Adjust->value])],
            'state' => ['nullable', Rule::in(['active', 'cancelled', 'check'])],
        ], [
            'to.after_or_equal' => 'Day end tidak boleh sebelum Day start.',
        ]), fn ($value): bool => $value !== null && $value !== '');

        // Urutan tanggal: terbaru dulu (default) atau terlama dulu.
        $direction = ($filters['sort'] ?? 'desc') === 'asc' ? 'asc' : 'desc';

        $logs = ToolUsageLog::query()
            ->with(['tool:id,tools_name_yes,tools_name,machine_name,life_time', 'corrects:id,usage_date,qty', 'importBatch'])
            ->where('type', '!=', UsageType::Reset->value)
            ->filter($filters)
            ->orderBy('usage_date', $direction)
            ->orderByRaw('COALESCE(usage_at, usage_date) '.$direction)
            ->orderBy('id', $direction)
            ->paginate(25)
            ->withQueryString();

        $total = ToolUsageLog::query()
            ->filter([...$filters, 'state' => 'active', 'type' => UsageType::Usage->value])
            ->selectRaw('COUNT(*) AS total_rows, COALESCE(SUM(qty), 0) AS total_qty')
            ->first();

        return Inertia::render('ToolUsages/Index', [
            'tools' => ToolingResource::collection(ToolsInventory::query()->ordered()->get())->resolve(),
            'logs' => ToolUsageLogResource::collection($logs)->response()->getData(true),
            'filters' => (object) $filters,
            'batches' => UsageImportBatch::query()->orderByDesc('id')->get()
                ->map(fn (UsageImportBatch $batch): array => [
                    'value' => $batch->batch_no,
                    'label' => $batch->label(),
                    'created_at_display' => $batch->created_at?->format('d/m/Y H:i'),
                ])->all(),
            'totals' => [
                'rows' => (int) $total?->getAttribute('total_rows'),
                'qty' => (int) $total?->getAttribute('total_qty'),
            ],
            'changeWindowHours' => ToolUsageLog::PIC_CHANGE_WINDOW_HOURS,
        ]);
    }

    public function store(StoreToolUsageRequest $request): RedirectResponse
    {
        // Pemakaian hanya dicatat untuk tool yang life-nya sudah aktif.
        ToolLifeService::assertCanRecord((int) $request->validated('tool_id'), $request->validated('usage_date'));

        UsageAnomalyService::assertConfirmed(
            (int) $request->validated('tool_id'),
            (int) $request->validated('qty'),
            $request->boolean('confirm_unusual'),
        );

        $log = $this->life->recordUsage(
            toolId: (int) $request->validated('tool_id'),
            usageDate: $request->validated('usage_date'),
            qty: (int) $request->validated('qty'),
            picName: $request->validated('pic_name'),
            notes: $request->validated('notes'),
        );

        return back()->with('success', $this->message($log, sprintf('Pemakaian %s pcs tercatat', number_format($log->qty, 0, ',', '.'))));
    }

    /**
     * Admin: aktifkan life tool (belum dilacak) atau mulai siklus baru secara manual.
     * Penggantian di lapangan tetap lewat form kerusakan; ini untuk tool baru / setelah opname.
     */
    public function reset(StoreToolUsageRequest $request, ToolsInventory $tool): RedirectResponse
    {
        $date = $request->validated('usage_date');
        $stationIds = array_map('intval', $request->validated('station_ids') ?? []);
        $stations = $tool->stations()->when($stationIds !== [], fn ($query) => $query->whereIn('id', $stationIds))->get();
        $wasTracked = $stations->contains(fn ($station): bool => $station->isLifeTracked());

        $log = $this->life->reset(
            toolId: $tool->id,
            usageDate: $date,
            picName: $request->validated('pic_name'),
            notes: $request->validated('notes') ?? ($wasTracked ? null : 'Aktivasi life manual'),
            // Hari ini → jam sekarang (angka mesin sebelum jam ini milik tool lama).
            usageAt: $date === now()->toDateString() ? now()->format('Y-m-d H:i:s') : null,
            stationIds: $stationIds === [] ? null : $stationIds,
        );

        $stationLabel = $tool->stations()->count() > 1 ? 'Station '.$stations->pluck('code')->join(', ').': ' : '';
        $message = $this->message(
            $log,
            $stationLabel.($wasTracked ? 'Siklus baru dimulai, life terpakai kembali ke 0' : 'Life mulai dilacak dari 0'),
        );

        // Tanggal mundur: angka mesin yang masih tersimpan otomatis masuk; yang lebih lama perlu upload ulang.
        if ($date < now()->subMonths(MachineReading::KEEP_MONTHS)->toDateString()) {
            $message .= sprintf(
                ' PERHATIAN: angka mesin hanya disimpan %d bulan. Upload ulang Production Report sejak %s supaya pemakaian lamanya ikut tercatat (tidak akan dobel).',
                MachineReading::KEEP_MONTHS,
                Carbon::parse($date)->format('d/m/Y'),
            );
        }

        return back()->with('success', $message);
    }

    public function cancel(CancelToolUsageRequest $request, ToolUsageLog $usage): RedirectResponse
    {
        $this->authorizeChange($request, $usage);

        $log = $this->life->cancel($usage, $request->validated('pic_name'), $request->validated('cancel_reason'));

        return back()->with('success', $this->message($log, 'Input dibatalkan'));
    }

    /**
     * Koreksi jumlah / tanggal: baris lama dibatalkan, baris baru menunjuk baris lama.
     */
    public function correct(CorrectToolUsageRequest $request, ToolUsageLog $usage): RedirectResponse
    {
        $this->authorizeChange($request, $usage);
        ToolLifeService::assertCanRecord($usage->tool_id, $request->validated('usage_date'), 'usage');

        UsageAnomalyService::assertConfirmed(
            $usage->tool_id,
            (int) $request->validated('qty'),
            $request->boolean('confirm_unusual'),
            excludeLogId: $usage->id,
        );

        $log = $this->life->correct(
            log: $usage,
            usageDate: $request->validated('usage_date'),
            qty: (int) $request->validated('qty'),
            picName: $request->validated('pic_name'),
            reason: $request->validated('reason'),
        );

        return back()->with('success', $this->message($log, sprintf(
            'Input dikoreksi: %s pcs → %s pcs',
            number_format((int) $usage->qty, 0, ',', '.'),
            number_format($log->qty, 0, ',', '.'),
        )));
    }

    /**
     * Admin: angka hasil koreksi sudah dicek dan tetap dipakai, walaupun hitungan sistem berubah.
     */
    public function markChecked(ToolUsageLog $usage): RedirectResponse
    {
        $usage->forceFill(['needs_check' => false])->save();

        return back()->with('success', 'Input ditandai sudah dicek. Angka koreksi tetap dipakai.');
    }

    /**
     * Batalkan seluruh input dari satu batch import Excel (PLT-...).
     */
    public function cancelBatch(CancelToolUsageRequest $request, string $batch): RedirectResponse
    {
        $cancelled = $this->life->cancelBatch($batch, $request->validated('pic_name'), $request->validated('cancel_reason'));

        return back()->with('success', sprintf('Batch %s dibatalkan: %d input dicoret, life time tool terkait dihitung ulang.', $batch, $cancelled));
    }

    /**
     * PIC: hanya input Pemakaian miliknya sendiri, maks. 24 jam sejak input pertama. Admin: semua.
     *
     * @throws ValidationException
     */
    private function authorizeChange(Request $request, ToolUsageLog $usage): void
    {
        if ($usage->canBeChangedBy($request->user())) {
            return;
        }

        $message = match (true) {
            $usage->isCancelled() => 'Input ini sudah dibatalkan / dikoreksi sebelumnya.',
            $usage->user_id !== $request->user()?->id || $usage->batch_no !== null || ! $usage->isCorrectable() => 'Anda hanya bisa mengubah input Pemakaian yang Anda catat sendiri. Hubungi admin untuk input ini.',
            default => sprintf(
                'Batas %d jam untuk mengubah input ini sudah lewat (sampai %s). Hubungi admin untuk koreksi.',
                ToolUsageLog::PIC_CHANGE_WINDOW_HOURS,
                $usage->changeWindowEndsAt()?->format('d/m/Y H:i'),
            ),
        };

        throw ValidationException::withMessages(['usage' => $message]);
    }

    private function message(ToolUsageLog $log, string $prefix): string
    {
        $tool = ToolsInventory::query()->findOrFail($log->tool_id);
        $life = $tool->lifeSummary();

        if (! $life['life_tracked']) {
            return sprintf('%s — %s. Life belum aktif (pemakaian baru dicatat setelah tool diganti lewat form kerusakan).', $prefix, $tool->tools_name_yes);
        }

        return sprintf(
            '%s — %s. Life terpakai %s%% (sisa %s pcs) · Status Life %s.',
            $prefix,
            $tool->tools_name_yes,
            number_format($life['life_usage_percent'], 1, ',', '.'),
            number_format($life['life_remaining'], 0, ',', '.'),
            $life['life_status'],
        );
    }
}
