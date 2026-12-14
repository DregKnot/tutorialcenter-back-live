<?php

namespace App\Http\Controllers;

use Carbon\Carbon;
use App\Models\Staff;
use App\Models\Course;
use App\Models\Holiday;
use App\Models\Subject;
use App\Models\Classes;
use App\Models\Student;
use App\Models\ClassStaff;
use App\Models\ClassSession;
use Illuminate\Http\Request;
use App\Models\ClassSchedule;
use App\Services\ZoomService;
use App\Models\ClassAttendance;
use App\Models\ClassSessionView;
use App\Models\CoursesEnrollment;
use App\Models\PrivateClassEnrollment;
use App\Models\Payment;
use Illuminate\Support\Str;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use App\Services\StaffNotificationService;

class ClassesController extends Controller
{

    /**
     * Store class assignments without deleting their audit rows. Restoring a
     * prior assignment must reuse its (class_id, staff_id) unique row.
     * Call while holding the class row lock in the surrounding transaction.
     */
    private function syncTeachingStaff(Classes $class, array $staffData, bool $replace = false): array
    {
        $rows = DB::table('class_staff')->where('class_id', $class->id);
        $existing = (clone $rows)->get()->keyBy('staff_id');
        $newStaffIds = [];
        $changed = false;
        $now = now();

        if ($replace) {
            $toRemove = (clone $rows)->whereNull('deleted_at');
            if ($staffData !== []) {
                $toRemove->whereNotIn('staff_id', array_keys($staffData));
            }
            $changed = $toRemove->update(['deleted_at' => $now, 'updated_at' => $now]) > 0;
        }

        foreach ($staffData as $staffId => $assignment) {
            $prior = $existing->get($staffId);
            if (!$prior) {
                DB::table('class_staff')->insert([
                    'class_id' => $class->id,
                    'staff_id' => $staffId,
                    'role' => $assignment['role'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $newStaffIds[] = $staffId;
                $changed = true;
            } elseif ($prior->deleted_at !== null || $prior->role !== $assignment['role']) {
                (clone $rows)->where('staff_id', $staffId)->update([
                    'role' => $assignment['role'],
                    'deleted_at' => null,
                    'updated_at' => $now,
                ]);
                if ($prior->deleted_at !== null) {
                    $newStaffIds[] = $staffId;
                }
                $changed = true;
            }
        }

        if ($changed) {
            $class->touch();
        }

        return $newStaffIds;
    }

    private function activeEnrollmentFilter($query, ?array $courseIds = null): void
    {
        $now = now();

        $query->where('status', 'active')
            ->where(function ($subQ) use ($now) {
                $subQ->whereNull('end_date')
                    ->orWhere('end_date', '>=', $now);
            })
            ->where(function ($payQ) {
                $payQ->whereNotNull('paid_at')
                    ->orWhereHas('payments', function ($pq) {
                        $pq->whereIn('status', ['successful', 'paid']);
                    })
                    ->orWhere(function ($unseededQ) {
                        $unseededQ->whereDoesntHave('payments')
                            ->where(function ($codeQ) {
                                $codeQ->whereNull('enrollment_code')
                                    ->orWhere(function ($nonTempQ) {
                                        $nonTempQ->where('enrollment_code', 'not like', 'TMP-%')
                                            ->where('enrollment_code', 'not like', 'TEMP%');
                                    });
                            });
                    });
            });

        if (!empty($courseIds)) {
            $query->whereIn('course_id', $courseIds);
        }
    }

    private function getEnrolledStudentsForSubject($subjectId, $classTitle = null)
    {
        if (!$subjectId) {
            return collect([]);
        }

        $normalizedTitle = strtolower(trim((string) $classTitle));
        $isOLevel = $normalizedTitle !== '' && (
            str_starts_with($normalizedTitle, 'o-level') ||
            str_starts_with($normalizedTitle, 'waec') ||
            str_starts_with($normalizedTitle, 'neco') ||
            str_starts_with($normalizedTitle, 'gce')
        );
        $isJamb = $normalizedTitle !== '' && str_starts_with($normalizedTitle, 'jamb');

        if ($isOLevel) {
            $subject = Subject::find($subjectId);
            $normSubject = $subject ? strtolower(trim((string) $subject->name)) : '';
            $variants = [];
            if ($normSubject !== '') {
                $variants[] = $normSubject;
                if ($normSubject === 'english language') {
                    $variants[] = 'english';
                } elseif ($normSubject === 'english') {
                    $variants[] = 'english language';
                } elseif ($normSubject === 'furher mathematics') {
                    $variants[] = 'further mathematics';
                } elseif ($normSubject === 'further mathematics') {
                    $variants[] = 'furher mathematics';
                }
            }

            return Student::query()
                ->whereHas('subjectEnrollments', function ($query) use ($subjectId, $variants) {
                    $query->whereNull('deleted_at')
                        ->whereHas('enrollment', function ($q) {
                            $this->activeEnrollmentFilter($q, [2, 3, 4]);
                        })
                        ->where(function ($subMatchQ) use ($subjectId, $variants) {
                            $subMatchQ->where('subject_id', $subjectId);
                            if (!empty($variants)) {
                                $subMatchQ->orWhereHas('subject', function ($sq) use ($variants) {
                                    $sq->whereIn(DB::raw('LOWER(TRIM(name))'), $variants);
                                });
                            }
                        });
                })
                ->get(['id', 'firstname', 'surname', 'email', 'tel', 'profile_picture']);
        }

        return Student::query()
            ->whereHas('subjectEnrollments', function ($query) use ($subjectId, $isJamb) {
                $query->where('subject_id', $subjectId)
                    ->whereNull('deleted_at')
                    ->whereHas('enrollment', function ($q) use ($isJamb) {
                        $this->activeEnrollmentFilter($q, $isJamb ? [1] : null);
                    });
            })
            ->get(['id', 'firstname', 'surname', 'email', 'tel', 'profile_picture']);
    }

    private function resolveClassEnrolledStudents(Classes $class, array &$subjectEnrollmentCache = [])
    {
        if ($class->is_private) {
            $student = $class->privateStudent;
            if (!$student) {
                return collect([]);
            }

            $privEnrollment = $class->relationLoaded('privateEnrollment')
                ? $class->privateEnrollment
                : $class->privateEnrollment()->first();

            if ($privEnrollment) {
                $isActivePrivate = $privEnrollment->status === 'active'
                    && (!$privEnrollment->expires_at || $privEnrollment->expires_at->copy()->endOfDay()->gte(now()))
                    && ((int) $privEnrollment->session_quota <= 0 || (int) $privEnrollment->sessions_completed < (int) $privEnrollment->session_quota);

                return $isActivePrivate ? collect([$student]) : collect([]);
            }

            if (PrivateClassEnrollment::withTrashed()->where('class_id', $class->id)->exists()) {
                return collect([]);
            }

            $hasActiveEnrollment = CoursesEnrollment::where('student_id', $student->id)
                ->where(function ($q) {
                    $this->activeEnrollmentFilter($q);
                })
                ->exists();

            return $hasActiveEnrollment ? collect([$student]) : collect([]);
        }

        if (!$class->subject_id) {
            return collect([]);
        }

        $cacheKey = $class->subject_id . ':' . strtolower(trim((string) $class->title));
        if (!array_key_exists($cacheKey, $subjectEnrollmentCache)) {
            $subjectEnrollmentCache[$cacheKey] = $this->getEnrolledStudentsForSubject($class->subject_id, $class->title);
        }

        return $subjectEnrollmentCache[$cacheKey];
    }

    /**
     * (admin) create a new class, class schedule, assign staff to class and class sessions
     **/
    public function store(Request $request, ZoomService $zoomService)
    {
        $staffUser = $request->user() ?: auth('staff')->user();
        if (!$staffUser || !in_array(strtolower($staffUser->role), ['admin', 'superadmin', 'coo'], true)) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized. Only administrators and COOs can schedule masterclasses.'
            ], 403);
        }

        $isPrivate = $request->boolean('is_private');

        $validator = Validator::make($request->all(), [
            'creation_request_id' => $isPrivate ? 'nullable|uuid' : 'required|uuid',
            'subject_id' => 'required|exists:subjects,id',
            'is_o_levels' => 'nullable|boolean',
            'all_subject_ids' => 'nullable|array',
            'all_subject_ids.*' => 'exists:subjects,id',
            'title' => 'nullable|string|max:255',
            'description' => 'nullable|string',
            'status' => 'nullable|in:active,inactive,proposed,rescheduled,cancelled,canceled',

            'is_private' => 'nullable|boolean',
            'private_student_id' => 'required_if:is_private,true|nullable|exists:students,id',
            'amount_paid' => 'required_if:is_private,true|nullable|numeric|min:0',
            'payment_method' => 'nullable|string|in:bank_transfer,card,manual,pos,free_grant',

            'staffs' => 'nullable|array',
            'staffs.*.staff_id' => 'required_with:staffs|exists:staffs,id',
            'staffs.*.role' => 'nullable|in:lead,assistant',

            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',

            'class_link' => 'nullable|url',

            'schedules' => 'required|array|min:1',
            'schedules.*.day_of_week' => 'required_with:schedules|string|in:sunday,monday,tuesday,wednesday,thursday,friday,saturday',
            'schedules.*.start_time' => $isPrivate ? 'required_with:schedules' : 'required_with:schedules|date_format:H:i,H:i:s',
            'schedules.*.duration_minutes' => 'nullable|integer|min:1',
            'schedules.*.end_time' => $isPrivate ? 'nullable' : 'nullable|date_format:H:i,H:i:s',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], 422);
        }

        if (!$isPrivate) {
            $slots = [];
            foreach ($request->schedules as $row) {
                $start = Carbon::parse($row['start_time']);
                $end = !empty($row['end_time']) ? Carbon::parse($row['end_time'])
                    : $start->copy()->addMinutes($row['duration_minutes'] ?? 60);
                $key = $row['day_of_week'].'|'.$start->format('H:i');
                if (isset($slots[$key]) || $start >= $end || $start->toDateString() !== $end->toDateString()) {
                    return response()->json(['message' => 'Each weekly slot must have a distinct start and end later on the same day.'], 422);
                }
                $slots[$key] = true;
            }
        }

        // The shared database cache already exists. Use a short-lived submission
        // receipt on that same connection, without creating or altering tables.
        $cache = $receiptKey = $hash = null;
        $zoomAttempted = false;
        if (!$isPrivate) {
            $connection = config('cache.stores.database.connection') ?: config('database.default');
            if (config('cache.stores.database.driver') !== 'database' || $connection !== config('database.default')) {
                return response()->json(['message' => 'Public scheduling needs the existing database cache on the application database.'], 503);
            }
            $cache = Cache::store('database');
            $receiptKey = 'tc:master-class:create:'.$staffUser->getKey().':'.strtolower($request->creation_request_id);
            $payload = $validator->validated();
            unset($payload['creation_request_id']);
            ksort($payload);
            $hash = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
            try {
                $inserted = $cache->add($receiptKey, ['hash' => $hash, 'class_id' => null], now()->addDays(7));
                $existing = $inserted ? null : $cache->get($receiptKey);
            } catch (\Throwable $e) {
                report($e);
                return response()->json(['message' => 'Public scheduling is temporarily unavailable: the existing database cache could not be reached.'], 503);
            }
            if (!$inserted) {
                if (!$existing) {
                    return response()->json(['message' => 'Submission state could not be confirmed. Check the class list before starting a new request.'], 409);
                }
                if (!hash_equals((string) ($existing['hash'] ?? ''), $hash)) {
                    return response()->json(['message' => 'This submission ID is already in use for different class information.'], 409);
                }
                if (empty($existing['class_id'])) {
                    return response()->json(['message' => 'This submission is still processing or needs reconciliation. Check the class list before submitting a new request.'], 409);
                }
                $saved = Classes::withTrashed()->with(['subject', 'staffs', 'schedules.sessions'])->find($existing['class_id']);
                if (!$saved || $saved->trashed()) {
                    return response()->json(['message' => 'The class from this submission is no longer available.'], 409);
                }
                return response()->json([
                    'success' => true, 'message' => 'Class already created',
                    'sessions_created' => $existing['sessions_created'] ?? 0, 'class' => $saved,
                ], 200);
            }
        }

        DB::beginTransaction();

