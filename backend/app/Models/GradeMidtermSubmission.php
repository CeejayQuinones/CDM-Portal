<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Immutable snapshot of one Midterm grade submission (separate from final grade submissions). */
class GradeMidtermSubmission extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['submitted_at' => 'datetime', 'configuration' => 'array'];
    }

    public function gradeSheet()
    {
        return $this->belongsTo(GradeSheet::class);
    }

    public function results()
    {
        return $this->hasMany(GradeMidtermResult::class);
    }
}
