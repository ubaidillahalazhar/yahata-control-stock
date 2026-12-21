<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Rekap bulanan satu tool dari Excel master (catatan saja, tidak mengubah stok).
 * Total, Ending Book, dan Diff dihitung di sini, tidak diambil dari rumus Excel.
 *
 * @property int $id
 * @property int $tool_id
 * @property Carbon $period
 * @property int|null $beginning_book
 * @property array<int, int> $in_daily tanggal => qty
 * @property array<int, int> $out_daily tanggal => qty
 * @property int $ending_actual
 * @property string|null $remark
 * @property string $reference_no
 */
class ToolMonthlyRecord extends Model
{
    protected $fillable = [
        'tool_id', 'period', 'beginning_book', 'in_daily', 'out_daily', 'ending_actual', 'remark', 'reference_no',
    ];

    protected function casts(): array
    {
        return [
            'period' => 'date',
            'beginning_book' => 'integer',
            'in_daily' => 'array',
            'out_daily' => 'array',
            'ending_actual' => 'integer',
        ];
    }

    public function tool(): BelongsTo
    {
        return $this->belongsTo(ToolsInventory::class, 'tool_id');
    }

    public function totalIn(): int
    {
        return (int) array_sum($this->in_daily);
    }

    public function totalOut(): int
    {
        return (int) array_sum($this->out_daily);
    }

    /** Beginning Book + IN - OUT; null bila Beginning Book kosong di Excel. */
    public function endingBook(): ?int
    {
        return $this->beginning_book === null ? null : $this->beginning_book + $this->totalIn() - $this->totalOut();
    }

    /** Ending Actual - Ending Book. */
    public function diff(): ?int
    {
        $endingBook = $this->endingBook();

        return $endingBook === null ? null : $this->ending_actual - $endingBook;
    }
}
