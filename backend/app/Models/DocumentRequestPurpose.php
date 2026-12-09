<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DocumentRequestPurpose extends Model
{
    /** Built-in choice where the student types their own reason; always offered, never stored. */
    public const OTHERS = 'Others';

    protected $fillable = ['name', 'sort_order'];

    protected function casts(): array
    {
        return ['sort_order' => 'integer'];
    }

    /** @return list<string> Purposes a student may pick, in display order, ending with "Others". */
    public static function choices(): array
    {
        return [...static::query()->orderBy('sort_order')->orderBy('name')->pluck('name')->all(), self::OTHERS];
    }
}
