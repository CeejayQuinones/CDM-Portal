<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GradeMidtermResult extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['breakdown' => 'array'];
    }

    public function submission()
    {
        return $this->belongsTo(GradeMidtermSubmission::class, 'grade_midterm_submission_id');
    }
}
