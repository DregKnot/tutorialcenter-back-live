<?php

namespace App\Http\Controllers;

use App\Models\BootcampCbt;
use App\Models\BootcampCbtAttempt;
use App\Services\BootcampSubjectPerformance;
use App\Models\BootcampCbtQuestion;
use App\Models\BootcampClassJoin;
use App\Models\BootcampParticipant;
use App\Models\BootcampSchedule;
use App\Models\ClassSchedule;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class AdminBootcampController extends Controller
{
    /**
     * List mirrored Master Class schedule bookmarks for Bootcamp with live tutor/schedule/link
     * and today's join & rejoin metrics — only returning schedules explicitly saved to Bootcamp.
     */
    public function schedules(Request $request): JsonResponse
    {
        $dateYmd = $this->resolveFilterDateYmd($request->query('date'));

        $items = BootcampSchedule::with([
            'classSchedule.class.subject.courses',
            'classSchedule.class.staffs',
            'classSchedule.class.sessions',
            'classSchedule.sessions',
        ])
            ->orderBy('display_order')
            ->orderBy('id')
            ->get();

        $joinStatsBySchedule = collect();
        $scheduleIds = $items->pluck('id')->all();
        if (!empty($scheduleIds)) {
            $joinStatsBySchedule = BootcampClassJoin::query()
                ->whereIn('bootcamp_schedule_id', $scheduleIds)
                ->whereDate('join_date', $dateYmd)
                ->get(['bootcamp_schedule_id', 'click_count'])
                ->groupBy('bootcamp_schedule_id')
                ->map(function ($rows) use ($dateYmd) {
                    $unique = $rows->count();
                    $totalClicks = (int) $rows->sum('click_count');
                    return [
                        'date' => $dateYmd,
                        'unique_students' => $unique,
                        'total_clicks' => $totalClicks,
                        'rejoins' => max(0, $totalClicks - $unique),
                        'rejoining_students' => $rows->filter(fn ($r) => (int) $r->click_count > 1)->count(),
                    ];
                });
        }

        $mapped = $items
            ->filter(fn (BootcampSchedule $item) => $item->classSchedule && $item->classSchedule->class)
            ->values()
            ->map(function (BootcampSchedule $item) use ($joinStatsBySchedule, $dateYmd) {
                return $this->formatScheduleBookmark(
                    $item,
                    $joinStatsBySchedule->get($item->id, [
                        'date' => $dateYmd,
                        'unique_students' => 0,
                        'total_clicks' => 0,
                        'rejoins' => 0,
                        'rejoining_students' => 0,
                    ])
                );
            });

        return response()->json([
            'success' => true,
            'data' => $mapped,
        ]);
    }

    /**
     * List active group Master Class schedules not yet mirrored into Bootcamp.
     * Used only when the Admin opens "Add Schedule" — avoids pulling all platform classes on page load.
     */
    public function availableSchedules(): JsonResponse
    {
        $alreadyMirroredIds = BootcampSchedule::pluck('class_schedule_id')->all();

        $query = ClassSchedule::with([
            'class.subject.courses',
            'class.staffs',
            'class.sessions',
            'sessions',
        ])
            ->whereHas('class', function ($q) {
                $q->where('status', 'active');
                if (Schema::hasColumn('classes', 'is_private')) {
                    $q->where(function ($pq) {
                        $pq->whereNull('is_private')->orWhere('is_private', false);
                    });
                }
                if (Schema::hasColumn('classes', 'private_student_id')) {
                    $q->whereNull('private_student_id');
                }
            })
            ->orderBy('day_of_week')
            ->orderBy('start_time');

        if (!empty($alreadyMirroredIds)) {
            $query->whereNotIn('id', $alreadyMirroredIds);
        }

        $available = $query->get()->map(fn (ClassSchedule $sched) => BootcampSchedule::extractScheduleMeta($sched));

        return response()->json([
            'success' => true,
            'data' => $available,
        ]);
    }

    /**
     * Mirror an already-created active group Master Class schedule into Bootcamp.
     */
    public function storeSchedule(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'class_schedule_id' => [
                'required',
                'integer',
                'exists:class_schedules,id',
                Rule::unique('bootcamp_schedules', 'class_schedule_id'),
            ],
        ], [
            'class_schedule_id.unique' => 'This Master Class schedule has already been added to Bootcamp.',
        ]);

        $classSchedule = ClassSchedule::with(['class.subject.courses', 'class.staffs'])
            ->findOrFail((int) $validated['class_schedule_id']);
        $parentClass = $classSchedule->class;

        if (
            !$parentClass
            || $parentClass->is_private
            || $parentClass->private_student_id
            || in_array(strtolower((string) $parentClass->status), ['inactive', 'cancelled', 'canceled'], true)
        ) {
            return response()->json([
                'success' => false,
                'message' => 'Only active group Master Class schedules can be added to Bootcamp.',
            ], 422);
        }

        $nextOrder = ((int) BootcampSchedule::max('display_order')) + 1;
        $todayYmd = Carbon::now('Africa/Lagos')->toDateString();

        $item = BootcampSchedule::create([
            'class_schedule_id' => $classSchedule->id,
            'display_order' => $nextOrder,
            'join_token' => Str::random(32),
        ]);

        $item->load([
            'classSchedule.class.subject.courses',
            'classSchedule.class.staffs',
            'classSchedule.class.sessions',
            'classSchedule.sessions',
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Class schedule mirrored into Bootcamp.',
            'data' => $this->formatScheduleBookmark($item, [
                'date' => $todayYmd,
                'unique_students' => 0,
                'total_clicks' => 0,
                'rejoins' => 0,
                'rejoining_students' => 0,
            ]),
        ], 201);
    }

    /**
     * Rotate a mirrored schedule's tracked class link token without losing join analytics.
     */
    public function regenerateScheduleToken(int $id): JsonResponse
    {
        $item = BootcampSchedule::findOrFail($id);
        $item->update(['join_token' => Str::random(32)]);

        return response()->json([
            'success' => true,
            'message' => 'Tracked class link regenerated.',
            'data' => [
                'id' => $item->id,
                'join_token' => $item->join_token,
            ],
        ]);
    }

    /**
     * View class link attendance (unique joiners vs rejoins) for a mirrored schedule on a given date.
     */
    public function scheduleJoins(Request $request, int $id): JsonResponse
    {
        $item = BootcampSchedule::with(['classSchedule.class.subject.courses'])->findOrFail($id);
        $dateYmd = $this->resolveFilterDateYmd($request->query('date'));

        $rows = BootcampClassJoin::query()
            ->with('participant:id,full_name,phone_raw')
            ->where('bootcamp_schedule_id', $item->id)
            ->whereDate('join_date', $dateYmd)
            ->orderByDesc('last_joined_at')
            ->get();

        $uniqueStudents = $rows->count();
        $totalClicks = (int) $rows->sum('click_count');
        $formatted = $this->formatScheduleBookmark($item, [
            'date' => $dateYmd,
            'unique_students' => $uniqueStudents,
            'total_clicks' => $totalClicks,
            'rejoins' => max(0, $totalClicks - $uniqueStudents),
            'rejoining_students' => $rows->filter(fn ($r) => (int) $r->click_count > 1)->count(),
        ]);

        return response()->json([
            'success' => true,
            'data' => [
                'schedule' => [
                    'id' => $formatted['id'],
                    'class_schedule_id' => $formatted['class_schedule_id'],
                    'label' => $formatted['label'],
                    'day_of_week' => $formatted['day_of_week'],
                ],
                'summary' => $formatted['join_stats'],
                'joins' => $rows->map(function (BootcampClassJoin $row) {
                    return [
                        'id' => $row->id,
                        'full_name' => $row->participant?->full_name ?: ($row->full_name ?: 'Bootcamp Guest'),
                        'phone' => $row->participant?->phone_raw ?: ($row->phone_normalized ?: 'Anonymous browser'),
                        'click_count' => (int) $row->click_count,
                        'rejoin_count' => (int) $row->rejoin_count,
                        'is_rejoin' => ((int) $row->click_count) > 1,
                        'first_joined_at' => $row->first_joined_at?->toIso8601String(),
                        'last_joined_at' => $row->last_joined_at?->toIso8601String(),
                    ];
                })->values(),
            ],
        ]);
    }

    private function resolveFilterDateYmd(?string $rawDate): string
    {
        if ($rawDate && preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($rawDate))) {
            return trim($rawDate);
        }

        return Carbon::now('Africa/Lagos')->toDateString();
    }

    /**
     * Unmirror a Master Class schedule from Bootcamp (keeps Master Classes and past CBT records intact).
     */
    public function destroySchedule(int $id): JsonResponse
    {
        $item = BootcampSchedule::findOrFail($id);
        $item->delete();

        return response()->json([
            'success' => true,
            'message' => 'Schedule removed from Bootcamp.',
        ]);
    }

    private function formatScheduleBookmark(BootcampSchedule $item, array $joinStats): array
    {
        $meta = $item->classSchedule
            ? BootcampSchedule::extractScheduleMeta($item->classSchedule)
            : [
                'class_schedule_id' => $item->class_schedule_id,
                'class_id' => null,
                'subject_id' => null,
                'label' => 'Mirrored Schedule',
                'exam_tag' => 'MASTERCLASS',
                'class_title' => 'Master Class',
                'tutor_name' => 'Assigned Tutor',
                'day_of_week' => null,
                'start_time' => null,
                'end_time' => null,
                'schedule_text' => 'Flexible Schedule',
                'join_link' => '',
                'subject' => null,
            ];

        return array_merge($meta, [
            'id' => $item->id,
            'display_order' => $item->display_order,
            'join_token' => $item->join_token,
            'join_stats' => $joinStats,
        ]);
    }

    /**
     * List all Bootcamp CBTs with question/attempt summary counts (without N+1 queries).
     */
    public function index(): JsonResponse
    {
        $cbts = BootcampCbt::query()
            ->with('subject.courses')
            ->withCount([
                'questions',
                'attempts as submitted_attempts_count' => function ($q) {
                    $q->whereNotNull('submitted_at');
                },
            ])
            ->orderByDesc('exam_date')
            ->orderByDesc('id')
            ->get();

        $cbtIds = $cbts->pluck('id')->all();
        $topAttemptByCbt = collect();
        if (!empty($cbtIds)) {
            $topAttemptByCbt = BootcampCbtAttempt::query()
                ->with('participant:id,full_name')
                ->whereIn('bootcamp_cbt_id', $cbtIds)
                ->whereNotNull('submitted_at')
                ->orderByDesc('score')
                ->orderBy('time_taken_seconds')
                ->orderBy('submitted_at')
                ->orderBy('id')
                ->get()
                ->groupBy('bootcamp_cbt_id')
                ->map->first();
        }

        $mapped = $cbts->map(function (BootcampCbt $cbt) use ($topAttemptByCbt) {
            /** @var BootcampCbtAttempt|null $topAttempt */
            $topAttempt = $topAttemptByCbt->get($cbt->id);
            $examDate = optional($cbt->exam_date)->format('Y-m-d');

            return [
                'id' => $cbt->id,
                'title' => $cbt->title,
                'subject_id' => $cbt->subject_id,
                'subject_track' => $cbt->subject_track,
                'subject_label' => $cbt->subject_label,
                'exam_date' => $examDate,
                'cbt_date' => $examDate,
                'access_token' => $cbt->access_token,
                'duration_minutes' => $cbt->duration_minutes,
                'starts_at' => $cbt->starts_at?->toIso8601String(),
                'expires_at' => $cbt->expires_at?->toIso8601String(),
                'is_active' => $cbt->is_active,
                'is_open' => $cbt->isCurrentlyOpen(),
                'questions_count' => $cbt->questions_count,
                'submitted_attempts_count' => $cbt->submitted_attempts_count,
                'top_scorer' => $topAttempt ? [
                    'full_name' => $topAttempt->participant?->full_name,
                    'score' => $topAttempt->score,
                    'total_questions' => $topAttempt->total_questions,
                ] : null,
                'created_at' => $cbt->created_at?->toIso8601String(),
            ];
        });

        return response()->json([
            'success' => true,
            'data' => $mapped,
        ]);
    }

    /**
     * Show a single Bootcamp CBT with full editable questions and submitted results.
     */
    public function show(int $id): JsonResponse
    {
        $cbt = BootcampCbt::with(['subject.courses', 'questions'])->findOrFail($id);
        $cbt->questions->each->makeVisible(['correct_option', 'explanation']);

        $attempts = BootcampCbtAttempt::query()
            ->with('participant:id,full_name,phone_raw')
            ->where('bootcamp_cbt_id', $cbt->id)
            ->whereNotNull('submitted_at')
            ->orderByDesc('score')
            ->orderBy('time_taken_seconds')
            ->orderBy('submitted_at')
            ->orderBy('id')
            ->get()
            ->values()
            ->map(function (BootcampCbtAttempt $attempt, int $index) {
                return [
                    'rank' => $index + 1,
                    'id' => $attempt->id,
                    'participant_id' => $attempt->participant_id,
                    'full_name' => $attempt->participant?->full_name ?? 'Participant',
                    'phone' => $attempt->participant?->phone_raw ?? '',
                    'score' => $attempt->score,
                    'total_questions' => $attempt->total_questions,
                    'answer_breakdown' => $attempt->answerBreakdown(),
                    'time_taken_seconds' => $attempt->time_taken_seconds,
                    'submitted_at' => $attempt->submitted_at?->toIso8601String(),
                ];
            });

        return response()->json([
            'success' => true,
            'data' => [
                'cbt' => $cbt,
                'questions' => $cbt->questions,
                'attempts' => $attempts,
            ],
        ]);
    }

    /**
     * Create a new Bootcamp CBT with optional questions.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $this->validateCbtPayload($request, false);
        $questionError = $this->validateQuestionAnswerKeys($validated['questions'] ?? []);
        if ($questionError) {
            return response()->json([
                'success' => false,
                'message' => $questionError,
            ], 422);
        }

        $examDate = $validated['exam_date'] ?? $validated['cbt_date'] ?? $validated['week_start_date'];
        $startsAt = $this->parseDateTimeForAppTimezone($validated['starts_at'] ?? null);
        $expiresAt = $this->parseDateTimeForAppTimezone($validated['expires_at'] ?? null);

        $cbt = DB::transaction(function () use ($validated, $request, $examDate, $startsAt, $expiresAt) {
            $cbt = BootcampCbt::create([
                'title' => trim($validated['title']),
                'subject_id' => $validated['subject_id'] ?? null,
                'subject_track' => $validated['subject_track'] ?? null,
                'exam_date' => $examDate,
                'access_token' => BootcampCbt::generateUniqueToken(),
                'duration_minutes' => $validated['duration_minutes'] ?? 20,
                'starts_at' => $startsAt,
                'expires_at' => $expiresAt,
                'is_active' => $validated['is_active'] ?? true,
                'created_by_staff_id' => $request->user()?->id,
            ]);

            if (!empty($validated['questions'])) {
                $this->syncQuestions($cbt, $validated['questions']);
            }

            return $cbt;
        });

        $cbt->load(['subject.courses', 'questions']);
        $cbt->questions->each->makeVisible(['correct_option', 'explanation']);

        return response()->json([
            'success' => true,
            'message' => 'Bootcamp CBT created successfully.',
            'data' => $cbt,
        ], 201);
    }

    /**
     * Update a Bootcamp CBT and optionally replace its questions.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $cbt = BootcampCbt::findOrFail($id);
        $validated = $this->validateCbtPayload($request, true);
        if (array_key_exists('questions', $validated)) {
            $questionError = $this->validateQuestionAnswerKeys($validated['questions'] ?? []);
            if ($questionError) {
                return response()->json([
                    'success' => false,
                    'message' => $questionError,
                ], 422);
            }
        }

        DB::transaction(function () use ($cbt, $validated) {
            $updateData = [];
            foreach (['title', 'subject_id', 'subject_track', 'duration_minutes', 'is_active'] as $field) {
                if (array_key_exists($field, $validated)) {
                    $updateData[$field] = is_string($validated[$field]) ? trim($validated[$field]) : $validated[$field];
                }
            }
            if (array_key_exists('starts_at', $validated)) {
                $updateData['starts_at'] = $this->parseDateTimeForAppTimezone($validated['starts_at']);
            }
            if (array_key_exists('expires_at', $validated)) {
                $updateData['expires_at'] = $this->parseDateTimeForAppTimezone($validated['expires_at']);
            }
            $incomingDate = $validated['exam_date'] ?? $validated['cbt_date'] ?? $validated['week_start_date'] ?? null;
            if (!empty($incomingDate)) {
                $updateData['exam_date'] = trim((string) $incomingDate);
            }

            if (!empty($updateData)) {
                $cbt->update($updateData);
            }

            if (array_key_exists('questions', $validated)) {
                $this->syncQuestions($cbt, $validated['questions'] ?? []);
            }
        });

        $cbt->refresh()->load(['subject.courses', 'questions']);
        $cbt->questions->each->makeVisible(['correct_option', 'explanation']);

        return response()->json([
            'success' => true,
            'message' => 'Bootcamp CBT updated successfully.',
            'data' => $cbt,
        ]);
    }

    /**
     * Toggle active status of a Bootcamp CBT.
     */
    public function toggleActive(int $id): JsonResponse
    {
        $cbt = BootcampCbt::findOrFail($id);
        $cbt->update(['is_active' => !$cbt->is_active]);

        return response()->json([
            'success' => true,
            'message' => $cbt->is_active ? 'CBT link activated.' : 'CBT link paused.',
            'data' => $cbt->load('subject.courses'),
        ]);
    }

    /**
     * Regenerate the unlisted access token (invalidating the previous link).
     */
    public function regenerateToken(int $id): JsonResponse
    {
        $cbt = BootcampCbt::findOrFail($id);
        $cbt->update(['access_token' => BootcampCbt::generateUniqueToken()]);

        return response()->json([
            'success' => true,
            'message' => 'A new unlisted CBT link has been generated.',
            'data' => $cbt->load('subject.courses'),
        ]);
    }

    /**
     * Delete a Bootcamp CBT.
     */
    public function destroy(int $id): JsonResponse
    {
        $cbt = BootcampCbt::findOrFail($id);
        $cbt->delete();

        return response()->json([
            'success' => true,
            'message' => 'Bootcamp CBT deleted.',
        ]);
    }

    /**
     * List registered Bootcamp participants with search and attempt counts.
     */
    public function participants(Request $request): JsonResponse
    {
        $search = trim((string) $request->query('search', ''));

        $query = BootcampParticipant::query()
            ->withCount([
                'attempts as completed_cbts_count' => function ($q) {
                    $q->whereNotNull('submitted_at');
                },
            ])
            ->withSum([
                'attempts as total_points' => function ($q) {
                    $q->whereNotNull('submitted_at');
                },
            ], 'score')
            ->orderByDesc('last_seen_at')
            ->orderByDesc('id');

        if ($search !== '') {
            $normalized = BootcampParticipant::normalizePhone($search);
            $query->where(function ($q) use ($search, $normalized) {
                $q->where('full_name', 'LIKE', "%{$search}%")
                  ->orWhere('phone_raw', 'LIKE', "%{$search}%");
                if ($normalized !== '') {
                    $q->orWhere('phone_normalized', 'LIKE', "%{$normalized}%");
                }
            });
        }

        $participants = $query->limit(200)->get()->map(function (BootcampParticipant $p) {
            return [
                'id' => $p->id,
                'full_name' => $p->full_name,
                'phone_raw' => $p->phone_raw,
                'completed_cbts_count' => (int) ($p->completed_cbts_count ?? 0),
                'total_points' => (int) ($p->total_points ?? 0),
                'last_seen_at' => $p->last_seen_at?->toIso8601String(),
                'created_at' => $p->created_at?->toIso8601String(),
            ];
        });

        return response()->json([
            'success' => true,
            'data' => $participants,
        ]);
    }

    /**
     * Show a participant's completed Bootcamp tests grouped by subject.
     */
    public function participantSubjectPerformance(Request $request, int $id, BootcampSubjectPerformance $performance): JsonResponse
    {
        // The shared staff middleware also grants GET access to support/preview roles.
        // Restrict this new student-level report before performing any lookup.
        $staffUser = $request->user('staff') ?? $request->user();
        $role = strtolower(trim((string) $staffUser?->role));
        abort_unless(in_array($role, ['admin', 'coo'], true), 403);

        $participant = BootcampParticipant::query()->select('id')->findOrFail($id);
        $attempts = $participant->attempts()
            ->select(['id', 'bootcamp_cbt_id', 'score', 'total_questions', 'answers', 'time_taken_seconds', 'submitted_at'])
            ->with(['cbt:id,title,subject_id,subject_track', 'cbt.subject.courses'])
            ->whereNotNull('submitted_at')
            ->get();

        return response()->json([
            'success' => true,
            'data' => $performance->summarize($attempts),
        ])->header('Cache-Control', 'private, no-store');
    }

    /**
     * Reset a participant's 4-digit secret PIN so an admin can share it via WhatsApp.
     */
    public function resetParticipantPin(int $id): JsonResponse
    {
        $participant = BootcampParticipant::findOrFail($id);
        $newPin = str_pad((string) random_int(1000, 9999), 4, '0', STR_PAD_LEFT);

        $participant->update([
            'pin_hash' => Hash::make($newPin),
        ]);

        return response()->json([
            'success' => true,
            'message' => "New secret PIN generated for {$participant->full_name}.",
            'data' => [
                'participant_id' => $participant->id,
                'full_name' => $participant->full_name,
                'phone_raw' => $participant->phone_raw,
                'new_pin' => $newPin,
            ],
        ]);
    }

    /**
     * Upload an optional question diagram image for Bootcamp CBTs.
     */
    public function uploadImage(Request $request): JsonResponse
    {
        $request->validate([
            'image' => ['required', 'file', 'image', 'mimes:jpeg,png,jpg,webp,gif,svg', 'max:5120'],
        ]);

        $path = $request->file('image')->store('bootcamp_cbt_images', 'public');
        $relativeUrl = Storage::url($path);
        $fullUrl = asset($relativeUrl);

        return response()->json([
            'success' => true,
            'path' => $path,
            'relative_url' => $relativeUrl,
            'url' => $fullUrl,
        ], 201);
    }

    private function validateCbtPayload(Request $request, bool $isUpdate): array
    {
        $reqRule = $isUpdate ? 'sometimes' : 'required';

        $expiresRules = ['nullable', 'date'];
        if ($request->filled('starts_at') && $request->filled('expires_at')) {
            $expiresRules[] = 'after_or_equal:starts_at';
        }

        return $request->validate([
            'title' => [$reqRule, 'string', 'max:255'],
            'subject_id' => $isUpdate
                ? ['sometimes', 'integer', 'exists:subjects,id']
                : ['required_without:subject_track', 'nullable', 'integer', 'exists:subjects,id'],
            'subject_track' => ['nullable', 'string', 'max:64'],
            'exam_date' => $isUpdate ? ['nullable', 'date'] : ['required_without_all:cbt_date,week_start_date', 'nullable', 'date'],
            'cbt_date' => ['nullable', 'date'],
            'week_start_date' => ['nullable', 'date'],
            'duration_minutes' => ['nullable', 'integer', 'min:1', 'max:180'],
            'starts_at' => ['nullable', 'date'],
            'expires_at' => $expiresRules,
            'is_active' => ['nullable', 'boolean'],
            'questions' => ['nullable', 'array'],
            'questions.*.id' => ['nullable', 'integer'],
            'questions.*.passage_text' => ['nullable', 'string'],
            'questions.*.question_text' => ['required_with:questions', 'string'],
            'questions.*.image_url' => ['nullable', 'string', 'max:500'],
            'questions.*.options' => ['required_with:questions', 'array', 'min:2', 'max:6'],
            'questions.*.options.*.key' => ['required', 'string', 'max:10'],
            'questions.*.options.*.text' => ['required', 'string'],
            'questions.*.correct_option' => ['required_with:questions', 'string', 'max:10'],
            'questions.*.explanation' => ['nullable', 'string'],
        ]);
    }

    /**
     * Ensure each question's correct_option key matches one of its non-empty option keys.
     */
    private function validateQuestionAnswerKeys(array $questions): ?string
    {
        foreach (array_values($questions) as $index => $q) {
            $optionKeys = array_map(
                fn ($opt) => strtoupper(trim((string) ($opt['key'] ?? ''))),
                $q['options'] ?? []
            );
            $correctKey = strtoupper(trim((string) ($q['correct_option'] ?? '')));

            if ($correctKey === '' || !in_array($correctKey, $optionKeys, true)) {
                $num = $index + 1;
                return "Question #{$num}'s marked correct answer ({$correctKey}) must match one of its filled options.";
            }
        }

        return null;
    }

    /**
     * Normalize any incoming ISO/datetime string (e.g. UTC "...Z") into the app timezone
     * so Eloquent writes accurate wall-clock timestamps into database datetime columns.
     */
    private function parseDateTimeForAppTimezone(mixed $value): ?Carbon
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }

        return Carbon::parse((string) $value)->setTimezone(config('app.timezone'));
    }

    private function syncQuestions(BootcampCbt $cbt, array $questions): void
    {
        $existingQuestions = $cbt->questions()->get()->keyBy('id');
        $retainedIds = [];

        foreach (array_values($questions) as $index => $q) {
            $options = array_values(array_map(function ($opt) {
                return [
                    'key' => strtoupper(trim((string) ($opt['key'] ?? ''))),
                    'text' => trim((string) ($opt['text'] ?? '')),
                ];
            }, $q['options'] ?? []));

            $attributes = [
                'passage_text' => isset($q['passage_text']) && trim((string) $q['passage_text']) !== ''
                    ? trim((string) $q['passage_text'])
                    : null,
                'question_text' => trim((string) $q['question_text']),
                'image_url' => isset($q['image_url']) && trim((string) $q['image_url']) !== ''
                    ? trim((string) $q['image_url'])
                    : null,
                'options' => $options,
                'correct_option' => strtoupper(trim((string) $q['correct_option'])),
                'explanation' => isset($q['explanation']) && trim((string) $q['explanation']) !== ''
                    ? trim((string) $q['explanation'])
                    : null,
                'order_index' => $index + 1,
            ];

            $incomingId = isset($q['id']) ? (int) $q['id'] : null;
            if ($incomingId && $existingQuestions->has($incomingId)) {
                $existingQuestions->get($incomingId)->update($attributes);
                $retainedIds[] = $incomingId;
            } else {
                $created = BootcampCbtQuestion::create(array_merge($attributes, [
                    'bootcamp_cbt_id' => $cbt->id,
                ]));
                $retainedIds[] = $created->id;
            }
        }

        $idsToDelete = $existingQuestions->keys()->diff($retainedIds)->all();
        if (!empty($idsToDelete)) {
            $cbt->questions()->whereIn('id', $idsToDelete)->delete();
        }
    }
}