        try {
            // Coordinate subject changes and private-class assignment writes.
            Subject::whereKey($request->subject_id)->lockForUpdate()->firstOrFail();
            $newStaffIds = [];

            // If O-Levels class, sync subject(s) to WAEC (2), NECO (3), and GCE (4)
            $isOLevelsClass = $request->boolean('is_o_levels') ||
                str_starts_with(strtolower((string) $request->input('title', '')), 'o-level');
            if ($isOLevelsClass && !empty($request->subject_id)) {
                $targetSubjectIds = $request->input('all_subject_ids', [$request->subject_id]);
                if (!is_array($targetSubjectIds) || empty($targetSubjectIds)) {
                    $targetSubjectIds = [$request->subject_id];
                }
                foreach ($targetSubjectIds as $sid) {
                    $sObj = Subject::find($sid);
                    if ($sObj) {
                        $sObj->courses()->syncWithoutDetaching([2, 3, 4]);
                    }
                }
            }
            /*
            |--------------------------------------------------------------------------
            | 1. Generate Class Title If Missing
            |--------------------------------------------------------------------------
            */
            $title = trim((string) $request->input('title', ''));
            if (empty($title)) {
                $subject = Subject::find($request->subject_id);
                $course = $subject ? Course::find($subject->course_id[0] ?? null) : null;

                if ($subject && $course) {
                    $title = $course->title . ' ' . $subject->name . ' Class';
                } elseif ($subject) {
                    $title = $subject->name . ' Class';
                } else {
                    $title = 'Master Class';
                }
            }

            /*
            |--------------------------------------------------------------------------
            | 2. Zoom Integration & Class Link
            |--------------------------------------------------------------------------
            */
            $classLink = $request->input('class_link');
            $zoomMeetingId = null;
            $zoomMeetingPassword = null;
            $zoomJoinUrl = null;
            $zoomStartUrl = null;

            if (!empty($classLink)) {
                if (preg_match('/zoom\.(?:us|com)\/(?:j|s|wc\/join)\/(\d+)/i', $classLink, $matches)) {
                    $zoomMeetingId = $matches[1];
                    $parsedUrl = parse_url($classLink);
                    if (!empty($parsedUrl['query'])) {
                        parse_str($parsedUrl['query'], $queryParams);
                        if (!empty($queryParams['pwd'])) {
                            $zoomMeetingPassword = $queryParams['pwd'];
                        }
                    }
                    $zoomJoinUrl = $classLink;
                }
            } else {
                try {
                    $subject = Subject::find($request->subject_id);
                    $topic = ($subject ? $subject->name : 'Class') . ': ' . $title;

                    $zoomAttempted = true;
                    $zoomMeeting = $zoomService->createMeeting($topic);

                    $zoomMeetingId = (string) ($zoomMeeting['id'] ?? '');
                    $zoomMeetingPassword = $zoomMeeting['password'] ?? null;
                    $zoomJoinUrl = $zoomMeeting['join_url'] ?? null;
                    $zoomStartUrl = $zoomMeeting['start_url'] ?? null;

                    $classLink = $zoomJoinUrl;
                } catch (\Throwable $ze) {
                    \Illuminate\Support\Facades\Log::warning("Zoom meeting auto-creation during class store failed: " . $ze->getMessage());
                }
            }

            $status = $request->input('status', 'active') ?: 'active';

            /*
            |--------------------------------------------------------------------------
            | 3. Create public class; preserve private enrollment matching
            |--------------------------------------------------------------------------
            */
            $privateStudentId = $isPrivate ? (int) $request->input('private_student_id') : null;

            $classQuery = Classes::where('subject_id', $request->subject_id)
                ->where('title', $title)
                ->where('is_private', $isPrivate);

            if ($isPrivate) {
                $classQuery->where('private_student_id', $privateStudentId);
            }

            $class = $isPrivate ? $classQuery->lockForUpdate()->first() : null;

            if (!$class) {
                $class = Classes::create([
                    'subject_id' => $request->subject_id,
                    'title' => $title,
                    'description' => $request->description,
                    'status' => $status,
                    'is_private' => $isPrivate,
                    'private_student_id' => $privateStudentId,
                    'zoom_meeting_id' => $zoomMeetingId,
                    'zoom_meeting_password' => $zoomMeetingPassword,
                    'zoom_join_url' => $zoomJoinUrl,
                    'zoom_start_url' => $zoomStartUrl,
                ]);
            } else {
                $class->update([
                    'description' => $request->description ?? $class->description,
                    'status' => $status,
                    'is_private' => $isPrivate,
                    'private_student_id' => $privateStudentId,
                    'zoom_meeting_id' => $zoomMeetingId ?? $class->zoom_meeting_id,
                    'zoom_meeting_password' => $zoomMeetingPassword ?? $class->zoom_meeting_password,
                    'zoom_join_url' => $zoomJoinUrl ?? $class->zoom_join_url,
                    'zoom_start_url' => $zoomStartUrl ?? $class->zoom_start_url,
                ]);
                if (empty($classLink)) {
                    $classLink = $class->zoom_join_url;
                }
            }

            /*
            |--------------------------------------------------------------------------
            | 4. Assign Staff
            |--------------------------------------------------------------------------
            */
            if ($request->has('staffs') && is_array($request->staffs) && count($request->staffs) > 0) {
                $staffData = [];
                foreach ($request->staffs as $staff) {
                    if (!empty($staff['staff_id'])) {
                        $staffData[$staff['staff_id']] = [
                            'role' => $staff['role'] ?? 'lead'
                        ];
                    }
                }
                if (!empty($staffData)) {
                    $newStaffIds = $this->syncTeachingStaff($class, $staffData);
                }
            }

            /*
            |--------------------------------------------------------------------------
            | 5. Create Schedules + Sessions (Private or Recurring Group)
            |--------------------------------------------------------------------------
            */
            $sessionsCreated = 0;

            $startDate = $request->filled('start_date')
                ? Carbon::parse($request->start_date)->startOfDay()
                : now()->startOfDay();

            $endDate = $request->filled('end_date')
                ? Carbon::parse($request->end_date)->endOfDay()
                : ($isPrivate ? $startDate->copy()->addDays(30)->endOfDay() : $startDate->copy()->addMonths(3)->endOfDay());

            foreach ($request->schedules as $scheduleData) {
                $parsedStart = Carbon::parse($scheduleData['start_time']);
                $startTime = $parsedStart->format('H:i');
                $duration = (int) ($scheduleData['duration_minutes'] ?? 60);
                $endTime = !empty($scheduleData['end_time'])
                    ? Carbon::parse($scheduleData['end_time'])->format('H:i')
                    : $parsedStart->copy()->addMinutes($duration)->format('H:i');

                $dayOfWeek = strtolower(trim($scheduleData['day_of_week']));

                $schedule = ClassSchedule::withTrashed()
                    ->where('class_id', $class->id)
                    ->where('day_of_week', $dayOfWeek)
                    ->where('start_time', $startTime)
                    ->first();

                if (!$schedule) {
                    $schedule = ClassSchedule::create([
                        'class_id' => $class->id,
                        'day_of_week' => $dayOfWeek,
                        'start_time' => $startTime,
                        'end_time' => $endTime,
                        'start_date' => $startDate->toDateString(),
                        'end_date' => $endDate->toDateString()
                    ]);
                } else {
                    if ($schedule->trashed()) {
                        $schedule->restore();
                    }
                    $schedule->update([
                        'end_time' => $endTime,
                        'start_date' => $startDate->toDateString(),
                        'end_date' => $endDate->toDateString()
                    ]);
                }

                $current = $startDate->copy();
                if (strtolower($current->format('l')) !== $dayOfWeek) {
                    $current->next($dayOfWeek);
                }

                while ($current->lte($endDate)) {
                    $isHoliday = Holiday::whereDate('holiday_date', $current)->exists();

                    if (!$isHoliday) {
                        $sessionDateStr = $current->toDateString();
                        $session = ClassSession::withTrashed()
                            ->where('class_id', $class->id)
                            ->where('class_schedule_id', $schedule->id)
                            ->whereDate('session_date', $sessionDateStr)
                            ->first();

                        if (!$session) {
                            $session = ClassSession::create([
                                'class_id' => $class->id,
                                'class_schedule_id' => $schedule->id,
                                'session_date' => $sessionDateStr,
                                'starts_at' => $startTime,
                                'ends_at' => $endTime,
                                'class_link' => $classLink ?: $class->zoom_join_url,
                                'status' => 'scheduled'
                            ]);
                            $sessionsCreated++;
                        } else {
                            if ($session->trashed()) {
                                $session->restore();
                            }
                            $session->update([
                                'starts_at' => $startTime,
                                'ends_at' => $endTime,
                                'class_link' => $classLink ?: $class->zoom_join_url,
                                'status' => 'scheduled'
                            ]);
                        }
                    }

                    $current->addWeek();
                }
            }

            if ($isPrivate) {
                // 1. Resolve or verify student's course enrollment
                $student = Student::findOrFail($privateStudentId);
                $courseEnrollment = $student->courseEnrollments()->where('status', 'active')->latest()->first()
                    ?: $student->courseEnrollments()->latest()->first();

                $paymentMethod = $request->input('payment_method', 'bank_transfer');
                $isFreeGrant = $paymentMethod === 'free_grant';
                $amountPaid = $isFreeGrant ? 0 : (float) $request->input('amount_paid', 0);
                $paymentRef = ($isFreeGrant ? 'FREE-GRANT-' : 'TC-PRIV-') . now()->format('Ymd') . '-' . strtoupper(Str::random(6));

                // 2. Insert record into payments table
                Payment::create([
                    'student_id' => $student->id,
                    'course_enrollment_id' => $courseEnrollment?->id,
                    'amount' => $amountPaid,
                    'currency' => 'NGN',
                    'payment_method' => in_array($paymentMethod, ['card', 'bank_transfer', 'ussd', 'wallet', 'manual', 'pos', 'free_grant']) ? $paymentMethod : 'bank_transfer',
                    'gateway' => $isFreeGrant ? 'free_grant' : 'admin_private',
                    'gateway_reference' => $paymentRef,
                    'status' => 'successful',
                    'billing_cycle' => 'monthly',
                    'description' => ($isFreeGrant ? 'Free Grant: ' : 'Private Masterclass: ') . $title,
                ]);

                // 3. Insert or update private_class_enrollments
                PrivateClassEnrollment::updateOrCreate(
                    [
                        'class_id' => $class->id,
                        'student_id' => $student->id,
                    ],
                    [
                        'course_enrollment_id' => $courseEnrollment?->id,
                        'amount_paid' => $amountPaid,
                        'currency' => 'NGN',
                        'payment_reference' => $paymentRef,
                        'payment_method' => $paymentMethod,
                        'session_quota' => $sessionsCreated ?: 4,
                        'sessions_completed' => 0,
                        'starts_at' => $startDate->toDateString(),
                        'expires_at' => $endDate->toDateString(),
                        'status' => 'active',
                        'notes' => $request->input('notes'),
                    ]
                );
            }

            $class->load(['subject', 'staffs', 'schedules.sessions']);
            if ($cache && !$cache->put($receiptKey, ['hash' => $hash, 'class_id' => $class->id, 'sessions_created' => $sessionsCreated], now()->addDays(7))) {
                throw new \RuntimeException('Could not save the class submission receipt.');
            }
            DB::commit();

        } catch (\Throwable $e) {
            DB::rollBack();
            if ($cache && !$zoomAttempted) $cache->forget($receiptKey);

            return response()->json([
                'success' => false,
                'message' => 'Class creation failed',
                'error' => $e->getMessage()
            ], 500);
        }
        // External delivery is deliberately outside the class transaction/error handler.
        try {
            StaffNotificationService::classAssigned($class, $newStaffIds);
        } catch (\Throwable $exception) {
            \Illuminate\Support\Facades\Log::warning('Class assignment notification preparation failed', [
                'class_id' => $class->id,
                'exception' => get_class($exception),
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Class created successfully',
            'sessions_created' => $sessionsCreated,
            'class' => $class,
        ], 201);
    }

