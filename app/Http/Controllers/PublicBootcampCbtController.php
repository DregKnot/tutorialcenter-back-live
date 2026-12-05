<?php

namespace App\Http\Controllers;

use App\Models\BootcampCbt;
use App\Models\BootcampCbtAttempt;
use App\Models\BootcampParticipant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class PublicBootcampCbtController extends Controller
{
    /**
     * Public metadata for an unlisted Bootcamp CBT link (never exposes questions or answers).
     */
    public function show(string $token): JsonResponse
    {
        $cbt = BootcampCbt::with('subject.courses')->withCount('questions')->where('access_token', $token)->first();

        if (!$cbt) {
            return response()->json([
                'success' => false,
                'message' => 'This CBT link is invalid or no longer exists.',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => $this->formatCbtMeta($cbt),
        ]);
    }

    /**
     * First-time registration using Full Name + Phone Number.
     * Generates and returns a 4-digit secret PIN once for the student to keep.
     */
    public function register(Request $request, string $token): JsonResponse
    {
        $cbt = BootcampCbt::with('subject.courses')->withCount('questions')->where('access_token', $token)->first();
        if (!$cbt) {
            return response()->json(['success' => false, 'message' => 'Invalid CBT link.'], 404);
        }

        $validated = $request->validate([
            'full_name' => ['required', 'string', 'min:2', 'max:255'],
            'phone' => ['required', 'string', 'min:7', 'max:32'],
        ]);

        $phoneNormalized = BootcampParticipant::normalizePhone($validated['phone']);
        if (strlen($phoneNormalized) < 7) {
            return response()->json([
                'success' => false,
                'message' => 'Please enter a valid phone number.',
                'errors' => ['phone' => ['Please enter a valid phone number.']],
            ], 422);
        }

        $existing = BootcampParticipant::where('phone_normalized', $phoneNormalized)->first();
        if ($existing) {
            $todayAttempt = $this->findSubmittedAttemptToday($existing);
            if ($todayAttempt) {
                return response()->json([
                    'success' => false,
                    'code' => 'ALREADY_TAKEN_TODAY',
                    'message' => 'You have already taken the exam today with this phone number and cannot take it again until the next scheduled exam. Sign in as a returning student with your 4-digit PIN to view your result.',
                ], 409);
            }

            return response()->json([
                'success' => false,
                'code' => 'ALREADY_REGISTERED',
                'message' => 'This phone number is already registered. Please sign in as a returning student with your 4-digit secret PIN.',
            ], 409);
        }

        $secretPin = str_pad((string) random_int(1000, 9999), 4, '0', STR_PAD_LEFT);

        $participant = BootcampParticipant::create([
            'phone_normalized' => $phoneNormalized,
            'phone_raw' => trim($validated['phone']),
            'full_name' => preg_replace('/\s+/', ' ', trim($validated['full_name'])),
            'pin_hash' => Hash::make($secretPin),
            'last_seen_at' => now(),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Registration successful. Save your 4-digit secret PIN to access future CBTs.',
            'data' => [
                'cbt' => $this->formatCbtMeta($cbt),
                'participant' => $this->formatParticipant($participant),
                'secret_pin' => $secretPin,
                'attempt' => null,
                'already_taken_today' => false,
                'today_attempt' => null,
                'record' => $this->buildSubjectRecord($participant, $cbt),
                'leaderboard' => $this->buildLeaderboard($cbt, $participant->id),
                'review' => [],
            ],
        ], 201);
    }

    /**
     * Returning student login using Phone Number + 4-digit secret PIN.
     */
    public function login(Request $request, string $token): JsonResponse
    {
        $cbt = BootcampCbt::with('subject.courses')->withCount('questions')->where('access_token', $token)->first();
        if (!$cbt) {
            return response()->json(['success' => false, 'message' => 'Invalid CBT link.'], 404);
        }

        $participant = $this->authenticateParticipant($request);
        if ($participant instanceof JsonResponse) {
            return $participant;
        }

        $attempt = BootcampCbtAttempt::where('bootcamp_cbt_id', $cbt->id)
            ->where('participant_id', $participant->id)
            ->first();

        $todayAttempt = $this->findSubmittedAttemptToday($participant);

        $review = ($attempt && $attempt->submitted_at)
            ? $this->buildReview($cbt, $attempt)
            : [];

        return response()->json([
            'success' => true,
            'data' => [
                'cbt' => $this->formatCbtMeta($cbt),
                'participant' => $this->formatParticipant($participant),
                'attempt' => $attempt ? $this->formatAttempt($attempt) : null,
                'already_taken_today' => $todayAttempt !== null,
                'today_attempt' => $todayAttempt ? [
                    'cbt_id' => $todayAttempt->bootcamp_cbt_id,
                    'title' => $todayAttempt->cbt?->title,
                    'score' => $todayAttempt->score,
                    'total_questions' => $todayAttempt->total_questions,
                    'submitted_at' => $todayAttempt->submitted_at?->toIso8601String(),
                ] : null,
                'record' => $this->buildSubjectRecord($participant, $cbt),
                'leaderboard' => $this->buildLeaderboard($cbt, $participant->id),
                'review' => $review,
            ],
        ]);
    }

    /**
     * Start or resume an in-progress CBT attempt atomically. Returns questions WITHOUT answers.
     */
    public function start(Request $request, string $token): JsonResponse
    {
        $cbt = BootcampCbt::with(['subject.courses', 'questions'])->where('access_token', $token)->first();
        if (!$cbt) {
            return response()->json(['success' => false, 'message' => 'Invalid CBT link.'], 404);
        }

        if (!$cbt->isCurrentlyOpen()) {
            return response()->json([
                'success' => false,
                'code' => 'CBT_CLOSED',
                'message' => 'This CBT is currently closed or has expired.',
            ], 403);
        }

        if ($cbt->questions->isEmpty()) {
            return response()->json([
                'success' => false,
                'message' => 'Questions have not been published for this CBT yet.',
            ], 422);
        }

        $participant = $this->authenticateParticipant($request);
        if ($participant instanceof JsonResponse) {
            return $participant;
        }

        $startResult = DB::transaction(function () use ($cbt, $participant) {
            $attempt = BootcampCbtAttempt::where('bootcamp_cbt_id', $cbt->id)
                ->where('participant_id', $participant->id)
                ->lockForUpdate()
                ->first();

            if ($attempt && $attempt->submitted_at !== null) {
                return ['error_code' => 'ALREADY_COMPLETED', 'attempt' => null];
            }

            if ($this->findSubmittedAttemptToday($participant) !== null) {
                return ['error_code' => 'ALREADY_TAKEN_TODAY', 'attempt' => null];
            }

            if (!$attempt) {
                $attempt = BootcampCbtAttempt::create([
                    'bootcamp_cbt_id' => $cbt->id,
                    'participant_id' => $participant->id,
                    'answers' => [],
                    'score' => 0,
                    'total_questions' => $cbt->questions->count(),
                    'time_taken_seconds' => 0,
                    'started_at' => now(),
                ]);
            }

            return ['error_code' => null, 'attempt' => $attempt];
        });

        if ($startResult['error_code'] === 'ALREADY_COMPLETED') {
            return response()->json([
                'success' => false,
                'code' => 'ALREADY_COMPLETED',
                'message' => 'You have already taken this exam and cannot retake it until the next scheduled exam.',
            ], 409);
        }

        if ($startResult['error_code'] === 'ALREADY_TAKEN_TODAY') {
            return response()->json([
                'success' => false,
                'code' => 'ALREADY_TAKEN_TODAY',
                'message' => 'You have already taken the exam today and cannot take another exam until the next scheduled exam.',
            ], 409);
        }

        /** @var BootcampCbtAttempt $attempt */
        $attempt = $startResult['attempt'];
        $totalDurationSeconds = max(60, ((int) $cbt->duration_minutes) * 60);
        $elapsed = $attempt->started_at ? max(0, (int) $attempt->started_at->diffInSeconds(now())) : 0;
        $remainingSeconds = max(0, $totalDurationSeconds - $elapsed);

        $questionsPayload = $cbt->questions->map(function ($q, $idx) {
            return [
                'id' => $q->id,
                'number' => $idx + 1,
                'passage_text' => $q->passage_text,
                'question_text' => $q->question_text,
                'image_url' => $q->image_url,
                'options' => $q->options,
            ];
        })->values();

        return response()->json([
            'success' => true,
            'data' => [
                'attempt' => $this->formatAttempt($attempt),
                'remaining_seconds' => $remainingSeconds,
                'questions' => $questionsPayload,
            ],
        ]);
    }

    /**
     * Submit CBT answers, enforce open/grace window + once-per-day limits, and grade strictly server-side.
     */
    public function submit(Request $request, string $token): JsonResponse
    {
        $cbt = BootcampCbt::with(['subject.courses', 'questions'])->where('access_token', $token)->first();
        if (!$cbt) {
            return response()->json(['success' => false, 'message' => 'Invalid CBT link.'], 404);
        }

        // Allow up to 120s grace past expires_at so auto-submit at 00:00 succeeds cleanly,
        // while rejecting paused links or submissions long after the window closes.
        if (!$cbt->isCurrentlyOpen(now(), 120)) {
            return response()->json([
                'success' => false,
                'code' => 'CBT_CLOSED',
                'message' => 'Submission closed: this CBT has been paused or has already expired.',
            ], 403);
        }

        $participant = $this->authenticateParticipant($request);
        if ($participant instanceof JsonResponse) {
            return $participant;
        }

        $validated = $request->validate([
            'answers' => ['nullable', 'array'],
        ]);

        $submittedAnswers = $validated['answers'] ?? [];

        $result = DB::transaction(function () use ($cbt, $participant, $submittedAnswers) {
            $attempt = BootcampCbtAttempt::where('bootcamp_cbt_id', $cbt->id)
                ->where('participant_id', $participant->id)
                ->lockForUpdate()
                ->first();

            if ($attempt && $attempt->submitted_at !== null) {
                return ['error_code' => 'ALREADY_COMPLETED', 'attempt' => $attempt];
            }

            if ($this->findSubmittedAttemptToday($participant) !== null) {
                return ['error_code' => 'ALREADY_TAKEN_TODAY', 'attempt' => null];
            }

            $questions = $cbt->questions;
            $totalQuestions = $questions->count();
            $correctCount = 0;
            $normalizedAnswers = [];

            foreach ($questions as $question) {
                $qKey = (string) $question->id;
                $selected = $submittedAnswers[$qKey] ?? $submittedAnswers[$question->id] ?? null;
                $selectedNorm = $selected !== null ? strtoupper(trim((string) $selected)) : null;

                if ($selectedNorm !== null && $selectedNorm !== '') {
                    $normalizedAnswers[$qKey] = $selectedNorm;
                    if ($selectedNorm === strtoupper(trim((string) $question->correct_option))) {
                        $correctCount++;
                    }
                }
            }

            $now = now();
            $maxSeconds = max(60, ((int) $cbt->duration_minutes) * 60);
            $startedAt = $attempt?->started_at ?? $now;
            $elapsedSeconds = max(1, min($maxSeconds, (int) $startedAt->diffInSeconds($now)));

            if (!$attempt) {
                $attempt = BootcampCbtAttempt::create([
                    'bootcamp_cbt_id' => $cbt->id,
                    'participant_id' => $participant->id,
                    'answers' => $normalizedAnswers,
                    'score' => $correctCount,
                    'total_questions' => $totalQuestions,
                    'time_taken_seconds' => $elapsedSeconds,
                    'started_at' => $startedAt,
                    'submitted_at' => $now,
                ]);
            } else {
                $attempt->update([
                    'answers' => $normalizedAnswers,
                    'score' => $correctCount,
                    'total_questions' => $totalQuestions,
                    'time_taken_seconds' => $elapsedSeconds,
                    'submitted_at' => $now,
                ]);
            }

            return ['error_code' => null, 'attempt' => $attempt->fresh()];
        });

        if ($result['error_code'] === 'ALREADY_TAKEN_TODAY') {
            return response()->json([
                'success' => false,
                'code' => 'ALREADY_TAKEN_TODAY',
                'message' => 'You have already taken the exam today and cannot take another exam until the next scheduled exam.',
            ], 409);
        }

        if ($result['error_code'] === 'ALREADY_COMPLETED') {
            return response()->json([
                'success' => false,
                'code' => 'ALREADY_COMPLETED',
                'message' => 'This CBT has already been submitted.',
            ], 409);
        }

        $attempt = $result['attempt'];

        return response()->json([
            'success' => true,
            'message' => 'CBT submitted successfully.',
            'data' => [
                'cbt' => $this->formatCbtMeta($cbt),
                'participant' => $this->formatParticipant($participant),
                'attempt' => $this->formatAttempt($attempt),
                'already_taken_today' => true,
                'today_attempt' => [
                    'cbt_id' => $cbt->id,
                    'title' => $cbt->title,
                    'score' => $attempt->score,
                    'total_questions' => $attempt->total_questions,
                    'submitted_at' => $attempt->submitted_at?->toIso8601String(),
                ],
                'record' => $this->buildSubjectRecord($participant, $cbt),
                'leaderboard' => $this->buildLeaderboard($cbt, $participant->id),
                'review' => $this->buildReview($cbt, $attempt),
            ],
        ]);
    }

    /**
     * Checks if this participant has already submitted any Bootcamp CBT today (app timezone).
     */
    private function findSubmittedAttemptToday(BootcampParticipant $participant): ?BootcampCbtAttempt
    {
        $tz = config('app.timezone', 'Africa/Lagos');
        $todayStart = now($tz)->startOfDay();
        $todayEnd = now($tz)->endOfDay();

        return BootcampCbtAttempt::query()
            ->with('cbt.subject.courses')
            ->where('participant_id', $participant->id)
            ->whereNotNull('submitted_at')
            ->whereBetween('submitted_at', [$todayStart, $todayEnd])
            ->orderByDesc('submitted_at')
            ->first();
    }

    private function authenticateParticipant(Request $request): BootcampParticipant|JsonResponse
    {
        $validated = $request->validate([
            'phone' => ['required', 'string', 'min:7', 'max:32'],
            'pin' => ['required', 'string', 'size:4'],
        ]);

        $phoneNormalized = BootcampParticipant::normalizePhone($validated['phone']);
        $participant = BootcampParticipant::where('phone_normalized', $phoneNormalized)->first();

        if (!$participant || !Hash::check(trim($validated['pin']), $participant->pin_hash)) {
            return response()->json([
                'success' => false,
                'message' => 'Phone number or 4-digit secret PIN is incorrect.',
            ], 422);
        }

        $participant->update(['last_seen_at' => now()]);

        return $participant;
    }

    private function formatCbtMeta(BootcampCbt $cbt): array
    {
        $closedReason = null;
        if (!$cbt->is_active) {
            $closedReason = 'inactive';
        } elseif ($cbt->starts_at && now()->lt($cbt->starts_at)) {
            $closedReason = 'not_started';
        } elseif ($cbt->expires_at && now()->gt($cbt->expires_at)) {
            $closedReason = 'expired';
        }

        $examDate = optional($cbt->exam_date)->format('Y-m-d');

        return [
            'id' => $cbt->id,
            'title' => $cbt->title,
            'subject_id' => $cbt->subject_id,
            'subject_track' => $cbt->subject_track,
            'subject_label' => $cbt->subject_label,
            'exam_date' => $examDate,
            'cbt_date' => $examDate,
            'duration_minutes' => $cbt->duration_minutes,
            'questions_count' => $cbt->questions_count ?? $cbt->questions()->count(),
            'starts_at' => $cbt->starts_at?->toIso8601String(),
            'expires_at' => $cbt->expires_at?->toIso8601String(),
            'is_open' => $cbt->isCurrentlyOpen(),
            'closed_reason' => $closedReason,
        ];
    }

    private function formatParticipant(BootcampParticipant $participant): array
    {
        return [
            'id' => $participant->id,
            'full_name' => $participant->full_name,
            'phone' => $participant->phone_raw,
        ];
    }

    private function formatAttempt(BootcampCbtAttempt $attempt): array
    {
        return [
            'id' => $attempt->id,
            'score' => $attempt->score,
            'total_questions' => $attempt->total_questions,
            'answer_breakdown' => $attempt->answerBreakdown(),
            'time_taken_seconds' => $attempt->time_taken_seconds,
            'started_at' => $attempt->started_at?->toIso8601String(),
            'submitted_at' => $attempt->submitted_at?->toIso8601String(),
            'is_completed' => $attempt->submitted_at !== null,
        ];
    }

    /**
     * Returns the student's score on the current CBT ("this_week") and most recent prior CBT
     * in the same subject ("last_week"), matching by subject_id (with subject_track fallback).
     */
    private function buildSubjectRecord(BootcampParticipant $participant, BootcampCbt $cbt): array
    {
        $currentDate = optional($cbt->exam_date)->format('Y-m-d');

        $attempts = BootcampCbtAttempt::query()
            ->with('cbt:id,title,subject_id,subject_track,exam_date')
            ->where('participant_id', $participant->id)
            ->whereNotNull('submitted_at')
            ->whereHas('cbt', function ($q) use ($cbt) {
                if ($cbt->subject_id !== null) {
                    $q->where('subject_id', $cbt->subject_id);
                } elseif (!empty($cbt->subject_track)) {
                    $q->where('subject_track', $cbt->subject_track);
                } else {
                    $q->where('id', $cbt->id);
                }
            })
            ->get();

        $thisAttempt = $attempts->firstWhere('bootcamp_cbt_id', $cbt->id);

        $previousAttempt = $attempts
            ->filter(function (BootcampCbtAttempt $a) use ($cbt, $currentDate) {
                if ($a->bootcamp_cbt_id === $cbt->id || !$a->cbt) {
                    return false;
                }
                if (!$currentDate) {
                    return $a->bootcamp_cbt_id < $cbt->id;
                }
                $attemptDate = optional($a->cbt->exam_date)->format('Y-m-d');
                if (!$attemptDate) {
                    return $a->bootcamp_cbt_id < $cbt->id;
                }
                if ($attemptDate < $currentDate) {
                    return true;
                }
                return $attemptDate === $currentDate && $a->bootcamp_cbt_id < $cbt->id;
            })
            ->sortByDesc(function (BootcampCbtAttempt $a) {
                return sprintf(
                    '%s|%012d|%012d',
                    optional($a->cbt?->exam_date)->format('Y-m-d') ?? '0000-00-00',
                    $a->submitted_at?->timestamp ?? 0,
                    $a->id
                );
            })
            ->first();

        $formatRecord = static function (?BootcampCbtAttempt $a): ?array {
            if (!$a) {
                return null;
            }
            $examDate = optional($a->cbt?->exam_date)->format('Y-m-d');
            return [
                'cbt_id' => $a->bootcamp_cbt_id,
                'title' => $a->cbt?->title,
                'exam_date' => $examDate,
                'cbt_date' => $examDate,
                'score' => $a->score,
                'total_questions' => $a->total_questions,
                'time_taken_seconds' => $a->time_taken_seconds,
                'submitted_at' => $a->submitted_at?->toIso8601String(),
            ];
        };

        return [
            'subject_id' => $cbt->subject_id,
            'subject_track' => $cbt->subject_track,
            'subject_label' => $cbt->subject_label,
            'this_week' => $formatRecord($thisAttempt),
            'last_week' => $formatRecord($previousAttempt),
        ];
    }

    /**
     * Builds Top 3 leaderboard + top 20 entries + caller's own ranked entry (so #4+ users see the full table and their position).
     */
    private function buildLeaderboard(BootcampCbt $cbt, ?int $participantId = null): array
    {
        $ranked = BootcampCbtAttempt::query()
            ->with('participant:id,full_name')
            ->where('bootcamp_cbt_id', $cbt->id)
            ->whereNotNull('submitted_at')
            ->orderByDesc('score')
            ->orderBy('time_taken_seconds')
            ->orderBy('submitted_at')
            ->orderBy('id')
            ->get()
            ->values()
            ->map(function (BootcampCbtAttempt $attempt, int $index) use ($participantId) {
                $total = (int) $attempt->total_questions;
                $score = (int) $attempt->score;

                return [
                    'rank' => $index + 1,
                    'participant_id' => $attempt->participant_id,
                    'full_name' => $attempt->participant?->full_name ?? 'Participant',
                    'score' => $score,
                    'total_questions' => $total,
                    'accuracy' => $total > 0 ? round(($score / $total) * 100, 1) : null,
                    'time_taken_seconds' => $attempt->time_taken_seconds,
                    'submitted_at' => $attempt->submitted_at?->toIso8601String(),
                    'is_me' => $participantId !== null && $attempt->participant_id === $participantId,
                ];
            });

        $myEntry = $participantId !== null
            ? $ranked->firstWhere('participant_id', $participantId)
            : null;

        return [
            'top_three' => $ranked->take(3)->values()->all(),
            'entries' => $ranked->take(20)->values()->all(),
            'my_entry' => $myEntry,
            'total_participants' => $ranked->count(),
        ];
    }

    private function buildReview(BootcampCbt $cbt, BootcampCbtAttempt $attempt): array
    {
        $cbt->loadMissing('questions');
        $answers = $attempt->answers ?? [];

        return $cbt->questions->values()->map(function ($question, $idx) use ($answers) {
            $qKey = (string) $question->id;
            $selected = $answers[$qKey] ?? null;
            $correct = strtoupper(trim((string) $question->correct_option));

            return [
                'id' => $question->id,
                'number' => $idx + 1,
                'passage_text' => $question->passage_text,
                'question_text' => $question->question_text,
                'image_url' => $question->image_url,
                'options' => $question->options,
                'selected_option' => $selected,
                'correct_option' => $correct,
                'is_correct' => $selected !== null && strtoupper(trim((string) $selected)) === $correct,
                'explanation' => $question->explanation,
            ];
        })->all();
    }
}
