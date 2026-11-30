<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BootcampSchedule extends Model
{
    protected $table = 'bootcamp_schedules';

    protected $fillable = [
        'class_schedule_id',
        'display_order',
        'join_token',
    ];

    protected $casts = [
        'class_schedule_id' => 'integer',
        'display_order' => 'integer',
    ];

    public function classSchedule()
    {
        return $this->belongsTo(ClassSchedule::class, 'class_schedule_id')
            ->with(['class.subject.courses', 'class.staffs', 'sessions']);
    }

    public function joins()
    {
        return $this->hasMany(BootcampClassJoin::class, 'bootcamp_schedule_id');
    }
}
