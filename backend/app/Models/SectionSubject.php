<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SectionSubject extends Model
{
    protected $guarded = ['id'];

    protected $attributes = ['version' => 1];

    protected $casts = [
        'published_snapshot' => 'array',
        'published_at' => 'datetime',
    ];

    public function section()
    {
        return $this->belongsTo(Section::class);
    }

    public function subject()
    {
        return $this->belongsTo(Subject::class);
    }

    public function professor()
    {
        return $this->belongsTo(Professor::class);
    }

    public function pendingProfessor()
    {
        return $this->belongsTo(Professor::class, 'pending_professor_id');
    }

    public function gradeSheet()
    {
        return $this->hasOne(GradeSheet::class);
    }

    public function meetings(): HasMany
    {
        return $this->hasMany(SectionSubjectMeeting::class)->orderBy('id');
    }
}
