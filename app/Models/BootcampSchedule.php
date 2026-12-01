<?php

namespace App\Models;

use Carbon\Carbon;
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
            ->with(['class.subject.courses', 'class.staffs', 'class.sessions', 'sessions']);
    }

    public function joins()
    {
        return $this->hasMany(BootcampClassJoin::class, 'bootcamp_schedule_id');
    }

    /**
     * Build consistent display metadata & mirrored join link from a MasterClass schedule.
     */
    public static function extractScheduleMeta(ClassSchedule $sched): array
    {
        $cls = $sched->class;
        $subject = $cls?->subject;
        $courseTitle = $subject?->courses?->first()?->title;
        $label = $courseTitle && $subject
            ? "{$courseTitle} — {$subject->name}"
            : ($subject?->name ?: ($cls?->title ?: 'Mirrored Schedule'));

        $joinLink = '';
        $schedSession = ($sched->sessions ?? collect())
            ->filter(fn ($s) => ($s->status ?? '') !== 'cancelled' && (!empty($s->class_link) || !empty($s->zoom_join_url)))
            ->sortByDesc('session_date')
            ->first();

        if ($schedSession) {
            $joinLink = (string) ($schedSession->zoom_join_url ?: $schedSession->class_link);
        }
        if ($joinLink === '' && $cls) {
            $joinLink = (string) ($cls->zoom_join_url ?: ($cls->class_link ?? ''));
        }
        if ($joinLink === '' && $cls?->sessions) {
            $fallbackSession = $cls->sessions
                ->filter(fn ($s) => ($s->status ?? '') !== 'cancelled' && (!empty($s->class_link) || !empty($s->zoom_join_url)))
                ->sortByDesc('session_date')
                ->first();
            if ($fallbackSession) {
                $joinLink = (string) ($fallbackSession->zoom_join_url ?: $fallbackSession->class_link);
            }
        }

        $tutor = $cls?->staffs?->first(function ($s) {
            $role = strtolower((string) ($s->pivot->role ?? $s->role ?? ''));
            return in_array($role, ['lead', 'tutor', 'instructor'], true);
        }) ?: $cls?->staffs?->first();

        $tutorName = $tutor
            ? trim(($tutor->firstname ?? '') . ' ' . ($tutor->surname ?? ''))
            : 'Assigned Tutor';
        if ($tutorName === '') {
            $tutorName = 'Assigned Tutor';
        }

        $dayLabel = $sched->day_of_week ? ucfirst((string) $sched->day_of_week) : '';
        $startLabel = $sched->start_time ? Carbon::parse($sched->start_time)->format('g:i A') : '';
        $endLabel = $sched->end_time ? Carbon::parse($sched->end_time)->format('g:i A') : '';
        $timeRange = trim($startLabel . ($endLabel ? " - {$endLabel}" : ''));
        $scheduleText = trim($dayLabel . ($timeRange ? " • {$timeRange}" : '')) ?: 'Flexible Schedule';

        return [
            'class_schedule_id' => (int) $sched->id,
            'class_id' => $cls?->id,
            'subject_id' => $cls?->subject_id,
            'label' => $label,
            'exam_tag' => $courseTitle ? strtoupper((string) $courseTitle) : 'MASTERCLASS',
            'class_title' => (string) ($cls?->title ?: $label),
            'tutor_name' => $tutorName,
            'day_of_week' => $sched->day_of_week,
            'start_time' => $sched->start_time,
            'end_time' => $sched->end_time,
            'schedule_text' => $scheduleText,
            'join_link' => trim($joinLink),
            'subject' => $subject,
        ];
    }
}
