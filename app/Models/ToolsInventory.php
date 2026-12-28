<?php

namespace App\Models;

use App\Services\ToolingCalculatorService;
use App\Services\ToolLifeService;
use App\Services\ToolStationService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Master tooling (1 baris sheet "control stock").
 *
 * @property int $id
 * @property int|null $no
 * @property string|null $customer
 * @property string|null $machine_name
 * @property string|null $step
 * @property string $tools_name
 * @property string|null $yes_name
 * @property string|null $part_name
 * @property string $tools_name_yes
 * @property string|null $rack_location
 * @property string|null $qr_token
 * @property string|null $part_no
 * @property int $current_stock
 * @property int $life_time
 * @property int $life_used Cache total pemakaian sejak reset terakhir (lihat ToolLifeService)
 * @property ?Carbon $life_started_at Awal siklus sekarang; null = belum dilacak
 * @property array<int, float> $forecasts
 * @property array<int, string|null>|null $forecast_months
 * @property int $lead_time_days
 * @property string|null $supplier_name
 * @property float|null $price
 */
class ToolsInventory extends Model
{
    use HasFactory;

    protected $table = 'tools_inventory';

    protected $fillable = [
        'no',
        'customer',
        'machine_name',
        'step',
        'tools_name',
        'yes_name',
        'part_name',
        'tools_name_yes',
        'rack_location',
        'qr_token',
        'part_no',
        'current_stock',
        'life_time',
        'forecasts',
        'forecast_months',
        'lead_time_days',
        'supplier_name',
        'price',
    ];

    /** Cache hasil kalkulasi per instance (direset setiap kali model disimpan). */
    protected ?array $calculationCache = null;

    protected function casts(): array
    {
        return [
            'no' => 'integer',
            'current_stock' => 'integer',
            'life_time' => 'integer',
            'life_used' => 'integer',
            'life_started_at' => 'datetime',
            'stations_customized' => 'boolean',
            'lead_time_days' => 'integer',
            'price' => 'float',
            'forecasts' => 'array',
            'forecast_months' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::saved(static function (self $tool): void {
            $tool->calculationCache = null;
        });

        // Station otomatis dari kolom Step (import master memakai ToolStationService::sync()).
        static::created(static function (self $tool): void {
            ToolStationService::ensure($tool);
        });
    }

    /**
     * Hasil 11 rumus Excel untuk item ini (lihat ToolingCalculatorService).
     */
    public function calculation(): array
    {
        return $this->calculationCache ??= app(ToolingCalculatorService::class)->forTool($this);
    }

    /**
     * Ringkasan life time: terpakai, sisa, persentase, warna & Status Life.
     *
     * @return array{life_tracked: bool, life_used: int, life_remaining: int, life_over: int, life_usage_percent: float, life_level: string, life_status: string}
     */
    public function lifeSummary(): array
    {
        return ToolLifeService::summary((int) $this->life_time, (int) $this->life_used, $this->isLifeTracked());
    }

    /** Life baru dilacak setelah tool diganti lewat form (atau diaktifkan manual oleh admin). */
    public function isLifeTracked(): bool
    {
        return $this->life_started_at !== null;
    }

    /** Station tempat tool dipasang (min. 1); life dilacak per station. */
    public function stations(): HasMany
    {
        return $this->hasMany(ToolStation::class, 'tool_id')->orderBy('position')->orderBy('id');
    }

    /** Rekap bulanan dari Excel master (catatan saja, tidak mengubah stok). */
    public function monthlyRecords(): HasMany
    {
        return $this->hasMany(ToolMonthlyRecord::class, 'tool_id')->orderByDesc('period');
    }

    public function usageLogs(): HasMany
    {
        return $this->hasMany(ToolUsageLog::class, 'tool_id');
    }

    public function stockTransactions(): HasMany
    {
        return $this->hasMany(StockTransaction::class, 'tool_id');
    }

    public function damageReports(): HasMany
    {
        return $this->hasMany(DamageReport::class, 'tool_id');
    }

    /** Box/wadah QR yang memuat item tooling ini (relasi many-to-many). */
    public function storageBoxes(): BelongsToMany
    {
        return $this->belongsToMany(StorageBox::class, 'storage_box_tool', 'tool_id', 'storage_box_id')
            ->withTimestamps();
    }

    /** Pastikan token QR pendek unik (TL-xxxx) tersedia untuk item ini. */
    public function ensureQrToken(): string
    {
        if (! $this->qr_token) {
            $this->qr_token = sprintf('TL-%04d', $this->id);
            $this->saveQuietly();
        }

        return $this->qr_token;
    }

    /**
     * Urut sesuai kolom "no" pada Excel.
     */
    public function scopeOrdered(Builder $query): void
    {
        $query->orderByRaw('COALESCE(no, 2147483647)')->orderBy('id');
    }
}