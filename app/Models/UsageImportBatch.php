<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Satu kali upload Machine Result yang diterapkan. Nama tampil: "Batch {seq} {Category}",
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

    /**
     * Kolom Category bisa berbeda per baris → gabungan unik, huruf awal kapital ("COLLAR" → "Collar").
     *
     * @param  iterable<string|null>  $categories
     */
    public static function categoryLabel(iterable $categories): ?string
    {
        $names = [];

        foreach ($categories as $category) {
            $category = trim((string) $category);

            if ($category !== '') {
                $names[mb_strtolower($category)] ??= mb_convert_case(mb_strtolower($category), MB_CASE_TITLE);
            }
        }

        return $names === [] ? null : mb_substr(implode(', ', $names), 0, 120);
    }
}
