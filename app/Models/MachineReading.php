<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Satu angka Q'ty per jam dari Production Report, disimpan sekali per mesin + part.
 *
 * @property int $id
 * @property string $machine_key
 * @property string $reading_key
 * @property Carbon $read_at
 * @property int $qty
 * @property bool $is_hourly
 * @property bool $is_anchor
 * @property string $machine_name
 * @property string $part_no
 * @property string|null $operator
 * @property string|null $batch_no
 */
class MachineReading extends Model
{
    /** Angka per jam yang lebih lama dari ini dihapus otomatis saat import diterapkan. */
    public const KEEP_MONTHS = 3;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'read_at' => 'datetime',
            'qty' => 'integer',
            'is_hourly' => 'boolean',
            'is_anchor' => 'boolean',
        ];
    }

    /** Bentuk ringkas untuk ProductionCycle. */
    public function toReading(): array
    {
        return [
            'id' => $this->id,
            'reading_key' => $this->reading_key,
            'machine_key' => $this->machine_key,
            'machine_name' => $this->machine_name,
            'part_no' => $this->part_no,
            'at' => $this->read_at->format('Y-m-d H:i:s'),
            'qty' => $this->qty,
            'hourly' => $this->is_hourly,
            'anchor' => $this->is_anchor,
            'operator' => $this->operator,
            'batch_no' => $this->batch_no,
        ];
    }
}
