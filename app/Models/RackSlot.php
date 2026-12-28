<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RackSlot extends Model
{
    protected $fillable = [
        'slot_code',
        'zone_name',
        'row_group',
        'bay_group',
        'slot_number',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'slot_number' => 'integer',
        ];
    }

    public function boxes(): HasMany
    {
        return $this->hasMany(StorageBox::class, 'rack_slot_id')
            ->where('status', 'active')
            ->orderBy('sub_index')
            ->orderBy('id');
    }

    public function refreshOccupancy(): void
    {
        $hasBoxes = $this->boxes()->exists();
        $newStatus = $hasBoxes ? 'occupied' : 'free';

        if ($this->status !== $newStatus) {
            $this->update(['status' => $newStatus]);
        }
    }
}