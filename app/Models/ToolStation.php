<?php

namespace App\Models;

use App\Services\ToolLifeService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Station tempat tool dipasang (mis. 4#). Satu baris master bisa punya beberapa station;
 * life, aktivasi & siklus dilacak per station. life_used / life_started_at = cache.
 *
 * @property int $id
 * @property int $tool_id
 * @property string $code
 * @property int $position
 * @property int $life_used
 * @property Carbon|null $life_started_at
 */
class ToolStation extends Model
{
    protected $fillable = ['tool_id', 'code', 'position'];

    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'life_used' => 'integer',
            'life_started_at' => 'datetime',
        ];
    }

    public function tool(): BelongsTo
    {
        return $this->belongsTo(ToolsInventory::class, 'tool_id');
    }

    public function isLifeTracked(): bool
    {
        return $this->life_started_at !== null;
    }

    /** @return array<string, mixed> */
    public function lifeSummary(int $lifeTime): array
    {
        return ToolLifeService::summary($lifeTime, (int) $this->life_used, $this->isLifeTracked());
    }
}
