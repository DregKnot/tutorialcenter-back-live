<?php

namespace App\Http\Controllers;

use App\Models\BootcampClassJoin;
use App\Models\BootcampParticipant;
use App\Models\BootcampSchedule;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PublicBootcampClassController extends Controller
{
    /**
     * Public metadata for an unlisted Bootcamp class gateway link mirroring a MasterClass schedule.
     */
    public function show(Request $request, string $token): JsonResponse
    {
        $bootcampSchedule = BootcampSchedule::with([
            'classSchedule.class.subject.courses',
            'classSchedule.class.staffs',
            'classSchedule.class.sessions',
            'classSchedule.sessions',
        ])->where('join_token', $token)->first();

        if (!$bootcampSchedule || !$bootcampSchedule->classSchedule || !$bootcampSchedule->classSchedule->class) {
            return response()->json([
                'success' => false,
                'message' => 'This Bootcamp class link is invalid or has been refreshed by an Admin.',
            ], 404);
        }

        $classInfo = BootcampSchedule::extractScheduleMeta($bootcampSchedule->classSchedule);
        $todayLagos = Carbon::now('Africa/Lagos')->toDateString();

        return response()->json([
            'success' => true,
            'data' => [
                'bootcamp_schedule_id' => $bootcampSchedule->id,
                'class_schedule_id' => $bootcampSchedule->class_schedule_id,
                'subject_id' => $classInfo['subject_id'],
                'subject_label' => $classInfo['label'],
                'exam_tag' => $classInfo['exam_tag'],
                'day_of_week' => $classInfo['day_of_week'],
                'class_title' => $classInfo['class_title'],
                'tutor_name' => $classInfo['tutor_name'],
                'schedule_text' => $classInfo['schedule_text'],
                'has_join_link' => !empty($classInfo['join_link']),
                'join_stats' => self::summarizeJoins($bootcampSchedule->id, $todayLagos),
            ],
        ]);
    }

    /**
     * Record a student click/join (and detect rejoins cleanly) then return the live class URL.
     */
    public function join(Request $request, string $token): JsonResponse
    {
        $bootcampSchedule = BootcampSchedule::with([
            'classSchedule.class.subject.courses',
            'classSchedule.class.staffs',
            'classSchedule.class.sessions',
            'classSchedule.sessions',
        ])->where('join_token', $token)->first();

        if (!$bootcampSchedule || !$bootcampSchedule->classSchedule || !$bootcampSchedule->classSchedule->class) {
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

        $classInfo = BootcampSchedule::extractScheduleMeta($bootcampSchedule->classSchedule);
        if (empty($classInfo['join_link'])) {
            return response()->json([
                'success' => false,
                'message' => 'No Zoom or Google Meet link is scheduled for this class yet. Please check back before class starts.',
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
        $visitorId = substr($visitorId, 0, 56);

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
            $identityKey = substr('phone:' . $phoneNormalized, 0, 64);
        } elseif ($visitorId !== '') {
            $identityKey = 'visitor:' . $visitorId;
        } else {
            $identityKey = 'ip:' . substr(hash('sha256', ($request->ip() ?? 'unknown') . '|' . substr((string) $request->userAgent(), 0, 120)), 0, 56);
        }

        $todayLagos = Carbon::now('Africa/Lagos')->toDateString();
        $now = now();

        /** @var array{join: BootcampClassJoin, is_rejoin: bool} $result */
        $result = DB::transaction(function () use (
            $bootcampSchedule,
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
                ->where('bootcamp_schedule_id', $bootcampSchedule->id)
                ->whereDate('join_date', $todayLagos)
                ->where('identity_key', $identityKey)
                ->lockForUpdate()
                ->first();

            if (!$existing && $phoneNormalized !== '' && $visitorId !== '') {
                $existing = BootcampClassJoin::query()
                    ->where('bootcamp_schedule_id', $bootcampSchedule->id)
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
                'bootcamp_schedule_id' => $bootcampSchedule->id,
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
                'join_stats' => self::summarizeJoins($bootcampSchedule->id, $todayLagos),
            ],
        ]);
    }

    public static function summarizeJoins(int $bootcampScheduleId, string $dateYmd): array
    {
        $rows = BootcampClassJoin::query()
            ->where('bootcamp_schedule_id', $bootcampScheduleId)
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
}
