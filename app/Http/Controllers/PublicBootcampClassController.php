<?php

namespace App\Http\Controllers;

use App\Models\BootcampClassJoin;
use App\Models\BootcampParticipant;
use App\Models\BootcampSubject;
use App\Models\Classes;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PublicBootcampClassController extends Controller
{
    /**
     * Public metadata for an unlisted Bootcamp class gateway link.
     * Mirrors Student Schedule cards while hiding raw host/join URLs until Join is clicked.
     */
    public function show(Request $request, string $token): JsonResponse
    {
        $bootcampSubject = BootcampSubject::with('subject.courses')
            ->where('join_token', $token)
            ->first();

        if (!$bootcampSubject) {
            return response()->json([
                'success' => false,
                'message' => 'This Bootcamp class link is invalid or has been refreshed by an Admin.',
            ], 404);
        }

        $classInfo = $this->resolveActiveGroupClass($bootcampSubject);
        $todayLagos = Carbon::now('Africa/Lagos')->toDateString();

        return response()->json([
            'success' => true,
            'data' => [
                'bootcamp_subject_id' => $bootcampSubject->id,
                'subject_id' => $bootcampSubject->subject_id,
                'subject_label' => $bootcampSubject->label,
                'exam_tag' => $bootcampSubject->exam_tag,
                'day_of_week' => $bootcampSubject->day_of_week,
                'class_title' => $classInfo['title'],
                'tutor_name' => $classInfo['tutor_name'],
                'schedule_text' => $classInfo['schedule_text'],
                'has_join_link' => !empty($classInfo['join_link']),
                'join_stats' => self::summarizeJoins($bootcampSubject->id, $todayLagos),
            ],
        ]);
    }

    /**
     * Record a student click/join (and detect rejoins cleanly) then return the live class URL.
     */
    public function join(Request $request, string $token): JsonResponse
    {
        $bootcampSubject = BootcampSubject::with('subject.courses')
            ->where('join_token', $token)
            ->first();

        if (!$bootcampSubject) {
            return response()->json([
                'success' => false,
                'message' => 'This Bootcamp class link is invalid or has been refreshed by an Admin.',
            ], 404);
        }

        $validated = $request->validate([
            'full_name' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:32'],
            'visitor_id' => ['nullable', 'string', 'max:64'],
        ]);

        $classInfo = $this->resolveActiveGroupClass($bootcampSubject);
        if (empty($classInfo['join_link'])) {
            return response()->json([
                'success' => false,
                'message' => 'No Zoom or Google Meet link is scheduled for this subject yet. Please check back before class starts.',
            ], 422);
        }

        $rawPhone = isset($validated['phone']) ? trim((string) $validated['phone']) : '';
        $phoneNormalized = $rawPhone !== '' ? BootcampParticipant::normalizePhone($rawPhone) : '';
        if (strlen($phoneNormalized) < 7) {
            $phoneNormalized = '';
        }

        $visitorId = isset($validated['visitor_id'])
            ? preg_replace('/[^A-Za-z0-9\-_]/', '', trim((string) $validated['visitor_id']))
            : '';
        $visitorId = substr($visitorId, 0, 64);

        $fullName = isset($validated['full_name'])
            ? preg_replace('/\s+/', ' ', trim((string) $validated['full_name']))
            : '';

        $participant = $phoneNormalized !== ''
            ? BootcampParticipant::where('phone_normalized', $phoneNormalized)->first()
            : null;

        if ($fullName === '' && $participant) {
            $fullName = (string) $participant->full_name;
        }

        if ($phoneNormalized !== '') {
            $identityKey = 'phone:' . $phoneNormalized;
        } elseif ($visitorId !== '') {
            $identityKey = 'visitor:' . $visitorId;
        } else {
            $identityKey = 'ip:' . hash('sha256', ($request->ip() ?? 'unknown') . '|' . substr((string) $request->userAgent(), 0, 120));
        }

        $todayLagos = Carbon::now('Africa/Lagos')->toDateString();
        $now = now();

        /** @var array{join: BootcampClassJoin, is_rejoin: bool} $result */
        $result = DB::transaction(function () use (
            $bootcampSubject,
            $todayLagos,
            $identityKey,
            $participant,
            $visitorId,
            $phoneNormalized,
            $fullName,
            $request,
            $now
        ) {
            $existing = BootcampClassJoin::query()
                ->where('bootcamp_subject_id', $bootcampSubject->id)
                ->whereDate('join_date', $todayLagos)
                ->where('identity_key', $identityKey)
                ->lockForUpdate()
                ->first();

            // If this browser clicked anonymously earlier today and now provides a phone number,
            // merge onto that existing row instead of double-counting it as a brand new student.
            if (!$existing && $phoneNormalized !== '' && $visitorId !== '') {
                $existing = BootcampClassJoin::query()
                    ->where('bootcamp_subject_id', $bootcampSubject->id)
                    ->whereDate('join_date', $todayLagos)
                    ->where('identity_key', 'visitor:' . $visitorId)
                    ->lockForUpdate()
                    ->first();
            }

            if ($existing) {
                $updates = [
                    'identity_key' => $identityKey,
                    'click_count' => ((int) $existing->click_count) + 1,
                    'last_joined_at' => $now,
                ];
                if ($participant && !$existing->participant_id) {
                    $updates['participant_id'] = $participant->id;
                }
                if ($phoneNormalized !== '' && !$existing->phone_normalized) {
                    $updates['phone_normalized'] = $phoneNormalized;
                }
                if ($visitorId !== '' && !$existing->visitor_id) {
                    $updates['visitor_id'] = $visitorId;
                }
                if ($fullName !== '' && (!$existing->full_name || $existing->full_name === 'Bootcamp Guest')) {
                    $updates['full_name'] = $fullName;
                }
                $existing->update($updates);

                return ['join' => $existing->fresh(), 'is_rejoin' => true];
            }

            $created = BootcampClassJoin::create([
                'bootcamp_subject_id' => $bootcampSubject->id,
                'join_date' => $todayLagos,
                'identity_key' => $identityKey,
                'participant_id' => $participant?->id,
                'visitor_id' => $visitorId !== '' ? $visitorId : null,
                'phone_normalized' => $phoneNormalized !== '' ? $phoneNormalized : null,
                'full_name' => $fullName !== '' ? $fullName : 'Bootcamp Guest',
                'click_count' => 1,
                'first_joined_at' => $now,
                'last_joined_at' => $now,
                'ip_address' => $request->ip(),
                'user_agent' => substr((string) $request->userAgent(), 0, 255),
            ]);

            return ['join' => $created, 'is_rejoin' => false];
        });

        $join = $result['join'];
        $isRejoin = $result['is_rejoin'];

        return response()->json([
            'success' => true,
            'message' => $isRejoin
                ? "Welcome back! Rejoin #{$join->rejoin_count} recorded. Opening live class..."
                : 'Attendance recorded! Opening live class...',
            'data' => [
                'join_url' => $classInfo['join_link'],
                'is_rejoin' => $isRejoin,
                'click_count' => (int) $join->click_count,
                'rejoin_count' => (int) $join->rejoin_count,
                'join_stats' => self::summarizeJoins($bootcampSubject->id, $todayLagos),
            ],
        ]);
    }

    /**
     * Shared summary metrics for a Bootcamp subject on a given date.
     */
    public static function summarizeJoins(int $bootcampSubjectId, string $dateYmd): array
    {
        $rows = BootcampClassJoin::query()
            ->where('bootcamp_subject_id', $bootcampSubjectId)
            ->whereDate('join_date', $dateYmd)
            ->get(['click_count']);

        $uniqueStudents = $rows->count();
        $totalClicks = (int) $rows->sum('click_count');
        $rejoins = max(0, $totalClicks - $uniqueStudents);
        $rejoiningStudents = $rows->filter(fn ($r) => (int) $r->click_count > 1)->count();

        return [
            'date' => $dateYmd,
            'unique_students' => $uniqueStudents,
            'total_clicks' => $totalClicks,
            'rejoins' => $rejoins,
            'rejoining_students' => $rejoiningStudents,
        ];
    }

    /**
     * Find the active group MasterClass linked to this Bootcamp subject.
     */
    private function resolveActiveGroupClass(BootcampSubject $bootcampSubject): array
    {
        $classes = Classes::with(['staffs', 'schedules.sessions', 'sessions'])
            ->where('subject_id', $bootcampSubject->subject_id)
            ->where(function ($q) {
                $q->whereNull('is_private')->orWhere('is_private', false);
            })
            ->whereNull('private_student_id')
            ->orderByDesc('id')
            ->get();

        $activeClass = $classes->first(function (Classes $cls) {
            $status = strtolower(trim((string) ($cls->status ?? 'active')));
            return !in_array($status, ['cancelled', 'canceled', 'inactive'], true);
        });

        if (!$activeClass) {
            return [
                'title' => $bootcampSubject->label,
                'tutor_name' => 'Assigned Tutor',
                'schedule_text' => $bootcampSubject->day_of_week
                    ? ucfirst($bootcampSubject->day_of_week) . ' Class'
                    : 'Schedule pending',
                'join_link' => '',
            ];
        }

        // Extract join URL (class-level fallback or scheduled session class_link)
        $joinLink = (string) ($activeClass->zoom_join_url ?: ($activeClass->class_link ?? ''));
        if ($joinLink === '' && $activeClass->sessions) {
            $sessionWithLink = $activeClass->sessions
                ->sortByDesc('session_date')
                ->first(fn ($sess) => !empty($sess->class_link) || !empty($sess->zoom_join_url));
            if ($sessionWithLink) {
                $joinLink = (string) ($sessionWithLink->zoom_join_url ?: $sessionWithLink->class_link);
            }
        }
        if ($joinLink === '' && $activeClass->schedules) {
            foreach ($activeClass->schedules as $sched) {
                foreach ($sched->sessions ?? [] as $sess) {
                    $cand = (string) ($sess->zoom_join_url ?: ($sess->class_link ?? ''));
                    if ($cand !== '') {
                        $joinLink = $cand;
                        break 2;
                    }
                }
            }
        }

        // Extract lead tutor name
        $tutor = $activeClass->staffs->first(function ($s) {
            $role = strtolower((string) ($s->pivot->role ?? $s->role ?? ''));
            return in_array($role, ['lead', 'tutor', 'instructor'], true);
        }) ?: $activeClass->staffs->first();

        $tutorName = $tutor
            ? trim(($tutor->firstname ?? '') . ' ' . ($tutor->surname ?? ''))
            : 'Assigned Tutor';
        if ($tutorName === '') {
            $tutorName = 'Assigned Tutor';
        }

        // Extract matching schedule text
        $preferredDay = strtolower(trim((string) ($bootcampSubject->day_of_week ?? '')));
        $sched = ($preferredDay !== ''
            ? $activeClass->schedules->first(fn ($s) => strtolower(trim((string) $s->day_of_week)) === $preferredDay)
            : null) ?: $activeClass->schedules->first();

        $scheduleText = 'Flexible Schedule';
        if ($sched) {
            $dayLabel = $sched->day_of_week ? ucfirst((string) $sched->day_of_week) : '';
            $startLabel = $sched->start_time ? Carbon::parse($sched->start_time)->format('g:i A') : '';
            $endLabel = $sched->end_time ? Carbon::parse($sched->end_time)->format('g:i A') : '';
            $timeRange = trim($startLabel . ($endLabel ? " - {$endLabel}" : ''));
            $scheduleText = trim($dayLabel . ($timeRange ? " • {$timeRange}" : '')) ?: 'Flexible Schedule';
        }

        return [
            'title' => (string) ($activeClass->title ?: $bootcampSubject->label),
            'tutor_name' => $tutorName,
            'schedule_text' => $scheduleText,
            'join_link' => trim($joinLink),
        ];
    }
}