    /**
     * (admin) Get classes schdule for all subjects 
     **/
    public function allClassesSchedule(Request $request)
    {
        try {
            $staff = $request->user() ?: auth('staff')->user();

            $isClassRegistry = $request->input('view') === 'registry'
                && in_array(strtolower((string) $staff?->role), ['admin', 'superadmin', 'coo'], true);

            $classesQuery = Classes::with([
                'subject' => fn($q) => $isClassRegistry
                    ? $q->withTrashed()->with('courses')
                    : $q->with('courses'),
                'staffs',
                'privateStudent',
                'privateEnrollment',
                'schedules.sessions' => fn($q) => $q->withCount(['views as views']),
                'schedules.sessions.attendances.student',
            ]);
            // The management registry includes non-deleted inactive classes and retired
            // subjects. Keep this wider inventory out of advisor/live schedule queries.
            if (!$isClassRegistry) {
                $classesQuery
                    ->whereHas('subject', fn($q) => $q->whereIn('status', ['active', 'proposed', 'rescheduled', 'cancelled']))
                    ->whereIn('status', ['active', 'proposed', 'rescheduled', 'cancelled']);
            }
            $classes = $classesQuery->get();

            $subjectEnrollmentCache = [];
            $classes->each(function ($class) use (&$subjectEnrollmentCache) {
                $enrolledStudents = $this->resolveClassEnrolledStudents($class, $subjectEnrollmentCache);
                $class->enrolled_students = $enrolledStudents;
                $class->enrolled_count = $enrolledStudents->count();

                if ($class->schedules) {
                    foreach ($class->schedules as $schedule) {
                        if ($schedule->sessions) {
                            foreach ($schedule->sessions as $session) {
                                $session->enrolled_students = $enrolledStudents;
                                $session->enrolled_count = $enrolledStudents->count();
                            }
                        }
                    }
                }
            });

            if ($isClassRegistry) {
                return response()->json([
                    'classes' => $classes,
                    'class_count' => $classes->count(),
                ]);
            }

            // Base Session Query for timeline views
            $sessionQuery = ClassSession::with([
                'class.subject',
                'class.staffs',
                'class.privateStudent',
                'class.privateEnrollment',
                'attendances.student'
            ])
                ->withCount(['views as views'])
                ->whereHas('class', fn($q) => $q->whereIn('status', ['active', 'proposed', 'rescheduled', 'cancelled']));

            $nextClass = (clone $sessionQuery)
                ->whereDate('session_date', '>=', now())
                ->orderBy('session_date')
                ->orderBy('starts_at')
                ->first();

            $todayClasses = (clone $sessionQuery)
                ->whereDate('session_date', today())
                ->orderBy('starts_at')
                ->get();

            $weekSchedule = (clone $sessionQuery)
                ->whereBetween('session_date', [
                    now()->startOfWeek(),
                    now()->endOfWeek()
                ])
                ->orderBy('session_date')
                ->orderBy('starts_at')
                ->get()
                ->groupBy('session_date');

            $upcomingSessions = (clone $sessionQuery)
                ->whereDate('session_date', '>=', now())
                ->orderBy('session_date')
                ->orderBy('starts_at')
                ->limit(20)
                ->get();

            $page = max(1, (int) $request->input('page', 1));
            $perPage = max(1, min(100, (int) $request->input('per_page', 50)));
            $fetchAll = $request->boolean('all');

            $totalSessions = (clone $sessionQuery)->count();
            $lastPage = $perPage > 0 ? (int) ceil($totalSessions / $perPage) : 1;

            if ($fetchAll) {
                $allSessions = (clone $sessionQuery)
                    ->orderBy('session_date', 'desc')
                    ->orderBy('starts_at', 'desc')
                    ->get();
            } else {
                $offset = ($page - 1) * $perPage;
                $allSessions = (clone $sessionQuery)
                    ->orderBy('session_date', 'desc')
                    ->orderBy('starts_at', 'desc')
                    ->offset($offset)
                    ->limit($perPage)
                    ->get();
            }

            $formatted = $this->formatStaffScheduleResponse($staff, $nextClass, $todayClasses, $weekSchedule, $upcomingSessions, $allSessions);
            $formatted['classes'] = $classes;
            $formatted['pagination'] = [
                'current_page' => $page,
                'per_page' => $perPage,
                'total' => $totalSessions,
                'last_page' => $lastPage,
                'has_more' => $page < $lastPage,
            ];
            $formatted['current_page'] = $page;
            $formatted['per_page'] = $perPage;
            $formatted['total'] = $totalSessions;
            $formatted['last_page'] = $lastPage;
            $formatted['has_more'] = $page < $lastPage;

            return response()->json($formatted);

        } catch (\Throwable $e) {
            return response()->json([
                'message' => 'Failed to fetch classes schedule',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * (Public) View a specific class schedule with sessions
     * - Used for students to view class details and join links 
     **/
    public function viewClassSchedule(int $classId): JsonResponse
    {
        try {
            $class = Classes::with(['subject', 'staffs', 'schedules.sessions'])->where('id', $classId)->whereIn('status', ['active', 'proposed', 'rescheduled', 'cancelled'])->firstOrFail();

            return response()->json([
                'success' => true,
                'message' => 'Class schedule fetched successfully',
                'class' => $class,
            ], 200);

        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch class schedule',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Update recording link for a class session (Admin, Advisor, or Staff)
     */
    public function updateSessionRecording(Request $request): JsonResponse
    {
        try {
            $validator = Validator::make($request->all(), [
                'session_id' => 'required|exists:class_sessions,id',
                'recording_link' => 'required|url',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validation failed',
                    'errors' => $validator->errors(),
                ], 422);
            }

            $session = ClassSession::findOrFail($request->session_id);
            $class = $session->class;

            // Get authenticated staff
            $staff = $request->user() ?: auth('staff')->user();

            if (!$staff) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized',
                ], 401);
            }

            // Check if staff is authorized: admin, coo, moderator, course advisor, or assigned tutor
            $staffRole = strtolower(trim($staff->role ?? ''));
            $isAuthorizedRole = in_array($staffRole, ['admin', 'superadmin', 'super_admin', 'moderator', 'coo', 'advisor', 'course_advisor', 'course advisor', 'courseadvisor', 'academic_advisor', 'academic advisor', 'staff'])
                || str_contains($staffRole, 'advisor')
                || str_contains($staffRole, 'admin')
                || str_contains($staffRole, 'coo')
                || str_contains($staffRole, 'moderator');

            $isAssigned = ClassStaff::where('class_id', $class->id)
                ->where('staff_id', $staff->id)
                ->exists();

            if (!$isAuthorizedRole && !$isAssigned) {
                return response()->json([
                    'success' => false,
                    'message' => 'You are not authorized to update this session',
                ], 403);
            }

            $isCompletedOrRecorded = in_array(strtolower($session->status ?? ''), ['completed', 'recorded']);
            $endsAt = \App\Services\StudentNotificationService::sessionTime($session, 'ends_at');
            if (!$isCompletedOrRecorded && (!$endsAt || !$endsAt->isPast())) {
                return response()->json(['success' => false, 'message' => 'Recordings can only be added after the session has ended.'], 422);
            }

            // Update the recording link and set status to recorded
            $updateData = ['recording_link' => $request->recording_link];
            if (in_array(strtolower($session->status ?? ''), ['scheduled', 'rescheduled', 'completed', ''])) {
                $updateData['status'] = 'recorded';
            }
            $session->update($updateData);

            return response()->json([
                'success' => true,
                'message' => 'Recording link updated successfully',
                'session' => $session,
            ], 200);

        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to update recording link',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Get recorded classes for the authenticated user (student or staff)
     */
    /**
     * Update status for a class session (Admin, Advisor, or assigned Tutor)
     */
    public function updateSessionStatus(Request $request, $classSession): JsonResponse
    {
        try {
            $session = $classSession instanceof ClassSession ? $classSession : ClassSession::find($classSession);
            if (!$session) {
                return response()->json([
                    'success' => false,
                    'message' => 'Class session not found.'
                ], 404);
            }

            $validator = Validator::make($request->all(), [
                'status' => 'required|string|in:scheduled,rescheduled,proposed,cancelled,completed,recorded',
                'session_date' => 'nullable|date',
                'starts_at' => 'nullable|string',
                'ends_at' => 'nullable|string',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validation failed',
                    'errors' => $validator->errors(),
                ], 422);
            }

            // Get authenticated staff
            $staff = auth('staff')->user();
            if (!$staff) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized',
                ], 401);
            }

            $session->status = $request->status;

            if ($request->filled('session_date')) {
                $session->session_date = $request->session_date;
            }
            if ($request->filled('starts_at')) {
                $session->starts_at = $request->starts_at;
            }
            if ($request->filled('ends_at')) {
                $session->ends_at = $request->ends_at;
            }

            $session->save();

            return response()->json([
                'success' => true,
                'message' => "Class session status successfully updated to {$request->status}.",
                'session' => $session->fresh(),
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to update session status',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Reschedule a class session (Admin & Staff)
     */
    public function rescheduleSession(Request $request, $id): JsonResponse
    {
        $staffUser = $request->user() ?: auth('staff')->user();
        if ($staffUser && !in_array(strtolower($staffUser->role), ['admin', 'superadmin', 'coo'])) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized. Only administrators and COOs can reschedule masterclass sessions.'
            ], 403);
        }

        try {
            $sessionId = $request->input('session_id') ?: $id;
            $session = ClassSession::with(['class.subject', 'class.staffs'])->find($sessionId);

            // Only attempt class_id fallback if explicitly passed in the request body
            if (!$session && $request->filled('class_id')) {
                $session = ClassSession::with(['class.subject', 'class.staffs'])
                    ->where('class_id', $request->input('class_id'))
                    ->whereDate('session_date', '>=', today()->toDateString())
                    ->whereNotIn('status', ['cancelled'])
                    ->first();
            }

            if (!$session) {
                return response()->json([
                    'success' => false,
                    'message' => 'Class session not found.'
                ], 404);
            }

            // If session was actively running or started, cleanly mark ended_at so it is concluded
            if (!empty($session->started_at) && empty($session->ended_at)) {
                $session->ended_at = now();
            }

            $validator = Validator::make($request->all(), [
                'new_date' => 'required|date',
                'new_start_time' => 'required|string',
                'new_end_time' => 'required|string',
                'reason' => 'nullable|string',
                'force_replace_session_id' => 'nullable|integer',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validation failed',
                    'errors' => $validator->errors(),
                ], 422);
            }

            DB::beginTransaction();

            // If replacing a clashing session, mark it as cancelled
            if ($request->filled('force_replace_session_id')) {
                $clashingSession = ClassSession::find($request->force_replace_session_id);
                if ($clashingSession) {
                    $clashingSession->update(['status' => 'cancelled']);
                }
            }

            // Update the target session cleanly:
            // Always preserve the original session on its original date marked with status 'rescheduled',
            // so students and tutors clearly see in their schedule that the original date's session was rescheduled,
            // and spawn a fresh active session on the new target date.
            $session->update(['status' => 'rescheduled']);

            $newSession = ClassSession::create([
                'class_id' => $session->class_id,
                'class_schedule_id' => $session->class_schedule_id,
                'session_date' => $request->new_date,
                'starts_at' => $request->new_start_time,
                'ends_at' => $request->new_end_time,
                'class_link' => $session->class_link,
                'status' => 'scheduled',
            ]);
            $session = $newSession;

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => "Class session successfully rescheduled to {$request->new_date}.",
                'session' => $session->fresh(['class.subject', 'class.staffs']),
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Failed to reschedule class session',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Cancel a class session (Admin & Staff)
     */
    public function cancelSession(Request $request, $id): JsonResponse
    {
        $staffUser = $request->user() ?: auth('staff')->user();
        if ($staffUser && !in_array(strtolower($staffUser->role), ['admin', 'superadmin', 'coo'])) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized. Only administrators and COOs can cancel masterclass sessions.'
            ], 403);
        }

        try {
            $sessionId = $request->input('session_id') ?: $id;
            $session = ClassSession::with(['class.subject', 'class.staffs'])->find($sessionId);

            // Only attempt class_id fallback if explicitly passed in the request body
            if (!$session && $request->filled('class_id')) {
                $session = ClassSession::with(['class.subject', 'class.staffs'])
                    ->where('class_id', $request->input('class_id'))
                    ->whereDate('session_date', '>=', today()->toDateString())
                    ->whereNotIn('status', ['cancelled'])
                    ->first();
            }

            if (!$session) {
                return response()->json([
                    'success' => false,
                    'message' => 'Class session not found.'
                ], 404);
            }

            // If session was actively running or started, cleanly mark ended_at so it is concluded
            if (!empty($session->started_at) && empty($session->ended_at)) {
                $session->ended_at = now();
            }

            $session->update([
                'status' => 'cancelled',
                'ended_at' => $session->ended_at ?: now(),
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Class session successfully cancelled.',
                'session' => $session->fresh(['class.subject', 'class.staffs']),
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to cancel class session',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Reopen a cancelled class session (Admin & Staff)
     * Can reopen on the same day/time, or relocate to a new date/time.
     */
    public function reopenSession(Request $request, $id): JsonResponse
    {
        $staffUser = $request->user() ?: auth('staff')->user();
        if ($staffUser && !in_array(strtolower($staffUser->role), ['admin', 'superadmin', 'coo'])) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized. Only administrators and COOs can reopen cancelled sessions.'
            ], 403);
        }

        try {
            $sessionId = $request->input('session_id') ?: $id;
            $session = ClassSession::with(['class.subject', 'class.staffs'])->find($sessionId);

            if (!$session) {
                return response()->json([
                    'success' => false,
                    'message' => 'Class session not found.'
                ], 404);
            }

            $validator = Validator::make($request->all(), [
                'new_date' => 'nullable|date',
                'new_start_time' => 'nullable|string',
                'new_end_time' => 'nullable|string',
                'reason' => 'nullable|string',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validation failed',
                    'errors' => $validator->errors(),
                ], 422);
            }

            DB::beginTransaction();

            $updates = [
                'status' => 'scheduled',
                'started_at' => null,
                'ended_at' => null,
            ];

            if ($request->filled('new_date')) {
                $updates['session_date'] = $request->new_date;
            }
            if ($request->filled('new_start_time')) {
                $updates['starts_at'] = $request->new_start_time;
            }
            if ($request->filled('new_end_time')) {
                $updates['ends_at'] = $request->new_end_time;
            }

            $session->update($updates);

            if ($session->class && in_array(strtolower($session->class->status), ['cancelled', 'canceled'])) {
                $session->class->update(['status' => 'active']);
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Class session successfully reopened.',
                'session' => $session->fresh(['class.subject', 'class.staffs']),
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Failed to reopen class session',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Permanently delete an errant class session (Admin & Staff)
     * For cleaning up accidentally scheduled or phantom sessions with zero attendance.
     */
    public function destroySession(Request $request, $id): JsonResponse
    {
        $staffUser = $request->user() ?: auth('staff')->user();
        if ($staffUser && !in_array(strtolower($staffUser->role), ['admin', 'superadmin', 'coo'])) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized. Only administrators and COOs can delete class sessions.'
            ], 403);
        }

