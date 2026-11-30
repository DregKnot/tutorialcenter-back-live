<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BootcampClassJoin extends Model
{
    protected $table = 'bootcamp_class_joins';

    protected $fillable = [
        'bootcamp_schedule_id',
        'join_date',
        'identity_key',
        'participant_id',
        'visitor_id',
        'phone_normalized',
        'full_name',
        'click_count',
        'first_joined_at',
        'last_joined_at',
        'ip_address',
        'user_agent',
    ];

    protected $casts = [
        'bootcamp_schedule_id' => 'integer',
        'participant_id' => 'integer',
        'join_date' => 'date',
        'click_count' => 'integer',
        'first_joined_at' => 'datetime',
        'last_joined_at' => 'datetime',
    ];

    protected $appends = [
        'rejoin_count',
    ];

    public function getRejoinCountAttribute(): int
    {
        return max(0, ((int) $this->click_count) - 1);
    }

    public function bootcampSchedule()
    {
        return $this->belongsTo(BootcampSchedule::class, 'bootcamp_schedule_id');
    }

    public function participant()
    {
        return $this->belongsTo(BootcampParticipant::class, 'participant_id');
    }
}
