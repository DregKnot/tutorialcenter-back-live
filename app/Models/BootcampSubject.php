<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BootcampSubject extends Model
{
    protected $table = 'bootcamp_subjects';

    protected $fillable = [
        'subject_id',
        'day_of_week',
        'custom_label',
        'display_order',
        'join_token',
    ];

    protected $casts = [
        'subject_id' => 'integer',
        'display_order' => 'integer',
    ];

    protected $appends = [
        'label',
        'exam_tag',
    ];

    public function subject()
    {
        return $this->belongsTo(Subject::class, 'subject_id')->with('courses');
    }

    public function joins()
    {
        return $this->hasMany(BootcampClassJoin::class, 'bootcamp_subject_id');
    }

    public function getLabelAttribute(): string
    {
        if (!empty($this->custom_label)) {
            return $this->custom_label;
        }

        if ($this->subject) {
            $courseTitle = $this->subject->courses->first()?->title;
            return $courseTitle
                ? "{$courseTitle} — {$this->subject->name}"
                : (string) $this->subject->name;
        }

        return 'Bootcamp Subject';
    }

    public function getExamTagAttribute(): string
    {
        if ($this->subject && $this->subject->courses->isNotEmpty()) {
            return strtoupper((string) $this->subject->courses->first()->title);
        }

        if (!empty($this->custom_label) && str_contains(strtoupper($this->custom_label), 'JAMB')) {
            return 'JAMB';
        }

        return 'BOOTCAMP';
    }
}
