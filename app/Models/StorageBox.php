<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StorageBox extends Model
{
    protected $fillable = [
        'qr_token',
        'layout_key',
        'rack_slot_id',
        'sub_index',
        'part_label',
        'short_label',
        'qty_box',
        'slot_qty_spec',
        'status',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'sub_index' => 'integer',
            'qty_box' => 'integer',
        ];
    }

    public function rackSlot(): BelongsTo
    {
        return $this->belongsTo(RackSlot::class, 'rack_slot_id');
    }

    public function tools(): BelongsToMany
    {
        return $this->belongsToMany(ToolsInventory::class, 'storage_box_tool', 'storage_box_id', 'tool_id')
            ->withTimestamps()
            ->orderByRaw('COALESCE(tools_inventory.no, 2147483647)')
            ->orderBy('tools_inventory.id');
    }

    public function relayoutLogs(): HasMany
    {
        return $this->hasMany(RackRelayoutLog::class, 'storage_box_id')->latest();
    }
}