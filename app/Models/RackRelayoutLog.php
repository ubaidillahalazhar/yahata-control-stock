<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RackRelayoutLog extends Model
{
    protected $fillable = [
        'storage_box_id',
        'action',
        'from_slot_code',
        'to_slot_code',
        'from_zone',
        'to_zone',
        'reason',
        'user_id',
    ];

    public function box(): BelongsTo
    {
        return $this->belongsTo(StorageBox::class, 'storage_box_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}