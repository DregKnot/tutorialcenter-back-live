<?php

namespace App\Models;

use Laravel\Sanctum\HasApiTokens;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Notifiable;
use Illuminate\Database\Eloquent\SoftDeletes;

class Student extends Model
{
    use SoftDeletes, Notifiable, HasApiTokens;

    protected $fillable = [
        'firstname',
        'surname',
        'email',
        'tel',
        'password',
        'gender',
        'profile_picture',
        'date_of_birth',
        'email_verified_at',
        'tel_verified_at',
        'location',
        'address',
        'department',
    ];

    protected $hidden = [
        'password'
    ];

    protected $casts = [
        // 'password' => 'hashed',
        'date_of_birth' => 'date',
        'email_verified_at' => 'datetime',
        'tel_verified_at' => 'datetime',
    ];

    // Each student can have one email verification record
    public function emailVerification()
    {
        return $this->morphOne(EmailVerification::class, 'verifiable');
    }

    // Each student can have many course enrollments
    public function courseEnrollments()
    {
        return $this->hasMany(CoursesEnrollment::class, 'student_id');
    }

    // Each student can have many subject enrollments
    public function subjectEnrollments()
    {
        return $this->hasMany(SubjectsEnrollment::class, 'student_id');
    }

    // Each student can have many assessment submissions
    public function assessments()
    {
        return $this->hasMany(AssessmentSubmission::class, 'student_id');
    }

    // Each student can have many payments
    public function payments()
    {
        return $this->hasMany(Payment::class, 'student_id');
    }

    // Each student can have many attendances
    public function attendances()
    {
        return $this->hasMany(ClassAttendance::class, 'student_id');
    }

    // Each student can have many class recording views
    public function recordingViews()
    {
        return $this->hasMany(ClassSessionView::class, 'student_id');
    }

    public function advisors()
    {
        return $this->belongsToMany(Staff::class, 'student_advisors')
            ->withPivot(['role', 'assigned_at'])
            ->withTimestamps();
    }

    public function guardians()
    {
        return $this->belongsToMany(
            Guardian::class,
            'guardian_students',
            'student_id',
            'guardian_id'
        )
            ->using(GuardianStudent::class)
            ->withPivot('relationship')
            ->withTimestamps();
    }
    public function guardian()
    {
        return $this->hasOneThrough(
            Guardian::class,
            GuardianStudent::class,
            'student_id',
            'id',
            'id',
            'guardian_id'
        );
    }


    public function enrolledInSubject($subjectId): bool
    {
        return $this->subjectEnrollments()
            ->where('subject_id', $subjectId)
            ->exists();
    }


    public function examAttempts()
    {
        return $this->hasMany(ExamAttempt::class);
    }

    public function achievements()
    {
        return $this->hasMany(StudentAchievement::class);
    }

    public function achievementProgress()
    {
        return $this->hasMany(StudentAchievementProgress::class);
    }

    public function examQuestionInteractions()
    {
        return $this->hasMany(ExamQuestionInteraction::class);
    }

    public function examActivitySessions()
    {
        return $this->hasMany(ExamAttemptActivitySession::class);
    }

    public function examActivityHeartbeats()
    {
        return $this->hasMany(ExamActivityHeartbeat::class);
    }

    public function subjectTrials()
    {
        return $this->hasMany(StudentSubjectTrial::class);
    }

    public function hasActiveCourseSubscription($courseId): bool
    {
        if (!$courseId) {
            return false;
        }

        return $this->courseEnrollments()
            ->where('course_id', $courseId)
            ->where('status', 'active')
            ->get()
            ->contains(fn (CoursesEnrollment $enrollment) => $enrollment->isActive());
    }

    public function canAccessExam($examYearId): bool
    {
        $examYear = ExamYear::with([
            'examBody.course',
            'subject',
        ])->find($examYearId);

        if (!$examYear || !$examYear->examBody) {
            return false;
        }

        $courseId = $examYear->examBody->course_id;
        if (!$this->hasActiveCourseSubscription($courseId)) {
            return false;
        }

        if ($this->enrolledInSubject($examYear->subject_id)) {
            return true;
        }

        // Handle duplicate same-name subjects within the same active enrolled course
        $targetName = strtolower(trim((string) ($examYear->subject?->name ?? '')));
        if ($targetName === '') {
            return false;
        }

        return $this->courseEnrollments()
            ->where('course_id', $courseId)
            ->where('status', 'active')
            ->with('subjects.subject')
            ->get()
            ->filter(fn (CoursesEnrollment $enrollment) => $enrollment->isActive())
            ->contains(function (CoursesEnrollment $enrollment) use ($targetName) {
                return $enrollment->subjects->contains(function ($subEnrollment) use ($targetName) {
                    return strtolower(trim((string) ($subEnrollment->subject?->name ?? ''))) === $targetName;
                });
            });
    }

    // Each student can have many feedbacks
    public function feedbacks()
    {
        return $this->morphMany(
            Feedback::class,
            'feedbacker'
        );
    }

    
    public function supportTickets()
    {
        return $this->morphMany(
            SupportTicket::class,
            'requester'
        );
    }

    public function supportMessages()
    {
        return $this->morphMany(
            SupportTicketMessage::class,
            'sender'
        );
    }

    /**
     * Accessor for phone (maps to database column 'tel')
     */
    public function getPhoneAttribute(): ?string
    {
        return $this->tel;
    }

    /**
     * Accessor for phone_number (maps to database column 'tel')
     */
    public function getPhoneNumberAttribute(): ?string
    {
        return $this->tel;
    }

    public function privateClassEnrollments()
    {
        return $this->hasMany(PrivateClassEnrollment::class, 'student_id');
    }

    public function privateClasses()
    {
        return $this->hasMany(Classes::class, 'private_student_id');
    }
}
