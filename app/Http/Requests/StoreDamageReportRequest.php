<?php

namespace App\Http\Requests;

use App\Enums\DamageAction;
use App\Enums\DamageReason;
use App\Http\Requests\Concerns\IndonesianMessages;
use App\Models\ToolStation;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class StoreDamageReportRequest extends FormRequest
{
    use IndonesianMessages {
        messages as indonesianMessages;
    }

    public const MAX_SHOT_COUNT = 1_000_000_000;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * PIC melapor atas nama akunnya sendiri → nama operator diambil dari akun, bukan dari input.
     * Admin boleh mengisi nama operator lain (melapor atas nama operator).
     */
    protected function prepareForValidation(): void
    {
        $user = $this->user();

        if ($user && ! $user->isAdmin()) {
            $this->merge(['operator_name' => $user->name]);
        }
    }

    public function rules(): array
    {
        return [
            'tool_id' => ['required', 'integer', Rule::exists('tools_inventory', 'id')],
            'operator_name' => ['required', 'string', 'max:100'],
            'shift' => ['required', 'integer', Rule::in([1, 2, 3])],
            'qty_replaced' => ['required', 'integer', 'min:1', 'max:1000'],
            // "Count belum dibawa" hanya untuk ganti baru; angka diisi belakangan dari riwayat laporan.
            'count_pending' => ['boolean', Rule::prohibitedIf(fn (): bool => $this->boolean('count_pending')
                && $this->input('action') !== DamageAction::ReplaceNew->value)],
            // Multi-station: Ganti Baru wajib memilih station yang diganti (tool 1 station: otomatis).
            'station_ids' => [
                Rule::excludeIf(fn (): bool => $this->input('action') !== DamageAction::ReplaceNew->value),
                Rule::requiredIf(fn (): bool => $this->stationCount() > 1),
                'nullable', 'array',
            ],
            'station_ids.*' => [
                'integer', 'distinct',
                Rule::exists('tool_stations', 'id')->where('tool_id', $this->integer('tool_id')),
            ],
            // Station yang diganti belum dilacak: count tool lama boleh kosong (laporan ini hanya mengaktifkan life).
            'actual_shot_count' => [
                Rule::excludeIf(fn (): bool => $this->boolean('count_pending')),
                Rule::requiredIf(fn (): bool => $this->toolIsTracked()),
                'nullable', 'integer', 'min:0', 'max:'.self::MAX_SHOT_COUNT,
            ],
            // Laporan terlambat: waktu tool benar-benar diganti (kosong = sekarang).
            'replaced_at' => [
                Rule::excludeIf(fn (): bool => $this->input('action') !== DamageAction::ReplaceNew->value),
                'nullable', 'date_format:Y-m-d\TH:i', 'before_or_equal:now',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    $lastReset = $this->lastReplacementAt();

                    if ($lastReset !== null && Carbon::parse($value)->lessThanOrEqualTo($lastReset)) {
                        $fail('Waktu penggantian harus setelah penggantian terakhir tool ini ('.$lastReset->format('d/m/Y H:i').').');
                    }
                },
            ],
            'damage_reason' => ['required', Rule::enum(DamageReason::class)],
            'action' => ['required', Rule::enum(DamageAction::class)],
            'notes' => [
                'required_if:damage_reason,OTHERS',
                'nullable',
                'string',
                'max:1000',
            ],
        ];
    }

    /** Minimal satu station yang diganti (atau semua station bila tidak dipilih) sudah dilacak. */
    private function toolIsTracked(): bool
    {
        $stationIds = array_filter(array_map('intval', (array) $this->input('station_ids', [])));

        return ToolStation::query()
            ->where('tool_id', $this->integer('tool_id'))
            ->when($stationIds !== [], fn ($query) => $query->whereIn('id', $stationIds))
            ->whereNotNull('life_started_at')
            ->exists();
    }

    /** Awal siklus terbaru di antara station yang diganti. */
    private function lastReplacementAt(): ?Carbon
    {
        $stationIds = array_filter(array_map('intval', (array) $this->input('station_ids', [])));
        $last = ToolStation::query()
            ->where('tool_id', $this->integer('tool_id'))
            ->when($stationIds !== [], fn ($query) => $query->whereIn('id', $stationIds))
            ->max('life_started_at');

        return $last === null ? null : Carbon::parse($last);
    }

    private function stationCount(): int
    {
        return ToolStation::query()->where('tool_id', $this->integer('tool_id'))->count();
    }

    public function messages(): array
    {
        return [
            ...$this->indonesianMessages(),
            'replaced_at.before_or_equal' => 'Waktu penggantian tidak boleh melewati jam sekarang.',
            'count_pending.prohibited' => '"Count belum dibawa" hanya bisa dipilih untuk tindakan Ganti Baru.',
            'station_ids.required' => 'Pilih station mana yang diganti.',
            'station_ids.*.exists' => 'Station tidak ditemukan pada tool ini.',
            'notes.required_if' => 'Catatan wajib diisi jika alasan kerusakan adalah Others.',
        ];
    }

    public function attributes(): array
    {
        return [
            'tool_id' => 'Item tooling',
            'station_ids' => 'Station yang diganti',
            'operator_name' => 'Nama operator',
            'shift' => 'Shift',
            'qty_replaced' => 'Qty diganti',
            'actual_shot_count' => 'Aktual shot count',
            'count_pending' => 'Count belum dibawa',
            'replaced_at' => 'Waktu penggantian',
            'damage_reason' => 'Alasan kerusakan',
            'action' => 'Tindakan',
            'notes' => 'Catatan',
        ];
    }
}
