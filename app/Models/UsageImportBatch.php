<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Satu kali upload Production Report (dulu Machine Result) yang diterapkan. Nama tampil: "Batch {seq} {Category}",
 * nomor urut dihitung per kategori (Batch 1 Collar, Batch 1 Bolt, Batch 2 Collar).
 *
 * @property int $id
 * @property string $batch_no
 * @property int $seq
 * @property string|null $category
 * @property string|null $file_name
 * @property Carbon|null $start_date
 * @property string|null $created_by
 * @property Carbon|null $created_at
 */
class UsageImportBatch extends Model
{
    protected $fillable = ['batch_no', 'seq', 'category', 'file_name', 'start_date', 'created_by'];

    protected function casts(): array
    {
        return [
            'seq' => 'integer',
            'start_date' => 'date',
        ];
    }

    public function label(): string
    {
        return trim('Batch '.$this->seq.' '.($this->category ?? ''));
    }

    /** Production Report tidak punya kolom Category → satu nama batch untuk semua upload. */
    public const PRODUCTION_REPORT = 'Production Report';

    /** Nomor urut berikutnya untuk kategori ini (file tanpa Category dihitung sendiri). */
    public static function nextSeq(?string $category): int
    {
        return ((int) self::query()
            ->when(
                $category === null,
                fn ($query) => $query->whereNull('category'),
                fn ($query) => $query->where('category', $category),
            )
            ->max('seq')) + 1;
    }
}