        try {
            $sessionId = $request->input('session_id') ?: $id;
            $session = ClassSession::find($sessionId);

            if (!$session) {
                return response()->json([
                    'success' => false,
                    'message' => 'Class session not found.'
                ], 404);
            }

            if ($session->attendances()->exists()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Cannot delete a class session that already has recorded student attendance. You may cancel it instead.'
                ], 422);
            }

            $session->delete();

            return response()->json([
                'success' => true,
                'message' => 'Class session successfully removed.',
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to delete class session',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Check for conflicting class sessions on target date/time
     */
    public function checkSessionClash(Request $request, $id): JsonResponse
    {
        try {
            $validator = Validator::make($request->all(), [
                'new_date' => 'required|date',
                'new_start_time' => 'required|string',
                'new_end_time' => 'required|string',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validation failed',
                    'errors' => $validator->errors(),
                ], 422);
            }

            $targetDate = $request->new_date;
            $newStart = $request->new_start_time;
            $newEnd = $request->new_end_time;
            $sessionId = $request->input('session_id') ?: $id;

            // Clashes on same date where status is not cancelled and time intervals overlap
            $clashing = ClassSession::with(['class.subject', 'class.staffs'])
                ->where('id', '!=', $sessionId)
                ->where('session_date', $targetDate)
                ->whereNotIn('status', ['cancelled'])
                ->where(function ($q) use ($newStart, $newEnd) {
                    $q->where('starts_at', '<', $newEnd)
                        ->where('ends_at', '>', $newStart);
                })
                ->get()
                ->map(function ($s) {
                    $subject = $s->class?->subject?->name ?? 'General';
                    $tutor = $s->class?->staffs?->first();
                    return [
                        'id' => $s->id,
                        'class_id' => $s->class_id,
                        'subject_name' => $subject,
                        'topic' => $s->class?->title ?? "{$subject} Master Class",
                        'session_date' => $s->session_date ? $s->session_date->toDateString() : '',
                        'starts_at' => $s->starts_at ? substr($s->starts_at, 0, 5) : '17:00',
                        'ends_at' => $s->ends_at ? substr($s->ends_at, 0, 5) : '19:00',
                        'tutor_name' => $tutor ? "{$tutor->firstname} {$tutor->surname}" : 'Assigned Tutor',
                        'tutor' => [
                            'id' => $tutor?->id,
                            'name' => $tutor ? "{$tutor->firstname} {$tutor->surname}" : 'Assigned Tutor',
                        ],
                    ];
                });

            return response()->json([
                'success' => true,
                'clashing_sessions' => $clashing,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to check session clash',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Get recorded classes for Staff members (Admin, COO, Academic Advisor)
     * Includes full viewer analytics roster and skips student enrollment checks.
     */
    public function getStaffRecordedClasses(Request $request): JsonResponse
    {
        try {
            $user = $request->user();
            if (!$user instanceof Staff) {
                return response()->json(['success' => false, 'message' => 'Unauthorized. Staff access only.'], 403);
            }

            if (strtolower(trim($user->role ?? '')) === 'tutor') {
                return response()->json(['success' => false, 'message' => 'Unauthorized. Tutors do not have access to the Video Vault.'], 403);
            }

            // Base query for class sessions that are past and have a recording link
            $query = ClassSession::with([
                'class.staffs',
                'class.subject.courses',
                'views.student' => function ($sq) {
                    $sq->select('id', 'firstname', 'surname', 'profile_picture');
                }
            ])
                ->whereNotNull('recording_link')
                ->where('recording_link', '!=', '')
                ->where(function ($q) {
                    $q->whereDate('session_date', '<', today())
                        ->orWhere(function ($q2) {
                            $q2->whereDate('session_date', today())
                                ->where('ends_at', '<', now()->format('H:i:s'));
                        });
                });

            $sessions = $query->orderBy('updated_at', 'desc')->get();

            // Optional course filtering for staff
            if ($request->filled('course_id')) {
                $filterCourseId = (int) $request->query('course_id');
                $filterCourse = Course::find($filterCourseId);
                $filterTitle = $filterCourse ? strtoupper(trim($filterCourse->title)) : null;

                $sessions = $sessions->filter(function ($session) use ($filterCourseId, $filterTitle) {
                    $classTitle = strtoupper($session->class?->title ?? '');
                    $sessionTitle = strtoupper($session->title ?? '');

                    if ($filterTitle && (str_contains($classTitle, $filterTitle) || str_contains($sessionTitle, $filterTitle))) {
                        return true;
                    }
                    $subjectCourseIds = $session->class?->subject?->courses->pluck('id')->toArray() ?? [];
                    return in_array($filterCourseId, $subjectCourseIds);
                });
            }

            $recordedClasses = $sessions->map(function ($session) {
                $class = $session->class;

                // Get tutor name
                $tutorName = "Instructor";
                if ($class && $class->staffs->isNotEmpty()) {
                    $tutor = $class->staffs->first();
                    $tutorName = $tutor->firstname . ' ' . $tutor->surname;
                }

                // Get subject
                $subject = $class ? ($class->subject ? $class->subject->name : "General") : "General";

                // Format clean title
                $topic = $session->title ?: ($class ? $class->title : "$subject Class");
                $formattedTitle = $topic;

                // Determine course info for badge display
                $courseInfo = null;
                $linkedCourse = $class?->subject?->courses?->first();
                if ($linkedCourse) {
                    $courseInfo = [
                        'id' => $linkedCourse->id,
                        'title' => $linkedCourse->title,
                        'name' => $linkedCourse->title,
                    ];
                } else {
                    $rawTitle = $class?->title ?? $session->title ?? '';
                    if (preg_match('/^(JAMB|WAEC|NECO|GCE) /i', trim($rawTitle), $m)) {
                        $courseInfo = [
                            'id' => null,
                            'title' => strtoupper($m[1]),
                            'name' => strtoupper($m[1]),
                        ];
                    }
                }

                // Calculate duration
                $duration = "1h";
                if ($session->starts_at && $session->ends_at) {
                    $start = \Carbon\Carbon::parse($session->starts_at);
                    $end = \Carbon\Carbon::parse($session->ends_at);
                    $diffInMinutes = $start->diffInMinutes($end);
                    if ($diffInMinutes >= 60) {
                        $hours = floor($diffInMinutes / 60);
                        $mins = $diffInMinutes % 60;
                        $duration = $mins > 0 ? "{$hours}h {$mins}m" : "{$hours}h";
                    } else {
                        $duration = "{$diffInMinutes}m";
                    }
                }

                // Extract youtube video ID if it's a youtube link
                $videoId = null;
                $url = $session->recording_link;
                if (preg_match('%(?:youtube(?:-nocookie)?\.com/(?:[^/]+/.+/|(?:v|e(?:mbed)?)/|.*[?&]v=)|youtu\.be/)([^"&?/\s]{11})%i', $url, $match)) {
                    $videoId = $match[1];
                }

                // Cumulative view metrics across all students
                $totalViews = (int) $session->views->sum('view_count');
                $uniqueViewers = (int) $session->views->count();

                // Detailed viewers breakdown roster for Staff
                $viewersList = $session->views->map(function ($v) {
                    $st = $v->student;
                    return [
                        'student_id' => $v->student_id,
                        'name' => $st ? trim("{$st->firstname} {$st->surname}") : 'Student',
                        'firstname' => $st?->firstname ?? '',
                        'surname' => $st?->surname ?? '',
                        'avatar' => $st?->profile_picture,
                        'view_count' => (int) $v->view_count,
                        'is_repeat_viewer' => $v->view_count > 1,
                        'first_viewed_at' => $v->first_viewed_at ? $v->first_viewed_at->toISOString() : null,
                        'last_viewed_at' => $v->last_viewed_at ? $v->last_viewed_at->toISOString() : null,
                    ];
                })->sortByDesc('view_count')->values()->all();

                $savedDate = $session->updated_at ?: ($session->session_date ?: $session->created_at);
                $formattedDate = $savedDate
                    ? \Carbon\Carbon::parse($savedDate)->format('M j, Y')
                    : ($session->session_date ? \Carbon\Carbon::parse($session->session_date)->format('M j, Y') : now()->format('M j, Y'));

                return [
                    'id' => $session->id,
                    'title' => $formattedTitle,
                    'topic' => $topic,
                    'subject' => $subject,
                    'course' => $courseInfo,
                    'course_name' => $courseInfo ? $courseInfo['title'] : null,
                    'tutor' => $tutorName,
                    'date' => $formattedDate,
                    'saved_at' => $session->updated_at ? $session->updated_at->toISOString() : null,
                    'session_date' => $session->session_date ? \Carbon\Carbon::parse($session->session_date)->toDateString() : null,
                    'duration' => $duration,
                    'videoUrl' => $url,
                    'videoId' => $videoId,
                    'thumbnail' => $videoId ? "https://img.youtube.com/vi/{$videoId}/hqdefault.jpg" : null,
                    'views' => $totalViews,
                    'total_views' => $totalViews,
                    'unique_viewers' => $uniqueViewers,
                    'my_views' => 0,
                    'view_count' => 0,
                    'viewers' => $viewersList,
                    'color' => 'from-blue-600 to-indigo-600'
                ];
            })->values();

            return response()->json([
                'success' => true,
                'data' => $recordedClasses
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch staff recorded classes',
                'error' => config('app.debug') ? $e->getMessage() : null
            ], 500);
        }
    }

    public function getRecordedClasses(Request $request): JsonResponse
    {
        try {
            $user = $request->user();
            $isStaff = $user instanceof Staff;
            if ($isStaff && strtolower(trim($user->role ?? '')) === 'tutor') {
                return response()->json(['success' => false, 'message' => 'Unauthorized. Tutors do not have access to the Video Vault.'], 403);
            }
            $studentId = $user instanceof Student ? $user->id : null;

            // Base query for class sessions that are past and have a recording link
            $query = ClassSession::with([
                'class.staffs',
                'class.subject.courses',
                'views.student' => function ($sq) {
                    $sq->select('id', 'firstname', 'surname', 'profile_picture');
                }
            ])
                ->whereNotNull('recording_link')
                ->where('recording_link', '!=', '')
                ->where(function ($q) {
                    $q->whereDate('session_date', '<', today())
                        ->orWhere(function ($q2) {
                            $q2->whereDate('session_date', today())
                                ->where('ends_at', '<', now()->format('H:i:s'));
                        });
                });

            $sessions = $query->orderBy('updated_at', 'desc')->get();

            // Enrollment & Course-level isolation with strict active subscription check
            if ($user instanceof Student) {
                $now = now();
                $hasAnyEnrollment = CoursesEnrollment::where('student_id', $user->id)->exists();
                $activeEnrollments = CoursesEnrollment::with('course')
                    ->where('student_id', $user->id)
                    ->where('status', 'active')
                    ->where(function ($q) use ($now) {
                        $q->whereNull('end_date')
                            ->orWhere('end_date', '>=', $now->copy()->subMinutes(5));
                    })
                    ->get();

                if ($activeEnrollments->isEmpty()) {
                    return response()->json([
                        'success' => false,
                        'subscription_expired' => $hasAnyEnrollment,
                        'data' => [],
                        'message' => $hasAnyEnrollment
                            ? 'Your course subscription has expired. Please renew your training to access recorded masterclasses.'
                            : 'No active course enrollments found.',
                    ], $hasAnyEnrollment ? 403 : 200);
                }

                $enrolledCourseIds = $activeEnrollments->pluck('course_id')->filter()->toArray();
                $enrolledCourseTitles = $activeEnrollments->map(function ($e) {
                    return strtoupper(trim($e->course?->title ?? ''));
                })->filter()->values()->toArray();
                $enrolledCourseCodes = $activeEnrollments->map(function ($e) {
                    return strtoupper(trim($e->course?->slug ?? ''));
                })->filter()->values()->toArray();
                $enrolledCourseTerms = array_values(array_unique(array_filter(array_merge($enrolledCourseTitles, $enrolledCourseCodes))));

                $sessions = $sessions->filter(function ($session) use ($enrolledCourseTerms, $enrolledCourseIds) {
                    $classTitle = strtoupper($session->class?->title ?? '');
                    $sessionTitle = strtoupper($session->title ?? '');

                    // Layer 1: Title matching (Primary - system guarantees "GCE - ...", "JAMB - ...")
                    foreach ($enrolledCourseTerms as $term) {
                        if (!empty($term) && (str_contains($classTitle, $term) || str_contains($sessionTitle, $term))) {
                            return true;
                        }
                    }

                    // Layer 2: Subject-to-Course relational safety net (Ultimate Fallback)
                    $subjectCourseIds = $session->class?->subject?->courses->pluck('id')->toArray() ?? [];
                    if (!empty(array_intersect($enrolledCourseIds, $subjectCourseIds))) {
                        return true;
                    }

                    return false;
                });
            } elseif ($isStaff && $request->filled('course_id')) {
                $filterCourseId = (int) $request->query('course_id');
                $filterCourse = Course::find($filterCourseId);
                $filterTitle = $filterCourse ? strtoupper(trim($filterCourse->title)) : null;

                $sessions = $sessions->filter(function ($session) use ($filterCourseId, $filterTitle) {
                    $classTitle = strtoupper($session->class?->title ?? '');
                    $sessionTitle = strtoupper($session->title ?? '');

                    if ($filterTitle && (str_contains($classTitle, $filterTitle) || str_contains($sessionTitle, $filterTitle))) {
                        return true;
                    }
                    $subjectCourseIds = $session->class?->subject?->courses->pluck('id')->toArray() ?? [];
                    return in_array($filterCourseId, $subjectCourseIds);
                });
            }

            $recordedClasses = $sessions->map(function ($session) use ($studentId, $isStaff) {
                $class = $session->class;

                // Get tutor name
                $tutorName = "Instructor";
                if ($class && $class->staffs->isNotEmpty()) {
                    $tutor = $class->staffs->first();
                    $tutorName = $tutor->firstname . ' ' . $tutor->surname;
                }

                // Get subject
                $subject = $class ? ($class->subject ? $class->subject->name : "General") : "General";

                // Format clean title without repeating tutor and subject
                $topic = $session->title ?: ($class ? $class->title : "$subject Class");
                $formattedTitle = $topic;

                // Determine course info for badge display
                $courseInfo = null;
                $linkedCourse = $class?->subject?->courses?->first();
                if ($linkedCourse) {
                    $courseInfo = [
                        'id' => $linkedCourse->id,
                        'title' => $linkedCourse->title,
                        'name' => $linkedCourse->title,
                    ];
                } else {
                    $rawTitle = $class?->title ?? $session->title ?? '';
                    if (preg_match('/^(JAMB|WAEC|NECO|GCE)/i', trim($rawTitle), $m)) {
                        $courseInfo = [
                            'id' => null,
                            'title' => strtoupper($m[1]),
                            'name' => strtoupper($m[1]),
                        ];
                    }
                }

                // Calculate duration
                $duration = "1h";
                if ($session->starts_at && $session->ends_at) {
                    $start = \Carbon\Carbon::parse($session->starts_at);
                    $end = \Carbon\Carbon::parse($session->ends_at);
                    $diffInMinutes = $start->diffInMinutes($end);
                    if ($diffInMinutes >= 60) {
                        $hours = floor($diffInMinutes / 60);
                        $mins = $diffInMinutes % 60;
                        $duration = $mins > 0 ? "{$hours}h {$mins}m" : "{$hours}h";
                    } else {
                        $duration = "{$diffInMinutes}m";
                    }
                }

                // Extract youtube video ID if it's a youtube link
                $videoId = null;
                $url = $session->recording_link;
                if (preg_match('%(?:youtube(?:-nocookie)?\.com/(?:[^/]+/.+/|(?:v|e(?:mbed)?)/|.*[?&]v=)|youtu\.be/)([^"&?/\s]{11})%i', $url, $match)) {
                    $videoId = $match[1];
                }

                // Cumulative view metrics across all students
                $totalViews = (int) $session->views->sum('view_count');
                $uniqueViewers = (int) $session->views->count();
                $myView = $studentId ? $session->views->firstWhere('student_id', $studentId) : null;

                // Viewers breakdown roster (ONLY accessible to Staff/Admin; stripped for Students)
                $viewersList = [];
                if ($isStaff) {
                    $viewersList = $session->views->map(function ($v) {
                        $st = $v->student;
                        return [
                            'student_id' => $v->student_id,
                            'name' => $st ? trim("{$st->firstname} {$st->surname}") : 'Student',
                            'firstname' => $st?->firstname ?? '',
                            'surname' => $st?->surname ?? '',
                            'avatar' => $st?->profile_picture,
                            'view_count' => (int) $v->view_count,
                            'is_repeat_viewer' => $v->view_count > 1,
                            'first_viewed_at' => $v->first_viewed_at ? $v->first_viewed_at->toISOString() : null,
                            'last_viewed_at' => $v->last_viewed_at ? $v->last_viewed_at->toISOString() : null,
                        ];
                    })->sortByDesc('view_count')->values()->all();
                }

                $savedDate = $session->updated_at ?: ($session->session_date ?: $session->created_at);
                $formattedDate = $savedDate
                    ? \Carbon\Carbon::parse($savedDate)->format('M j, Y')
                    : ($session->session_date ? \Carbon\Carbon::parse($session->session_date)->format('M j, Y') : now()->format('M j, Y'));

                return [
                    'id' => $session->id,
                    'title' => $formattedTitle,
                    'topic' => $topic,
                    'subject' => $subject,
                    'course' => $courseInfo,
                    'course_name' => $courseInfo ? $courseInfo['title'] : null,
                    'tutor' => $tutorName,
                    'date' => $formattedDate,
                    'saved_at' => $session->updated_at ? $session->updated_at->toISOString() : null,
                    'session_date' => $session->session_date ? \Carbon\Carbon::parse($session->session_date)->toDateString() : null,
                    'duration' => $duration,
                    'videoUrl' => $url,
                    'videoId' => $videoId,
                    'thumbnail' => $videoId ? "https://img.youtube.com/vi/{$videoId}/hqdefault.jpg" : null,
                    'views' => $totalViews,
                    'total_views' => $totalViews,
                    'unique_viewers' => $uniqueViewers,
                    'my_views' => $myView ? (int) $myView->view_count : 0,
                    'view_count' => $myView ? (int) $myView->view_count : 0,
                    'viewers' => $viewersList,
                    'color' => 'from-blue-600 to-indigo-600'
                ];
            })->values();

            return response()->json([
                'success' => true,
                'data' => $recordedClasses
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch recorded classes',
                'error' => config('app.debug') ? $e->getMessage() : null
            ], 500);
        }
    }

    public function recordRecordingView(Request $request, ClassSession $classSession): JsonResponse
    {
        try {
            $student = $request->user();

            if (!$student instanceof Student) {
                return response()->json([
                    'success' => false,
                    'message' => 'Only students can record video views.',
                ], 403);
            }

            if (blank($classSession->recording_link)) {
                return response()->json([
                    'success' => false,
                    'message' => 'This class has no recording available.',
                ], 422);
            }

            $view = ClassSessionView::firstOrNew([
                'class_session_id' => $classSession->id,
                'student_id' => $student->id,
            ]);

            // Debounce requirement: rewatch must be at least 10 minutes watch time
            $debounceMinutes = (int) config('services.recording_views.debounce_minutes', 10);
            $withinDebounce = $view->last_viewed_at
                && $view->last_viewed_at->gt(now()->subMinutes($debounceMinutes));

            if (!$view->exists) {
                $view->view_count = 1;
                $view->first_viewed_at = now();
                $view->last_viewed_at = now();
                $view->save();
            } elseif (!$withinDebounce) {
                $view->view_count = (int) $view->view_count + 1;
                $view->last_viewed_at = now();
                $view->save();
            }

            // Total views across all students for this session
            $totalViews = (int) ClassSessionView::where('class_session_id', $classSession->id)->sum('view_count');
            $uniqueViewers = (int) ClassSessionView::where('class_session_id', $classSession->id)->count();

            return response()->json([
                'success' => true,
                'message' => 'View recorded.',
                'data' => [
                    'class_session_id' => $classSession->id,
                    'views' => $totalViews,
                    'total_views' => $totalViews,
                    'unique_viewers' => $uniqueViewers,
                    'view_count' => (int) $view->view_count,
                    'my_views' => (int) $view->view_count,
                ],
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to record view',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Admin/Staff: get full viewer engagement roster for a recorded class session.
     */
    public function getSessionViewers(Request $request, ClassSession $classSession): JsonResponse
    {
        $currentUser = $request->user();
        if ($currentUser instanceof Staff && strtolower(trim($currentUser->role ?? '')) === 'tutor') {
            return response()->json(['success' => false, 'message' => 'Unauthorized. Tutors do not have access to Video Vault session viewers.'], 403);
        }
        try {
            $classSession->load([
                'views.student' => function ($sq) {
                    $sq->select('id', 'firstname', 'surname', 'profile_picture');
                },
                'class.subject',
            ]);

            $totalViews = (int) $classSession->views->sum('view_count');
            $uniqueViewers = (int) $classSession->views->count();
            $repeatViewers = (int) $classSession->views->filter(fn($v) => $v->view_count > 1)->count();

            $viewers = $classSession->views->map(function ($v) {
                $st = $v->student;
                return [
                    'student_id' => $v->student_id,
                    'name' => $st ? trim("{$st->firstname} {$st->surname}") : 'Student',
                    'firstname' => $st?->firstname ?? '',
                    'surname' => $st?->surname ?? '',
                    'avatar' => $st?->profile_picture,
                    'view_count' => (int) $v->view_count,
                    'is_repeat_viewer' => $v->view_count > 1,
                    'first_viewed_at' => $v->first_viewed_at ? $v->first_viewed_at->toISOString() : null,
                    'last_viewed_at' => $v->last_viewed_at ? $v->last_viewed_at->toISOString() : null,
                ];
            })->sortByDesc('view_count')->values()->all();

            return response()->json([
                'success' => true,
                'data' => [
                    'class_session_id' => $classSession->id,
                    'session_title' => $classSession->title ?: ($classSession->class?->title ?? 'Recorded Class'),
                    'subject' => $classSession->class?->subject?->name ?? 'General',
                    'total_views' => $totalViews,
                    'unique_viewers' => $uniqueViewers,
                    'repeat_viewers' => $repeatViewers,
                    'viewers' => $viewers,
                ],
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to load session viewers',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function update(Request $request, $id, ZoomService $zoomService)
    {
        $staffUser = $request->user() ?: auth('staff')->user();
        if (!$staffUser || !in_array(strtolower($staffUser->role), ['admin', 'superadmin', 'coo'], true)) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized. Only administrators and COOs can update masterclasses.'
            ], 403);
        }

        $validator = Validator::make($request->all(), [
            'subject_id' => 'nullable|exists:subjects,id',
            'title' => 'nullable|string|max:255',
            'description' => 'nullable|string',
            'status' => 'nullable|in:active,inactive,proposed,rescheduled,cancelled,canceled',

            'staffs' => 'sometimes|array',
            'staffs.*.staff_id' => 'required_with:staffs|distinct|exists:staffs,id',
            'staffs.*.role' => 'nullable|in:lead,assistant',

            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date',
            'replace_schedule_ids' => 'sometimes|array',
            'replace_schedule_ids.*' => 'integer|distinct',
            'expected_schedule_period' => 'sometimes|array:start_date,end_date',
            'expected_schedule_period.start_date' => 'nullable|date_format:Y-m-d',
            'expected_schedule_period.end_date' => 'nullable|date_format:Y-m-d',

            'class_link' => 'nullable|url',

            'is_private' => 'nullable|boolean',
            'private_student_id' => 'nullable|exists:students,id',
            'amount_paid' => 'nullable|numeric|min:0',
            'payment_method' => 'nullable|string|in:bank_transfer,card,manual,pos,free_grant',

            'schedules' => 'nullable|array',
            'schedules.*.day_of_week' => 'required_with:schedules|string|in:sunday,monday,tuesday,wednesday,thursday,friday,saturday',
            'schedules.*.start_time' => 'required_with:schedules',
            'schedules.*.duration_minutes' => 'nullable|integer|min:1',
            'schedules.*.end_time' => 'nullable',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], 422);
        }

        DB::beginTransaction();

        try {
            $class = Classes::with(['staffs', 'schedules.sessions'])->lockForUpdate()->findOrFail($id);

            $scheduleChanged = $request->hasAny(['schedules', 'start_date', 'end_date']);
            $wasPrivate = (bool) $class->is_private;
            $publicScheduleChanged = !$wasPrivate && $scheduleChanged;
            if ($publicScheduleChanged && $request->boolean('is_private')) {
                throw \Illuminate\Validation\ValidationException::withMessages(['schedules' => ['Change class type separately from its schedule.']]);
            }
            $updateData = [];
            if ($request->has('subject_id') && !empty($request->subject_id)) {
                $updateData['subject_id'] = $request->subject_id;
            }
            if ($request->has('title')) {
                $updateData['title'] = $request->title;
            }
            if ($request->has('description')) {
                $updateData['description'] = $request->description;
            }
            if ($request->has('status')) {
                $statusVal = strtolower(trim($request->status));
                if ($statusVal === 'canceled')
                    $statusVal = 'cancelled';
                $updateData['status'] = $statusVal;

                if (in_array($statusVal, ['proposed', 'rescheduled', 'cancelled'])) {
                    \App\Models\ClassSession::where('class_id', $class->id)
                        ->whereDate('session_date', '>=', today()->toDateString())
                        ->whereNull('started_at')
                        ->whereNull('recording_link')
                        ->whereDoesntHave('attendances')
                        ->whereIn('status', ['scheduled', 'proposed', 'rescheduled', 'cancelled'])
                        ->update(['status' => $statusVal]);
                } elseif ($statusVal === 'active' && in_array($class->status, ['proposed', 'rescheduled', 'cancelled'])) {
                    \App\Models\ClassSession::where('class_id', $class->id)
                        ->whereDate('session_date', '>=', today()->toDateString())
                        ->whereIn('status', ['proposed', 'rescheduled', 'cancelled'])
                        ->update(['status' => 'scheduled']);
                }
            }
            if ($request->has('class_link')) {
                $updateData['class_link'] = $request->class_link;
                if (!empty($request->class_link) && preg_match('/zoom\.(?:us|com)\/(?:j|s|wc\/join)\/(\d+)/i', $request->class_link, $matches)) {
                    $updateData['zoom_meeting_id'] = $matches[1];
                    $parsedUrl = parse_url($request->class_link);
                    if (!empty($parsedUrl['query'])) {
                        parse_str($parsedUrl['query'], $queryParams);
                        if (!empty($queryParams['pwd'])) {
                            $updateData['zoom_meeting_password'] = $queryParams['pwd'];
                        }
                    }
                    $updateData['zoom_join_url'] = $request->class_link;
                }
            }

            if ($request->has('is_private')) {
                $isPrivate = $request->boolean('is_private');
                $updateData['is_private'] = $isPrivate;
                if ($isPrivate) {
                    if ($request->filled('private_student_id')) {
                        $updateData['private_student_id'] = (int) $request->private_student_id;
                    }
                } else {
                    $updateData['private_student_id'] = null;
                }
            }

            if (!empty($updateData)) {
                $class->update($updateData);
            }

            // Omitted = leave assignments alone; [] = deliberately clear all.
            if ($request->has('staffs')) {
                $staffData = [];
                foreach ($request->input('staffs', []) as $staff) {
                    $staffData[(int) $staff['staff_id']] = ['role' => $staff['role'] ?? 'lead'];
                }
                $this->syncTeachingStaff($class, $staffData, replace: true);
            }

            $scheduleChanged = $request->has('schedules') && is_array($request->schedules) && count($request->schedules) > 0;
            $startDate = $request->filled('start_date')
                ? Carbon::parse($request->start_date)->startOfDay()
                : Carbon::parse($class->schedules->min('start_date') ?? now())->startOfDay();

            $endDate = $request->filled('end_date')
                ? Carbon::parse($request->end_date)->endOfDay()
                : Carbon::parse($class->schedules->max('end_date') ?? now()->addMonths(1))->endOfDay();

            // If schedules or dates are provided, alter future sessions while preserving past attendance
            if ($publicScheduleChanged) {
                $this->replacePublicSchedulePeriod($class, $request);
            } elseif ($wasPrivate && $scheduleChanged) {
                $todayStr = today()->toDateString();
                $nowTime = now()->format('H:i:s');

                // Do not regenerate a session already started, concluded, or recorded.
                ClassSession::where('class_id', $class->id)
                    ->where(fn($q) => $q->whereDate('session_date', '>', $todayStr)
                        ->orWhere(fn($today) => $today->whereDate('session_date', $todayStr)->where('starts_at', '>', $nowTime)))
                    ->whereNull('started_at')
                    ->whereNull('recording_link')
                    ->whereIn('status', ['scheduled', 'proposed', 'rescheduled'])
                    ->whereDoesntHave('attendances')
                    ->delete();
                $sessionStatus = match ($updateData['status'] ?? $class->status) {
                    'cancelled', 'canceled', 'inactive' => 'cancelled',
                    'proposed' => 'proposed',
                    'rescheduled' => 'rescheduled',
                    default => 'scheduled',
                };

                $classLink = $request->class_link ?? $class->zoom_join_url ?? $class->class_link;
                $activeScheduleIds = [];

                foreach ($request->schedules as $scheduleData) {
                    $startTime = $scheduleData['start_time'];
                    $duration = $scheduleData['duration_minutes'] ?? 60;

                    $endTime = !empty($scheduleData['end_time'])
                        ? $scheduleData['end_time']
                        : Carbon::createFromFormat('H:i', $startTime)->addMinutes($duration)->format('H:i');

                    $dayOfWeek = strtolower(trim($scheduleData['day_of_week']));

                    // Find existing or soft-deleted matching schedule to preserve foreign key references
                    $schedule = ClassSchedule::withTrashed()
                        ->where('class_id', $class->id)
                        ->where('day_of_week', $dayOfWeek)
                        ->where('start_time', $startTime)
                        ->where('end_time', $endTime)
                        ->first();

                    if ($schedule) {
                        if ($schedule->trashed()) {
                            $schedule->restore();
                        }
                        $schedule->update([
                            'start_date' => $startDate->toDateString(),
                            'end_date' => $endDate->toDateString()
                        ]);
                    } else {
                        $schedule = ClassSchedule::create([
                            'class_id' => $class->id,
                            'day_of_week' => $dayOfWeek,
                            'start_time' => $startTime,
                            'end_time' => $endTime,
                            'start_date' => $startDate->toDateString(),
                            'end_date' => $endDate->toDateString()
                        ]);
                    }

                    $activeScheduleIds[] = $schedule->id;

                    // Generate upcoming sessions starting from today (or start_date if in future)
                    $iterationStart = $startDate->greaterThan(today()) ? $startDate->copy() : today();
                    $targetDay = strtolower(trim($scheduleData['day_of_week']));

                    $current = $iterationStart->copy();
                    if (strtolower($current->format('l')) !== $targetDay) {
                        $current->next($targetDay);
                    }

                    while ($current->lte($endDate)) {
                        $isHoliday = Holiday::whereDate('holiday_date', $current)->exists();
                        if (!$isHoliday) {
                            $sessionDateStr = $current->toDateString();
                            $session = ClassSession::withTrashed()
                                ->where('class_id', $class->id)
                                ->where('class_schedule_id', $schedule->id)
                                ->whereDate('session_date', $sessionDateStr)
                                ->first();

                            $startsInFuture = $sessionDateStr > $todayStr
                                || ($sessionDateStr === $todayStr && substr($startTime, 0, 5) > substr($nowTime, 0, 5));
                            if (!$startsInFuture || ($session && (
                                $session->started_at || $session->recording_link
                                || in_array($session->status, ['completed', 'recorded', 'live', 'started', 'ongoing'], true)
                                || $session->attendances()->exists()
                                || ($session->status === 'cancelled' && !$session->trashed())
                            ))) {
                                $current->addWeek();
                                continue;
                            }

                            if (!$session) {
                                ClassSession::create([
                                    'class_id' => $class->id,
                                    'class_schedule_id' => $schedule->id,
                                    'session_date' => $sessionDateStr,
                                    'starts_at' => $startTime,
                                    'ends_at' => $endTime,
                                    'class_link' => $classLink,
                                    'status' => $sessionStatus
                                ]);
                            } else {
                                if ($session->trashed()) {
                                    $session->restore();
                                }
                                $session->update([
                                    'starts_at' => $startTime,
                                    'ends_at' => $endTime,
                                    'class_link' => $classLink,
                                    'status' => $sessionStatus
                                ]);
                            }
                        }
                        $current->addWeek();
                    }
                }

                // Soft-delete schedules that are no longer part of this class
                if (!empty($activeScheduleIds)) {
                    ClassSchedule::where('class_id', $class->id)
                        ->whereNotIn('id', $activeScheduleIds)
                        ->delete();
                }
                $class->touch();
            }

            $refreshedClass = $class->fresh();
            if ($refreshedClass->is_private && $refreshedClass->private_student_id) {
                $student = Student::findOrFail($refreshedClass->private_student_id);
                $enrollment = PrivateClassEnrollment::where('class_id', $refreshedClass->id)
                    ->where('student_id', $student->id)->first();
                $paymentMethod = $request->input('payment_method', $enrollment?->payment_method ?? 'bank_transfer');
                $isFreeGrant = $paymentMethod === 'free_grant';
                $amountPaid = $isFreeGrant ? 0 : (float) $request->input('amount_paid', $enrollment?->amount_paid ?? 0);
                $paymentChanged = $enrollment
                    ? (($request->filled('payment_method') && $paymentMethod !== $enrollment->payment_method)
                        || ($request->filled('amount_paid') && $amountPaid !== (float) $enrollment->amount_paid))
                    : ($request->filled('amount_paid') || $isFreeGrant);
                // Assignment-only edits must not create an enrollment, refresh a
                // receipt, reopen a cancelled enrollment or reset monthly counters.
                $enrollmentUpdates = [];
                if ($scheduleChanged && $enrollment) {
                    $enrollmentUpdates = [
                        'starts_at' => $startDate->toDateString(),
                        'expires_at' => $endDate->toDateString(),
                        'session_quota' => ClassSession::where('class_id', $refreshedClass->id)->count() ?: 4,
                    ];
                }
                if ($paymentChanged) {
                    $courseEnrollment = $student->courseEnrollments()->where('status', 'active')->latest()->first()
                        ?: $student->courseEnrollments()->latest()->first();
                    $paymentRef = ($isFreeGrant ? 'FREE-GRANT-' : 'TC-PRIV-') . now()->format('Ymd') . '-' . strtoupper(Str::random(6));
                    if ($request->filled('amount_paid') || $isFreeGrant) {
                        Payment::create([
                            'student_id' => $student->id,
                            'course_enrollment_id' => $courseEnrollment?->id,
                            'amount' => $amountPaid,
                            'currency' => 'NGN',
                            'payment_method' => $paymentMethod,
                            'gateway' => $isFreeGrant ? 'free_grant' : 'admin_private',
                            'gateway_reference' => $paymentRef,
                            'status' => 'successful',
                            'billing_cycle' => 'monthly',
                            'description' => ($isFreeGrant ? 'Free Grant: ' : 'Private Masterclass: ') . $refreshedClass->title,
                        ]);
                    }
                    $enrollmentUpdates += [
                        'course_enrollment_id' => $courseEnrollment?->id,
                        'amount_paid' => $amountPaid,
                        'currency' => 'NGN',
                        'payment_reference' => $paymentRef,
                        'payment_method' => $paymentMethod,
                    ];
                    if (!$enrollment) {
                        $enrollmentUpdates += [
                            'starts_at' => $startDate->toDateString(),
                            'expires_at' => $endDate->toDateString(),
                            'session_quota' => ClassSession::where('class_id', $refreshedClass->id)->count() ?: 4,
                            'status' => 'active',
                            'notes' => $request->input('notes'),
                        ];
                    }
                }
                if ($enrollmentUpdates !== []) {
                    PrivateClassEnrollment::updateOrCreate(
                        ['class_id' => $refreshedClass->id, 'student_id' => $student->id],
                        $enrollmentUpdates
                    );
                }
            } else {
                PrivateClassEnrollment::where('class_id', $refreshedClass->id)->update(['status' => 'cancelled']);
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Masterclass and schedules updated successfully',
                'class' => $class->fresh([
                    'subject',
                    'staffs',
                    'privateStudent',
                    'schedules.sessions'
                ])
            ], 200);

        } catch (\Illuminate\Validation\ValidationException $e) {
            DB::rollBack();
            return response()->json(['message' => $e->getMessage(), 'errors' => $e->errors()], 422);
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Class update failed',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /** Change dates on existing slots, preserving session IDs and the original unique index. */
    private function replacePublicSchedulePeriod(Classes $class, Request $request): void
    {
        $invalid = fn (string $message) => throw \Illuminate\Validation\ValidationException::withMessages([
            'schedules' => [$message],
        ]);

        if (!$request->has('replace_schedule_ids') || !$request->filled('start_date') || !$request->filled('end_date') || !$request->filled('schedules')) {
            $invalid('Refresh and reopen Edit class before changing its schedule.');
        }
        $all = $class->schedules()->withTrashed()->lockForUpdate()->get();
        $active = $all->filter(fn ($row) => !$row->trashed());
        $ids = collect($request->input('replace_schedule_ids'))->map(fn ($id) => (int) $id)->sort()->values();
        $selected = $active->whereIn('id', $ids)->values();
        if ($selected->count() !== $ids->count() || ($ids->isEmpty() && $active->isNotEmpty())) {
            $invalid('This schedule changed. Reopen Edit class before saving.');
        }

        if ($selected->isNotEmpty()) {
            $first = $selected->first();
            $period = $active->filter(fn ($row) => $row->getRawOriginal('start_date') === $first->getRawOriginal('start_date')
                && $row->getRawOriginal('end_date') === $first->getRawOriginal('end_date'))->pluck('id')->map(fn ($id) => (int) $id)->sort()->values();
            $expected = $request->input('expected_schedule_period');
            if ($period->all() !== $ids->all() || !is_array($expected)
                || !array_key_exists('start_date', $expected) || !array_key_exists('end_date', $expected)
                || $expected['start_date'] !== $first->start_date?->toDateString()
                || $expected['end_date'] !== $first->end_date?->toDateString()) {
                $invalid('This schedule changed. Reopen Edit class before saving.');
            }
            if (DB::table('bootcamp_schedules')->whereIn('class_schedule_id', $ids)->exists()) {
                $invalid('This schedule is linked to a Bootcamp. Change it through Bootcamp Management.');
            }
        }

        $now = Carbon::now('Africa/Lagos');
        $today = $now->toDateString();
        $from = Carbon::parse($request->start_date, 'Africa/Lagos')->startOfDay();
        $to = Carbon::parse($request->end_date, 'Africa/Lagos')->startOfDay();
        if ($to->lt($from) || $to->lt($now->copy()->startOfDay()) || $from->diffInDays($to) > 366) {
            $invalid('Choose a date range of up to one year that ends today or later.');
        }

        $status = match ($class->status) {
            'cancelled', 'canceled', 'inactive' => 'cancelled',
            'proposed' => 'proposed',
            'rescheduled' => 'rescheduled',
            default => 'scheduled',
        };

        $periodLink = $request->filled('class_link') ? $request->input('class_link')
            : (ClassSession::where('class_id', $class->id)->whereIn('class_schedule_id', $ids)
                ->whereNotNull('class_link')->orderByDesc('session_date')->orderByDesc('id')->first()?->class_link
                ?: $class->zoom_join_url ?: $class->class_link);

        $pending = ClassSession::where('class_id', $class->id)->whereIn('class_schedule_id', $ids)
            ->where(fn ($q) => $q->whereDate('session_date', '>', $today)
                ->orWhere(fn ($q) => $q->whereDate('session_date', $today)->where('starts_at', '>', $now->format('H:i:s'))))
            ->whereNull('started_at')->whereNull('recording_link')
            ->whereIn('status', ['scheduled', 'rescheduled', 'proposed'])
            ->whereDoesntHave('attendances')->lockForUpdate()->get()->keyBy('id');
        $rows = [];
        $wanted = [];

        foreach ($request->schedules as $row) {
            $day = strtolower(trim($row['day_of_week']));
            $start = Carbon::parse($row['start_time'])->format('H:i:s');
            $end = !empty($row['end_time']) ? Carbon::parse($row['end_time'])->format('H:i:s')
                : Carbon::parse($start)->addMinutes($row['duration_minutes'] ?? 60)->format('H:i:s');
            $slot = "$day|$start|$end";
            if (isset($rows[$slot]) || $start >= $end) $invalid('Each weekly slot must be distinct and end after it starts.');
            $candidate = $all->first(fn ($r) => $r->day_of_week === $day
                && Carbon::parse($r->start_time)->format('H:i:s') === $start
                && Carbon::parse($r->end_time)->format('H:i:s') === $end);
            if ($candidate && !$candidate->trashed() && !$ids->contains((int) $candidate->id)) {
                $invalid('Another schedule period already owns this weekly slot. Edit that period or schedule a new class.');
            }
            if ($candidate?->trashed() && DB::table('bootcamp_schedules')->where('class_schedule_id', $candidate->id)->exists()) {
                $invalid('This weekly slot is linked to a Bootcamp.');
            }

            $schedule = $candidate ?? new ClassSchedule(['class_id' => $class->id, 'day_of_week' => $day, 'start_time' => $start, 'end_time' => $end]);
            if ($schedule->trashed()) $schedule->restore();
            $schedule->fill(['start_date' => $from->toDateString(), 'end_date' => $to->toDateString()])->save();
            $rows[$slot] = $schedule->id;

            $date = $from->gt($now->copy()->startOfDay()) ? $from->copy() : $now->copy()->startOfDay();
            if (strtolower($date->format('l')) !== $day) $date->next($day);
            for (; $date->lte($to); $date->addWeek()) {
                $dateStr = $date->toDateString();
                if (($dateStr === $today && $start <= $now->format('H:i:s')) || Holiday::whereDate('holiday_date', $dateStr)->exists()) continue;
                $wanted[] = ['class_schedule_id' => $schedule->id, 'session_date' => $dateStr, 'starts_at' => $start, 'ends_at' => $end];
            }
        }

        $keep = [];
        foreach ($wanted as $occurrence) {
            $current = $pending->first(fn ($s) => (int) $s->class_schedule_id === $occurrence['class_schedule_id']
                && $s->session_date->toDateString() === $occurrence['session_date']);
            if ($current) $keep[$current->id] = true;
        }
        foreach ($pending as $id => $session) {
            if (!isset($keep[$id])) $session->delete();
        }
        foreach ($selected as $schedule) {
            if (!in_array($schedule->id, $rows, true)) $schedule->delete();
        }

        foreach ($wanted as $occurrence) {
            $same = ClassSession::withTrashed()->where('class_id', $class->id)
                ->where('class_schedule_id', $occurrence['class_schedule_id'])
                ->whereDate('session_date', $occurrence['session_date'])->lockForUpdate()->first();

            // A kept future occurrence retains its ID. Never mutate a started,
            // attended, recorded, or deliberately cancelled occurrence.
            if ($same && !$same->trashed() && !isset($keep[$same->id])) continue;
            $overlap = ClassSession::where('class_id', $class->id)->whereDate('session_date', $occurrence['session_date'])
                ->where('starts_at', '<', $occurrence['ends_at'])->where('ends_at', '>', $occurrence['starts_at'])
                ->when($same, fn ($q) => $q->where('id', '!=', $same->id))->exists();
            if ($overlap) $invalid('The new time overlaps another session. Choose a different time or date range.');
            if ($same) {
                if ($same->trashed() && ($same->started_at || $same->recording_link || $same->attendances()->exists()
                    || !in_array($same->status, ['scheduled', 'rescheduled', 'proposed'], true))) {
                    $invalid('This date already has a historical session. Choose a different slot.');
                }
                if ($same->trashed()) {
                    $same->status = $status;
                    $same->restore();
                }
                if ($request->filled('class_link')) {
                    $same->class_link = $periodLink;
                    $same->save();
                }
            } else {
                ClassSession::create($occurrence + ['class_id' => $class->id, 'class_link' => $periodLink, 'status' => $status]);
            }
        }
        $class->touch();
    }

    /**
     * (admin) deactivate class and delete future unattended sessions
     **/
    public function destroy($id)
    {
        $staffUser = auth('staff')->user();
        if ($staffUser && !in_array(strtolower($staffUser->role), ['admin', 'superadmin', 'coo'])) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized. Only administrators and COOs can delete masterclasses.'
            ], 403);
        }

        try {
            $class = Classes::findOrFail($id);
            $class->update(['status' => 'inactive']);

            ClassSession::where('class_id', $class->id)
                ->whereDate('session_date', '>=', today())
                ->whereDoesntHave('attendances')
                ->delete();

            return response()->json([
                'success' => true,
                'message' => 'Class deactivated and upcoming sessions removed successfully'
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to deactivate class',
                'error' => $e->getMessage()
            ], 500);
        }
    }


    /**
     * (tutor) Get tutor schedule with assigned classes
     **/
    /**
     * (tutor) Get tutor schedule with assigned classes - unified with center master schedule
     **/
    public function tutorClassesSchedule(Request $request)
    {
        try {
            $staff = $request->user() ?: auth('staff')->user();

            if (!$staff) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized tutor'
                ], 401);
            }

            // Only admin oversight can explicitly pass scope=all to view all center classes
            if ($staff->role === 'admin' && $request->input('scope') === 'all') {
                return $this->allClassesSchedule($request);
            }

            // 1. Query only classes where this tutor is assigned in class_staff
            $classes = Classes::with([
                'subject.courses',
                'staffs',
                'privateStudent',
                'privateEnrollment',
                'schedules.sessions' => fn($q) => $q->withCount(['views as views']),
                'schedules.sessions.attendances.student',
            ])
                ->whereHas('subject', fn($q) => $q->whereIn('status', ['active', 'proposed', 'rescheduled', 'cancelled']))
                ->whereIn('status', ['active', 'proposed', 'rescheduled', 'cancelled'])
                ->whereHas('staffs', fn($q) => $q->where('staffs.id', $staff->id))
                ->get();

            $subjectEnrollmentCache = [];
            $classes->each(function ($class) use (&$subjectEnrollmentCache) {
                $enrolledStudents = $this->resolveClassEnrolledStudents($class, $subjectEnrollmentCache);
                $class->enrolled_students = $enrolledStudents;
                $class->enrolled_count = $enrolledStudents->count();

                if ($class->schedules) {
                    foreach ($class->schedules as $schedule) {
                        if ($schedule->sessions) {
                            foreach ($schedule->sessions as $session) {
                                $session->enrolled_students = $enrolledStudents;
                                $session->enrolled_count = $enrolledStudents->count();
                            }
                        }
                    }
                }
            });

            // 2. Base Session Query for timeline views (only sessions belonging to tutor's classes)
            $sessionQuery = ClassSession::with([
                'class.subject',
                'class.staffs',
                'class.privateStudent',
                'class.privateEnrollment',
                'attendances.student'
            ])
                ->withCount(['views as views'])
                ->whereHas('class', function ($q) use ($staff) {
                    $q->whereIn('status', ['active', 'proposed', 'rescheduled', 'cancelled'])
                        ->whereHas('staffs', fn($qs) => $qs->where('staffs.id', $staff->id));
                });

            // Smart Next Up session ordering: future dates or today where class is still upcoming
            $nowTime = now()->format('H:i:s');
            $todayDate = today()->toDateString();

            $nextClass = (clone $sessionQuery)
                ->where(function ($q) use ($todayDate, $nowTime) {
                    $q->whereDate('session_date', '>', $todayDate)
                        ->orWhere(function ($q2) use ($todayDate, $nowTime) {
                            $q2->whereDate('session_date', $todayDate)
                                ->where(function ($q3) use ($nowTime) {
                                    $q3->where('ends_at', '>=', $nowTime)
                                        ->orWhere(function ($q4) use ($nowTime) {
                                            $q4->whereNull('ends_at')
                                                ->where('starts_at', '>=', $nowTime);
                                        });
                                });
                        });
                })
                ->whereNotIn('status', ['completed', 'recorded', 'cancelled', 'canceled', 'proposed'])
                ->whereHas('class', fn($q) => $q->whereIn('status', ['active', 'rescheduled']))
                ->orderBy('session_date', 'asc')
                ->orderBy('starts_at', 'asc')
                ->first();

            $todayClasses = (clone $sessionQuery)
                ->whereDate('session_date', today())
                ->orderBy('starts_at')
                ->get();

            $weekSchedule = (clone $sessionQuery)
                ->whereBetween('session_date', [
                    now()->startOfWeek(),
                    now()->endOfWeek()
                ])
                ->orderBy('session_date')
                ->orderBy('starts_at')
                ->get()
                ->groupBy('session_date');

            $upcomingSessions = (clone $sessionQuery)
                ->whereDate('session_date', '>=', now())
                ->orderBy('session_date')
                ->orderBy('starts_at')
                ->limit(20)
                ->get();

            $page = max(1, (int) $request->input('page', 1));
            $perPage = max(1, min(100, (int) $request->input('per_page', 50)));

            $totalSessions = (clone $sessionQuery)->count();
            $lastPage = $perPage > 0 ? (int) ceil($totalSessions / $perPage) : 1;

            $fetchAll = $request->boolean('all');
            if ($fetchAll) {
                $allSessions = (clone $sessionQuery)
                    ->orderBy('session_date', 'desc')
                    ->orderBy('starts_at', 'desc')
                    ->get();
            } else {
                $offset = ($page - 1) * $perPage;
                $allSessions = (clone $sessionQuery)
                    ->orderBy('session_date', 'desc')
                    ->orderBy('starts_at', 'desc')
                    ->offset($offset)
                    ->limit($perPage)
                    ->get();
            }

            $formatted = $this->formatStaffScheduleResponse($staff, $nextClass, $todayClasses, $weekSchedule, $upcomingSessions, $allSessions);
            $formatted['classes'] = $classes;
            $formatted['pagination'] = [
                'current_page' => $page,
                'per_page' => $perPage,
                'total' => $totalSessions,
                'last_page' => $lastPage,
                'has_more' => $page < $lastPage,
            ];
            $formatted['current_page'] = $page;
            $formatted['per_page'] = $perPage;
            $formatted['total'] = $totalSessions;
            $formatted['last_page'] = $lastPage;
            $formatted['has_more'] = $page < $lastPage;

            return response()->json($formatted);

        } catch (\Throwable $e) {
            return response()->json([
                'message' => 'Failed to fetch tutor classes schedule',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * (advisor) Get advisor schedule - unified with center master schedule
     **/
    public function advisorClassesSchedule(Request $request)
    {
        $response = $this->allClassesSchedule($request);
        if ($response->isSuccessful()) {
            $staff = $request->user() ?: auth('staff')->user();
            $response->setData(array_merge($response->getData(true), ['agenda_staff_id' => $staff?->id]));
        }

        return $response;
    }

    /**
     * (student) Get student schedule with attendance status
     **/
    public function studentClassSchedule(Request $request)
    {
        try {
            $student = $request->user() ?: auth('student')->user();

            if (!$student) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized student'
                ], 401);
            }

            // Strict subscription validity check
            $now = now();
            $hasAnyEnrollment = $student->courseEnrollments()->exists();
            $activeCourseEnrollments = $student->courseEnrollments()
                ->where('status', 'active')
                ->where(function ($q) use ($now) {
                    $q->whereNull('end_date')
                        ->orWhere('end_date', '>=', $now->copy()->subMinutes(5));
                })
                ->get();

            // Status-driven private class enrollment check
            $activePrivateEnrollments = PrivateClassEnrollment::where('student_id', $student->id)
                ->where('status', 'active')
                ->whereColumn('sessions_completed', '<', 'session_quota')
                ->get();
            $hasActivePrivateClasses = $activePrivateEnrollments->isNotEmpty();

            if ($activeCourseEnrollments->isEmpty() && !$hasActivePrivateClasses) {
                return response()->json([
                    'success' => true,
                    'subscription_expired' => $hasAnyEnrollment,
                    'has_active_enrollment' => false,
                    'message' => $hasAnyEnrollment
                        ? 'Your course subscription has expired. Please renew your training to access live masterclasses.'
                        : 'No active course enrollments found. Please enroll to view masterclasses.',
                    'next_class' => null,
                    'next_classes' => [],
                    'today_classes' => [],
                    'week_schedule' => (object) [],
                    'upcoming_sessions' => [],
                    'older_sessions' => [],
                    'sessions' => [],
                    'classes' => [],
                    'data' => [
                        'next_class' => null,
                        'next_classes' => [],
                        'today_classes' => [],
                        'week_schedule' => (object) [],
                        'upcoming_sessions' => [],
                        'older_sessions' => [],
                        'sessions' => [],
                        'classes' => [],
                    ]
                ], 200);
            }

            $hasActiveCourse = $activeCourseEnrollments->isNotEmpty();
            $activeCourseEnrollmentIds = $activeCourseEnrollments->pluck('id')->filter()->unique();
            $activeCourseIds = $activeCourseEnrollments->pluck('course_id')->filter()->unique();

            // Check if student has an active enrollment in O-Level exams (WAEC: 2, NECO: 3, GCE: 4) or JAMB (1)
            $isOLevelStudent = $activeCourseIds->intersect([2, 3, 4])->isNotEmpty();
            $isJambStudent = $activeCourseIds->contains(1);

            // 1. Get Subject IDs registered by this student strictly under their ACTIVE course enrollments
            $subjectIds = collect([]);
            $oLevelSubjectNames = collect([]);

            if ($hasActiveCourse) {
                $activeSubjectEnrollments = $student->subjectEnrollments()
                    ->with('subject:id,name')
                    ->whereIn('course_enrollment_id', $activeCourseEnrollmentIds)
                    ->whereNull('deleted_at')
                    ->get();

                $subjectIds = $activeSubjectEnrollments->pluck('subject_id')->filter()->unique()->values();

                // Only fall back to course-linked subjects for active enrollments that have zero subject rows
                $enrolledIdsWithSubjects = $activeSubjectEnrollments->pluck('course_enrollment_id')->unique();
                $courseIdsWithoutSubjects = $activeCourseEnrollments
                    ->whereNotIn('id', $enrolledIdsWithSubjects)
                    ->pluck('course_id')
                    ->filter()
                    ->unique();

                if ($courseIdsWithoutSubjects->isNotEmpty()) {
                    $fallbackSubjectIds = \App\Models\Subject::whereHas('courses', function ($q) use ($courseIdsWithoutSubjects) {
                        $q->whereIn('courses.id', $courseIdsWithoutSubjects);
                    })->pluck('id');
                    $subjectIds = $subjectIds->merge($fallbackSubjectIds)->unique()->values();
                }

                if ($isOLevelStudent) {
                    $oLevelEnrollmentIds = $activeCourseEnrollments
                        ->whereIn('course_id', [2, 3, 4])
                        ->pluck('id');

                    $oLevelSubjectIds = $activeSubjectEnrollments
                        ->whereIn('course_enrollment_id', $oLevelEnrollmentIds)
                        ->pluck('subject_id')
                        ->filter();

                    if ($oLevelSubjectIds->isEmpty()) {
                        $oLevelCourseIds = $activeCourseIds->intersect([2, 3, 4]);
                        $oLevelSubjectIds = \App\Models\Subject::whereHas('courses', function ($q) use ($oLevelCourseIds) {
                            $q->whereIn('courses.id', $oLevelCourseIds);
                        })->pluck('id');
                    }

                    $oLevelSubjectNames = \App\Models\Subject::whereIn('id', $oLevelSubjectIds)
                        ->pluck('name')
                        ->flatMap(function ($name) {
                            $norm = strtolower(trim((string) $name));
                            if ($norm === '') {
                                return [];
                            }
                            $variants = [$norm];
                            if ($norm === 'english language') {
                                $variants[] = 'english';
                            } elseif ($norm === 'english') {
                                $variants[] = 'english language';
                            } elseif ($norm === 'furher mathematics') {
                                $variants[] = 'further mathematics';
                            }
                            return $variants;
                        })
                        ->unique()
                        ->values();
                }
            }

            // 2. Base Query for Class Sessions
            if (!$hasActiveCourse && $hasActivePrivateClasses) {
                // Course expired: student can ONLY see their designated 1-on-1 private sessions
                $sessionQuery = ClassSession::with([
                    'class.subject',
                    'class.staffs',
                    'attendances' => function ($q) use ($student) {
                        $q->where('student_id', $student->id);
                    }
                ])
                    ->whereHas('class', function ($q) use ($student) {
                        $q->whereIn('status', ['active', 'proposed', 'rescheduled', 'cancelled'])
                            ->where('is_private', true)
                            ->where('private_student_id', $student->id);
                    });
            } else {
                // Active course subscription: student sees enrolled public masterclasses + their private classes
                $sessionQuery = ClassSession::with([
                    'class.subject',
                    'class.staffs',
                    'attendances' => function ($q) use ($student) {
                        $q->where('student_id', $student->id);
                    }
                ])
                    ->whereHas('class', function ($q) use ($subjectIds, $isOLevelStudent, $isJambStudent, $oLevelSubjectNames, $student) {
                        $q->whereIn('status', ['active', 'proposed', 'rescheduled', 'cancelled']);
                        $q->where(function ($subQ) use ($subjectIds, $isOLevelStudent, $isJambStudent, $oLevelSubjectNames, $student) {
                            // 1. Designated private classes for this student
                            $subQ->where(function ($privQ) use ($student) {
                                $privQ->where('is_private', true)
                                    ->where('private_student_id', $student->id);
                            })
                                // 2. Public group masterclasses strictly matching active enrolled subjects & tracks
                                ->orWhere(function ($pubQ) use ($subjectIds, $isOLevelStudent, $isJambStudent, $oLevelSubjectNames) {
                                    $pubQ->where('is_private', false)
                                        ->where(function ($classQ) use ($subjectIds, $isOLevelStudent, $isJambStudent, $oLevelSubjectNames) {
                                            $this->applyStudentPublicClassFilter($classQ, $subjectIds, $isOLevelStudent, $isJambStudent, $oLevelSubjectNames);
                                        });
                                });
                        });
                    });
            }

            $transformStudentSession = function ($session) use ($student) {
                if (!$session)
                    return null;
                $class = $session->class;

                $tutor = null;
                if ($class && $class->staffs && $class->staffs->isNotEmpty()) {
                    $leadStaff = $class->staffs->first(function ($s) {
                        $role = strtolower($s->pivot->role ?? $s->role ?? '');
                        return $role === 'lead' || $role === 'tutor';
                    }) ?: $class->staffs->first();
                    $tutor = $leadStaff;
                }

                $myAttendance = $session->attendances ? $session->attendances->first() : null;

                $tutorData = $tutor ? [
                    'id' => $tutor->id,
                    'firstname' => $tutor->firstname ?? '',
                    'surname' => $tutor->surname ?? '',
                    'name' => trim(($tutor->firstname ?? '') . ' ' . ($tutor->surname ?? '')),
                    'email' => $tutor->email ?? '',
                    'avatar' => $tutor->profile_picture ?? null,
                    'profile_picture' => $tutor->profile_picture ?? null,
                    'role' => $tutor->pivot->role ?? $tutor->role ?? 'tutor',
                ] : [
                    'id' => null,
                    'firstname' => 'Tutorial Center',
                    'surname' => 'Tutor',
                    'name' => 'Tutorial Center Tutor',
                    'email' => '',
                    'avatar' => null,
                    'profile_picture' => null,
                    'role' => 'tutor',
                ];

                $tutorName = $tutor ? trim(($tutor->firstname ?? '') . ' ' . ($tutor->surname ?? '')) : 'Tutorial Center Tutor';

                $classStaffs = ($class && $class->staffs) ? $class->staffs->map(function ($st) {
                    return [
                        'id' => $st->id,
                        'firstname' => $st->firstname ?? '',
                        'surname' => $st->surname ?? '',
                        'name' => trim(($st->firstname ?? '') . ' ' . ($st->surname ?? '')),
                        'email' => $st->email ?? '',
                        'profile_picture' => $st->profile_picture ?? null,
                        'avatar' => $st->profile_picture ?? null,
                        'role' => $st->pivot->role ?? $st->role ?? 'tutor',
                    ];
                })->values()->all() : [];

                return [
                    'id' => $session->id,
                    'class_id' => $session->class_id,
                    'title' => $session->title ?: ($class ? $class->title : 'Master Class'),
                    'topic' => $session->title ?: ($class ? $class->title : 'Master Class'),
                    'subject_name' => $class && $class->subject ? $class->subject->name : 'General',
                    'subject' => $class ? $class->subject : null,
                    'is_private' => (bool) ($class && $class->is_private),
                    'private_student_id' => $class ? $class->private_student_id : null,
                    'class' => $class ? [
                        'id' => $class->id,
                        'title' => $class->title,
                        'description' => $class->description ?? null,
                        'status' => $class->status ?? 'active',
                        'is_private' => (bool) $class->is_private,
                        'private_student_id' => $class->private_student_id,
                        'subject_id' => $class->subject_id ?? null,
                        'staffs' => $classStaffs,
                    ] : null,
                    'session_date' => $session->session_date ? \Carbon\Carbon::parse($session->session_date)->toDateString() : null,
                    'starts_at' => $session->starts_at ? substr($session->starts_at, 0, 5) : '10:00',
                    'ends_at' => $session->ends_at ? substr($session->ends_at, 0, 5) : '11:30',
                    'class_link' => $class && $class->zoom_join_url ? $class->zoom_join_url : ($session->class_link ?: ($class ? $class->class_link : null)),
                    'zoom_meeting_id' => $class ? $class->zoom_meeting_id : null,
                    'zoom_meeting_password' => $class ? $class->zoom_meeting_password : null,
                    'zoom_join_url' => $class ? $class->zoom_join_url : null,
                    'recording_link' => $session->recording_link,
                    'tutor' => $tutorData,
                    'tutor_name' => $tutorName,
                    'status' => (function () use ($class, $session) {
                        $classStatus = strtolower(trim($class->status ?? 'active'));
                        $sessStatus = strtolower(trim($session->status ?? 'scheduled'));
                        if (in_array($classStatus, ['proposed', 'rescheduled', 'cancelled', 'canceled']) && $sessStatus !== 'recorded') {
                            return ($classStatus === 'canceled') ? 'cancelled' : $classStatus;
                        }
                        return $sessStatus;
                    })(),
                    'class_status' => strtolower(trim($class->status ?? 'active')),
                    'is_proposed' => (strtolower($session->status ?? '') === 'proposed' || strtolower($class->status ?? '') === 'proposed'),
                    'is_cancelled' => (in_array(strtolower($session->status ?? ''), ['cancelled', 'canceled']) || in_array(strtolower($class->status ?? ''), ['cancelled', 'canceled'])),
                    'is_rescheduled' => (strtolower($session->status ?? '') === 'rescheduled' || strtolower($class->status ?? '') === 'rescheduled'),
                    'my_attendance' => $myAttendance ? [
                        'status' => $myAttendance->status,
                        'joined_at' => $myAttendance->joined_at,
                    ] : null,
                ];
            };

            $nowTime = now()->format('H:i:s');
            $todayDate = today()->toDateString();

            // Next active/upcoming sessions:
            // 1. Must be on a future date, OR today where ends_at is in the future (or starts_at if ends_at is null)
            // 2. Status not in ('completed', 'cancelled')
            // 3. Strictly ordered by session_date ASC, then starts_at ASC (sooner classes come first)
            $nextClassesRaw = (clone $sessionQuery)
                ->where(function ($q) use ($todayDate, $nowTime) {
                    $q->whereDate('session_date', '>', $todayDate)
                        ->orWhere(function ($q2) use ($todayDate, $nowTime) {
                            $q2->whereDate('session_date', $todayDate)
                                ->where(function ($q3) use ($nowTime) {
                                    $q3->where('ends_at', '>=', $nowTime)
                                        ->orWhere(function ($q4) use ($nowTime) {
                                            $q4->whereNull('ends_at')
                                                ->where('starts_at', '>=', $nowTime);
                                        });
                                });
                        });
                })
                ->whereNotIn('status', ['completed', 'cancelled', 'proposed'])
                ->orderBy('session_date', 'asc')
                ->orderBy('starts_at', 'asc')
                ->take(2)
                ->get();

            // If no future sessions today/beyond, fallback to today onwards
            if ($nextClassesRaw->isEmpty()) {
                $nextClassesRaw = (clone $sessionQuery)
                    ->whereDate('session_date', '>=', $todayDate)
                    ->whereNotIn('status', ['cancelled', 'proposed'])
                    ->orderBy('session_date', 'asc')
                    ->orderBy('starts_at', 'asc')
                    ->take(2)
                    ->get();
            }

            $nextClassRaw = $nextClassesRaw->first();

            $todayClassesRaw = (clone $sessionQuery)
                ->whereDate('session_date', today())
                ->orderBy('starts_at')
                ->get();

            $weekScheduleRaw = (clone $sessionQuery)
                ->whereBetween('session_date', [now()->startOfWeek()->toDateString(), now()->endOfWeek()->toDateString()])
                ->orderBy('session_date')
                ->orderBy('starts_at')
                ->get();

            $weekScheduleGrouped = [];
            foreach ($weekScheduleRaw as $s) {
                $d = \Carbon\Carbon::parse($s->session_date)->toDateString();
                if (!isset($weekScheduleGrouped[$d])) {
                    $weekScheduleGrouped[$d] = [];
                }
                $weekScheduleGrouped[$d][] = $transformStudentSession($s);
            }

            $upcomingSessionsRaw = (clone $sessionQuery)
                ->whereDate('session_date', '>=', today())
                ->orderBy('session_date')
                ->orderBy('starts_at')
                ->limit(20)
                ->get();

            $olderSessionsRaw = (clone $sessionQuery)
                ->whereDate('session_date', '<', today())
                ->orderBy('session_date', 'desc')
                ->orderBy('starts_at', 'desc')
                ->limit(20)
                ->get();

            $page = max(1, (int) $request->input('page', 1));
            $perPage = max(1, min(100, (int) $request->input('per_page', 50)));
            $fetchAll = $request->boolean('all');

            $totalSessions = (clone $sessionQuery)->count();
            $lastPage = $perPage > 0 ? (int) ceil($totalSessions / $perPage) : 1;

            if ($fetchAll) {
                $allSessionsRaw = (clone $sessionQuery)
                    ->orderBy('session_date', 'desc')
                    ->orderBy('starts_at', 'desc')
                    ->get();
            } else {
                $offset = ($page - 1) * $perPage;
                $allSessionsRaw = (clone $sessionQuery)
                    ->orderBy('session_date', 'desc')
                    ->orderBy('starts_at', 'desc')
                    ->offset($offset)
                    ->limit($perPage)
                    ->get();
            }

            // Build student's enrolled classes list (including private masterclasses)
            $privateClasses = Classes::with([
                'subject.courses',
                'staffs',
                'privateStudent',
                'privateEnrollment',
                'schedules.sessions' => fn($q) => $q->withCount(['views as views']),
                'schedules.sessions.attendances' => fn($q) => $q->where('student_id', $student->id),
            ])
                ->where('is_private', true)
                ->where('private_student_id', $student->id)
                ->whereIn('status', ['active', 'proposed', 'rescheduled', 'cancelled'])
                ->get();

            $publicClasses = collect([]);
            if ($hasActiveCourse) {
                $publicClasses = Classes::with([
                    'subject.courses',
                    'staffs',
                    'schedules.sessions' => fn($q) => $q->withCount(['views as views']),
                    'schedules.sessions.attendances' => fn($q) => $q->where('student_id', $student->id),
                ])
                    ->where('is_private', false)
                    ->whereIn('status', ['active', 'proposed', 'rescheduled', 'cancelled'])
                    ->where(function ($classQ) use ($subjectIds, $isOLevelStudent, $isJambStudent, $oLevelSubjectNames) {
                        $this->applyStudentPublicClassFilter($classQ, $subjectIds, $isOLevelStudent, $isJambStudent, $oLevelSubjectNames);
                    })
                    ->get();
            }

            $rawClasses = $privateClasses->concat($publicClasses)->unique('id')->values();

            $studentClasses = $rawClasses->map(function ($cls) use ($student) {
                $privEnrollment = $cls->privateEnrollment;
                $isPriv = (bool) ($cls->is_private || $cls->private_student_id);

                $startDate = $cls->schedules->min('start_date');
                $endDate = $cls->schedules->max('end_date');

                $allSessions = collect([]);
                if ($cls->schedules) {
                    foreach ($cls->schedules as $sched) {
                        if ($sched->sessions) {
                            $allSessions = $allSessions->concat($sched->sessions);
                        }
                    }
                }
                $allSessions = $allSessions->sortBy([
                    ['session_date', 'asc'],
                    ['starts_at', 'asc']
                ])->values();

                $joinUrl = ($cls->zoom_join_url) ?: ($cls->class_link);

                return [
                    'id' => $cls->id,
                    'title' => $cls->title,
                    'description' => $cls->description,
                    'status' => $cls->status ?? 'active',
                    'is_private' => $isPriv,
                    'private_student_id' => $cls->private_student_id,
                    'private_student' => $cls->privateStudent,
                    'private_enrollment' => $privEnrollment,
                    'start_date' => $startDate,
                    'end_date' => $endDate,
                    'class_link' => $joinUrl,
                    'zoom_meeting_id' => $cls->zoom_meeting_id,
                    'zoom_meeting_password' => $cls->zoom_meeting_password,
                    'zoom_join_url' => $cls->zoom_join_url,
                    'subject' => $cls->subject,
                    'staffs' => $cls->staffs,
                    'schedules' => $cls->schedules,
                    'sessions' => $allSessions,
                    'total_sessions' => $allSessions->count(),
                    'sessions_completed' => $privEnrollment ? $privEnrollment->sessions_completed : 0,
                    'session_quota' => $privEnrollment ? $privEnrollment->session_quota : $allSessions->count(),
                ];
            });

            return response()->json([
                'success' => true,
                'next_class' => $nextClassRaw ? $transformStudentSession($nextClassRaw) : null,
                'next_classes' => $nextClassesRaw->map($transformStudentSession)->values(),
                'today_classes' => $todayClassesRaw->map($transformStudentSession),
                'week_schedule' => $weekScheduleGrouped,
                'upcoming_sessions' => $upcomingSessionsRaw->map($transformStudentSession),
                'older_sessions' => $olderSessionsRaw->map($transformStudentSession),
                'sessions' => $allSessionsRaw->map($transformStudentSession),
                'classes' => $studentClasses,
                'pagination' => [
                    'current_page' => $page,
                    'per_page' => $perPage,
                    'total' => $totalSessions,
                    'last_page' => $lastPage,
                    'has_more' => $page < $lastPage,
                ],
                'current_page' => $page,
                'per_page' => $perPage,
                'total' => $totalSessions,
                'last_page' => $lastPage,
                'has_more' => $page < $lastPage,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch student schedule',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * (student) Get student calendar schedule
     **/
    public function studentCalenderSchedule(Request $request)
    {
        return $this->studentClassSchedule($request);
    }

    /**
     * Restrict public group masterclasses to the student's active enrolled subjects and exam tracks.
     */
    private function applyStudentPublicClassFilter($classQ, $subjectIds, bool $isOLevelStudent, bool $isJambStudent, $oLevelSubjectNames): void
    {
        if ($subjectIds->isEmpty() && (!$isOLevelStudent || $oLevelSubjectNames->isEmpty())) {
            $classQ->whereRaw('1 = 0');
            return;
        }

        // Prevent cross-track bleed when a subject is shared between JAMB and O-Level courses
        if (!$isOLevelStudent) {
            $classQ->whereRaw("LOWER(TRIM(COALESCE(title, ''))) NOT LIKE 'o-level%'")
                ->whereRaw("LOWER(TRIM(COALESCE(title, ''))) NOT LIKE 'waec%'")
                ->whereRaw("LOWER(TRIM(COALESCE(title, ''))) NOT LIKE 'neco%'")
                ->whereRaw("LOWER(TRIM(COALESCE(title, ''))) NOT LIKE 'gce%'");
        }
        if (!$isJambStudent) {
            $classQ->whereRaw("LOWER(TRIM(COALESCE(title, ''))) NOT LIKE 'jamb%'");
        }

        $classQ->where(function ($matchQ) use ($subjectIds, $isOLevelStudent, $oLevelSubjectNames) {
            if ($subjectIds->isNotEmpty()) {
                $matchQ->whereIn('subject_id', $subjectIds);
            }
            if ($isOLevelStudent && $oLevelSubjectNames->isNotEmpty()) {
                $matchQ->orWhere(function ($oQ) use ($oLevelSubjectNames) {
                    $oQ->whereRaw("LOWER(TRIM(COALESCE(title, ''))) LIKE 'o-level%'")
                        ->whereHas('subject', function ($sQ) use ($oLevelSubjectNames) {
                            $sQ->whereIn(DB::raw('LOWER(TRIM(name))'), $oLevelSubjectNames->all());
                        });
                });
            }
        });
    }

    private function formatStaffScheduleResponse($staff, $nextClass, $todayClasses, $weekSchedule, $upcomingSessions, $allSessions = null)
    {
        $isAdminOrStaff = $staff && in_array($staff->role, ['admin', 'advisor', 'tutor']);
        $subjectEnrollmentCache = [];

        $transformSession = function ($session) use ($staff, $isAdminOrStaff, &$subjectEnrollmentCache) {
            if (!$session)
                return null;

            $session->enrolled_students = collect([]);
            $session->enrolled_count = 0;

            $class = $session->class;
            if ($class) {
                $enrolled = $this->resolveClassEnrolledStudents($class, $subjectEnrollmentCache);
                $session->enrolled_students = $enrolled;
                $session->enrolled_count = $enrolled->count();
                $class->enrolled_students = $enrolled;
                $class->enrolled_count = $enrolled->count();

                // Always prefer the encrypted join_url (which includes ?pwd=...) for joining sessions
                $joinUrl = ($class->zoom_join_url) ?: ($session->class_link) ?: ($class->class_link);
                $session->class_link = $joinUrl;
                $session->zoom_meeting_id = $class->zoom_meeting_id;
                $session->zoom_meeting_password = $class->zoom_meeting_password;
                $session->zoom_join_url = $class->zoom_join_url;

                $classStatus = strtolower(trim($class->status ?? ''));
                $sessStatus = strtolower(trim($session->status ?? ''));

                if (in_array($classStatus, ['proposed', 'rescheduled', 'cancelled', 'canceled'], true)
                    && !in_array($sessStatus, ['completed', 'recorded', 'cancelled', 'canceled'], true)) {
                    $session->status = ($classStatus === 'canceled') ? 'cancelled' : $classStatus;
                }

                $status = strtolower((string) $session->status);
                $session->is_proposed = $status === 'proposed';
                $session->is_cancelled = in_array($status, ['cancelled', 'canceled'], true);
                $session->is_rescheduled = $status === 'rescheduled';
                $session->class_status = $classStatus ?: 'active';
            }

            // Ensure upcoming/scheduled sessions never leak stale or ghost attendance
            $sessionDate = $session->session_date ? \Carbon\Carbon::parse($session->session_date)->toDateString() : null;
            $todayDate = today()->toDateString();
            $isUpcoming = false;
            if ($sessionDate && $sessionDate > $todayDate) {
                $isUpcoming = true;
            } elseif ($sessionDate && $sessionDate === $todayDate && !empty($session->starts_at)) {
                $startTimeStr = substr($session->starts_at, 0, 5);
                $currentTimeStr = now('Africa/Lagos')->format('H:i');
                if ($startTimeStr > $currentTimeStr && $session->status !== 'completed' && $session->status !== 'recorded') {
                    $isUpcoming = true;
                }
            }

            if ($isUpcoming && $session->relationLoaded('attendances')) {
                $session->setRelation('attendances', collect([]));
            }

            return $session;
        };

        if ($nextClass) {
            $nextClass = $transformSession($nextClass);
        }

        if ($todayClasses) {
            $todayClasses = $todayClasses->map($transformSession);
        }

        if ($upcomingSessions) {
            $upcomingSessions = $upcomingSessions->map($transformSession);
        }

        if ($weekSchedule) {
            $weekSchedule = $weekSchedule->map(function ($sessions) use ($transformSession) {
                return $sessions->map($transformSession);
            });
        }

        $sessions = null;
        if ($allSessions) {
            $sessions = $allSessions->map($transformSession);
        }

        return [
            'next_class' => $nextClass,
            'today_classes' => $todayClasses,
            'week_schedule' => $weekSchedule,
            'upcoming_sessions' => $upcomingSessions,
            'sessions' => $sessions ?? $upcomingSessions,
        ];
    }
}
