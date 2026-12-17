<?php

namespace App\Services;

use App\Models\Assessment;
use App\Models\AssessmentAnswer;
use App\Models\AssessmentQuestion;
use App\Models\AssessmentQuestionOption;
use App\Models\AssessmentSubmission;
use App\Models\Classes;
use App\Models\ClassStaff;
use App\Models\Course;
use App\Models\CoursesEnrollment;
use App\Models\PrivateClassEnrollment;
use App\Models\Staff;
use App\Models\Student;
use App\Models\Subject;
use App\Models\SubjectsEnrollment;
use App\Notifications\AssessmentNotification;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AssessmentService
{
    /**
     * Create a new draft assessment with questions.
     *
     * Verifies the tutor is assigned to the class, computes total marks from the
     * questions and stores them (including MCQ options).
     */
    public function create(Staff $tutor, array $data): Assessment
    {
        $class = Classes::findOrFail($data['class_id']);
        $this->ensureTutorAssignedToClass($tutor, $class);

        $questions = $data['questions'] ?? [];
        $totalMarks = collect($questions)->sum(fn ($q) => (float) ($q['marks'] ?? 0));

        $assessment = Assessment::create([
            'class_id' => $class->id,
            'subject_id' => $class->subject_id,
            'created_by' => $tutor->id,
            'title' => $data['title'],
            'description' => $data['description'] ?? null,
            'instructions' => $data['instructions'] ?? null,
            'pass_mark' => $data['pass_mark'] ?? 50,
            'timer_minutes' => $data['timer_minutes'] ?? null,
            'status' => Assessment::DRAFT,
            'total_marks' => $totalMarks,
        ]);

        $this->storeQuestions($assessment, $questions);

        return $assessment->fresh(['class.subject', 'questions.options']);
    }

    /**
     * Update a draft assessment and optionally replace its questions.
     *
     * Guards against editing closed assessments or changing questions once
     * students have already submitted answers.
     */
    public function update(Staff $tutor, Assessment $assessment, array $data): Assessment
    {
        $this->ensureTutorCanManage($tutor, $assessment);

        if ($assessment->status === Assessment::CLOSED) {
            throw ValidationException::withMessages(['assessment' => 'Closed assessments cannot be edited.']);
        }

        if (array_key_exists('questions', $data)) {
            $hasSubmissions = $assessment->submissions()->where('status', '!=', AssessmentSubmission::IN_PROGRESS)->exists();
            if ($hasSubmissions) {
                throw ValidationException::withMessages(['assessment' => 'Questions cannot be modified because students have already submitted answers.']);
            }
            $assessment->questions()->forceDelete();
            $this->storeQuestions($assessment, $data['questions']);
        }

        $assessment->update([
            'title' => $data['title'] ?? $assessment->title,
            'description' => $data['description'] ?? $assessment->description,
            'instructions' => $data['instructions'] ?? $assessment->instructions,
            'pass_mark' => $data['pass_mark'] ?? $assessment->pass_mark,
            'timer_minutes' => $data['timer_minutes'] ?? $assessment->timer_minutes,
            'total_marks' => $assessment->questions()->sum('marks'),
        ]);

        return $assessment->fresh(['class.subject', 'questions.options']);
    }

    /**
     * Publish an assessment within an opens/due date window.
     *
     * Sets status to published and notifies all students enrolled in the subject.
     */
    public function publish(Staff $tutor, Assessment $assessment, ?string $opensAt, string $dueAt): Assessment
    {
        $this->ensureTutorCanManage($tutor, $assessment);

        if ($assessment->status === Assessment::CLOSED) {
            throw ValidationException::withMessages(['assessment' => 'Closed assessments cannot be republished.']);
        }

        return DB::transaction(function () use ($assessment, $opensAt, $dueAt) {
            $assessment = Assessment::whereKey($assessment->id)->lockForUpdate()->firstOrFail();
            if ($assessment->status === Assessment::CLOSED) {
                throw ValidationException::withMessages(['assessment' => 'Closed assessments cannot be republished.']);
            }
            $wasPublished = $assessment->status === Assessment::PUBLISHED;
            $assessment->update([
                'status' => Assessment::PUBLISHED,
                'opens_at' => $opensAt ?: ($wasPublished ? $assessment->opens_at : now()),
                'due_at' => $dueAt,
            ]);

            $eligibleIds = $this->eligibleEnrolledStudentIds($assessment);
            $students = $eligibleIds->isEmpty()
                ? collect()
                : Student::whereIn('id', $eligibleIds)->get()->unique('id');
            if (StudentNotificationService::enabled()) {
                if (! $wasPublished) {
                    foreach ($students as $student) {
                        $data = [
                            'assessment_id' => $assessment->id,
                            'title' => $assessment->title,
                            'subject_id' => $assessment->subject_id,
                            'opens_at' => $assessment->opens_at?->toISOString(),
                            'due_at' => $assessment->due_at?->toISOString(),
                            'occurred_at' => now()->toISOString(),
                        ];
                        StudentNotificationService::activity(
                            $student, 'assessment_assigned', 'assessment:'.$assessment->id, $data, true,
                            new AssessmentNotification('assessment_published', 'New assessment: '.$assessment->title, $data)
                        );
                    }
                }
            } elseif ($students->isNotEmpty()) {
                Notification::send($students, new AssessmentNotification(
                    'assessment_published',
                    'New assessment: '.$assessment->title,
                    [
                        'assessment_id' => $assessment->id,
                        'title' => $assessment->title,
                        'due_at' => $assessment->due_at?->toISOString(),
                    ]
                ));
            }

            return $assessment->fresh('questions.options');
        });
    }

    /**
     * Delete (soft-delete) an assessment that has no student submissions.
     */
    public function destroy(Staff $tutor, Assessment $assessment): void
    {
        $this->ensureTutorCanManage($tutor, $assessment);
        $hasSubmissions = $assessment->submissions()->where('status', '!=', AssessmentSubmission::IN_PROGRESS)->exists();
        if ($hasSubmissions) {
            throw ValidationException::withMessages(['assessment' => 'Cannot delete an assessment that already has student submissions.']);
        }
        $assessment->delete();
    }

    /**
     * Return the tutor's assessments (created or assigned) with aggregate stats.
     */
    public function tutorAssessments(Staff $tutor): array
    {
        $classIds = ClassStaff::where('staff_id', $tutor->id)->pluck('class_id');

        $assessments = Assessment::with(['class.subject', 'questions.options'])
            ->where(function ($q) use ($tutor, $classIds) {
                $q->whereIn('class_id', $classIds)->orWhere('created_by', $tutor->id);
            })
            ->latest()
            ->get();

        return $assessments->map(fn (Assessment $a) => array_merge(
            $a->toArray(),
            ['stats' => $this->aggregateStats($a)]
        ))->all();
    }

    /**
     * Return assessments assigned to a student, with the student's own submission state.
     *
     * Only published, opened/closed assessments in subjects/classes matching the student's
     * active paid enrollments (including O-Levels cross-course tracks and private classes).
     */
    public function studentAssessments(Student $student): array
    {
        $eligibility = $this->buildStudentEligibilityContext($student);

        $assessments = Assessment::with(['class.subject', 'class.privateEnrollment', 'subject', 'creator'])
            ->where(function ($query) use ($student) {
                $query->whereIn('status', [Assessment::PUBLISHED, Assessment::CLOSED])
                    ->orWhereHas('submissions', function ($q) use ($student) {
                        $q->where('student_id', $student->id);
                    });
            })
            ->where('status', '!=', Assessment::DRAFT)
            ->latest()
            ->get()
            ->filter(function (Assessment $assessment) use ($student, $eligibility) {
                $hasSubmission = $assessment->submissions()
                    ->where('student_id', $student->id)
                    ->exists();
                if ($hasSubmission) {
                    return true;
                }

                if (! in_array($assessment->status, [Assessment::PUBLISHED, Assessment::CLOSED], true)) {
                    return false;
                }

                return $this->studentCanAccessAssessmentWithContext($student, $assessment, $eligibility);
            })
            ->values();

        return $assessments->map(function (Assessment $a) use ($student) {
            $submission = $this->submissionFor($student, $a);

            $isMissed = false;
            if ($a->due_at && Carbon::parse($a->due_at)->isPast()) {
                if (! $submission || ! in_array($submission->status, [AssessmentSubmission::SUBMITTED, AssessmentSubmission::GRADED], true)) {
                    $isMissed = true;
                }
            } elseif ($submission && $submission->status === AssessmentSubmission::ABSENT) {
                $isMissed = true;
            }

            return array_merge($a->toArray(), [
                'submission' => $submission,
                'is_missed' => $isMissed,
            ]);
        })->all();
    }

    /**
     * Build the student-facing detail payload for an assessment.
     *
     * Hides MCQ correct options and explanations until the student submits, and
     * only reveals model images after grading to prevent answer leakage.
     */
    public function studentAssessmentDetail(Student $student, Assessment $assessment): array
    {
        $this->ensureStudentEnrolled($student, $assessment);

        if (! in_array($assessment->status, [Assessment::PUBLISHED, Assessment::CLOSED], true)) {
            throw ValidationException::withMessages(['assessment' => 'This assessment is not available.']);
        }

        $submission = $this->submissionFor($student, $assessment);
        $submittedOrGraded = in_array($submission?->status, [AssessmentSubmission::SUBMITTED, AssessmentSubmission::GRADED], true);
        $graded = $submission?->status === AssessmentSubmission::GRADED;

        $questions = $assessment->questions->map(function (AssessmentQuestion $q) use ($submittedOrGraded, $graded) {
            $payload = $q->only(['id', 'type', 'question', 'marks', 'order', 'explanation']);

            if ($q->type === 'mcq') {
                $payload['options'] = $q->options->map(function (AssessmentQuestionOption $o) use ($submittedOrGraded) {
                    $option = ['id' => $o->id, 'option_text' => $o->option_text];
                    if ($submittedOrGraded) {
                        $option['is_correct'] = $o->is_correct;
                    }

                    return $option;
                });
            } elseif (! $submittedOrGraded) {
                $payload['explanation'] = null;
            }

            $payload['model_image'] = $graded ? $q->model_image_url : null;

            return $payload;
        });

        $isMissed = false;
        if ($assessment->due_at && Carbon::parse($assessment->due_at)->isPast() && ! $submittedOrGraded) {
            $isMissed = true;
        } elseif ($submission && $submission->status === AssessmentSubmission::ABSENT) {
            $isMissed = true;
        }

        return [
            'assessment' => array_merge($assessment->only([
                'id', 'class_id', 'subject_id', 'title', 'description',
                'instructions', 'opens_at', 'due_at', 'status', 'total_marks',
                'pass_mark', 'timer_minutes',
            ]), [
                'is_missed' => $isMissed,
            ]),
            'questions' => $questions->values(),
            'submission' => $submission,
            'answers' => $submission?->answers ?? collect(),
            'is_missed' => $isMissed,
        ];
    }

    /**
     * Submit a student's answers for an assessment.
     *
     * Auto-grades MCQ answers, stores essay text, and attaches uploaded paper
     * submission files. Guards against late, unopened or duplicate submissions.
     */
    public function submit(Student $student, Assessment $assessment, array $payload): AssessmentSubmission
    {
        $this->ensureStudentEnrolled($student, $assessment);

        if ($assessment->status !== Assessment::PUBLISHED) {
            throw ValidationException::withMessages(['assessment' => 'This assessment is not open for submission.']);
        }

        if ($assessment->opens_at && $assessment->opens_at->isFuture()) {
            throw ValidationException::withMessages(['assessment' => 'This assessment has not opened yet.']);
        }

        if ($assessment->due_at && $assessment->due_at->isPast()) {
            throw ValidationException::withMessages(['assessment' => 'This assessment is past its due date.']);
        }

        $submission = DB::transaction(function () use ($student, $assessment, $payload) {
            $submission = AssessmentSubmission::firstOrCreate(
                ['assessment_id' => $assessment->id, 'student_id' => $student->id],
                ['total_marks' => $assessment->total_marks]
            );

            if (in_array($submission->status, [AssessmentSubmission::SUBMITTED, AssessmentSubmission::GRADED], true)) {
                throw ValidationException::withMessages(['assessment' => 'You have already submitted this assessment.']);
            }

            $score = 0.0;

            foreach ($assessment->questions as $question) {
                $given = $payload['answers'][$question->id] ?? null;

                if ($question->type === 'mcq') {
                    $option = null;
                    $givenOptionId = $given['question_option_id'] ?? null;

                    if ($givenOptionId) {
                        $option = AssessmentQuestionOption::where('question_id', $question->id)->find($givenOptionId);
                    }

                    $correct = $option?->is_correct ?? false;
                    $marks = $correct ? (float) $question->marks : 0.0;
                    if ($correct) {
                        $score += $marks;
                    }

                    AssessmentAnswer::updateOrCreate(
                        ['submission_id' => $submission->id, 'question_id' => $question->id],
                        [
                            'question_option_id' => $givenOptionId,
                            'answer' => null,
                            'is_correct' => $correct,
                            'marks_awarded' => $marks,
                            'feedback' => null,
                        ]
                    );
                } elseif (in_array($question->type, ['essay', 'theory'], true)) {
                    AssessmentAnswer::updateOrCreate(
                        ['submission_id' => $submission->id, 'question_id' => $question->id],
                        [
                            'question_option_id' => null,
                            'answer' => $given['answer'] ?? null,
                            'is_correct' => null,
                            'marks_awarded' => null,
                            'feedback' => null,
                        ]
                    );
                } else {
                    // paper_submission: student uploads one or more images.
                    $answer = AssessmentAnswer::updateOrCreate(
                        ['submission_id' => $submission->id, 'question_id' => $question->id],
                        [
                            'question_option_id' => null,
                            'answer' => $given['answer'] ?? null,
                            'is_correct' => null,
                            'marks_awarded' => null,
                            'feedback' => null,
                        ]
                    );

                    $this->syncAnswerFiles($student, $answer, $given['file_paths'] ?? []);
                }
            }

            $submission->update([
                'status' => AssessmentSubmission::SUBMITTED,
                'submitted_at' => now(),
                'score' => $score,
                'total_marks' => $assessment->total_marks,
                'percentage' => $assessment->total_marks > 0 ? round($score / $assessment->total_marks * 100, 2) : 0,
            ]);

            return $submission->fresh('answers.files');
        });

        // A failed tutor notification must not roll back an assessment the student submitted.
        try {
            if ($assessment->creator) {
                Notification::send($assessment->creator, new AssessmentNotification(
                    'assessment_submitted',
                    $student->firstname.' '.$student->surname.' submitted '.$assessment->title,
                    ['assessment_id' => $assessment->id, 'submission_id' => $submission->id]
                ));
            }
        } catch (\Throwable $e) {
            report($e);
        }

        return $submission;
    }

    /**
     * List all student submissions for an assessment the tutor manages.
     */
    public function tutorSubmissions(Staff $tutor, Assessment $assessment): array
    {
        $this->ensureTutorCanManage($tutor, $assessment);

        return $assessment->submissions()
            ->with('student')
            ->latest()
            ->get()
            ->map(fn (AssessmentSubmission $s) => array_merge(
                $s->toArray(),
                ['questions_answered' => $s->answers()->whereNotNull('marks_awarded')->count()]
            ))
            ->all();
    }

    /**
     * Return one submission fully loaded (student, answers, options and files) for grading.
     */
    public function submissionDetail(Staff $tutor, AssessmentSubmission $submission): AssessmentSubmission
    {
        $this->ensureTutorCanManage($tutor, $submission->assessment);

        return $submission->load(['student', 'answers.question', 'answers.option', 'answers.files']);
    }

    /**
     * Grade a submission by awarding per-question marks and feedback.
     *
     * Recomputes the score/percentage, marks it graded and notifies the student.
     */
    public function grade(Staff $tutor, AssessmentSubmission $submission, array $payload): AssessmentSubmission
    {
        $this->ensureTutorCanManage($tutor, $submission->assessment);

        if (! in_array($submission->status, [AssessmentSubmission::SUBMITTED, AssessmentSubmission::GRADED], true)) {
            throw ValidationException::withMessages(['submission' => 'This submission cannot be graded.']);
        }

        return DB::transaction(function () use ($tutor, $submission, $payload) {
            $submission->load('answers.question');
            $score = 0.0;

            foreach ($submission->answers as $answer) {
                $grade = $payload['grades'][$answer->question_id] ?? null;

                if (! $grade) {
                    if ($answer->marks_awarded !== null) {
                        $score += (float) $answer->marks_awarded;
                    }

                    continue;
                }

                $marks = isset($grade['marks_awarded'])
                    ? (float) $grade['marks_awarded']
                    : (float) ($answer->marks_awarded ?? 0);

                $isCorrect = array_key_exists('is_correct', $grade)
                    ? (bool) $grade['is_correct']
                    : $answer->is_correct;

                $answer->update([
                    'marks_awarded' => $marks,
                    'feedback' => $grade['feedback'] ?? null,
                    'is_correct' => $isCorrect,
                ]);

                $score += $marks;
            }

            $submission->update([
                'status' => AssessmentSubmission::GRADED,
                'graded_by' => $tutor->id,
                'graded_at' => now(),
                'score' => $score,
                'percentage' => $submission->total_marks > 0 ? round($score / $submission->total_marks * 100, 2) : 0,
            ]);

            if ($submission->student) {
                Notification::send($submission->student, new AssessmentNotification(
                    'assessment_graded',
                    'Your assessment "'.$submission->assessment->title.'" has been graded.',
                    [
                        'assessment_id' => $submission->assessment_id,
                        'title' => $submission->assessment->title,
                        'submission_id' => $submission->id,
                        'score' => $score,
                        'total_marks' => $submission->total_marks,
                        'percentage' => $submission->percentage,
                        'question_count' => $submission->answers()->count(),
                    ]
                ));
            }

            return $submission->fresh(['answers.question', 'answers.option', 'answers.files', 'student']);
        });
    }

    /**
     * Reopen a graded submission so the student can attempt it again.
     *
     * Clears answers and resets the submission to in_progress.
     */
    public function reopen(Staff $tutor, AssessmentSubmission $submission): AssessmentSubmission
    {
        $this->ensureTutorCanManage($tutor, $submission->assessment);

        return DB::transaction(function () use ($submission) {
            $submission->answers()->delete();
            $submission->update([
                'status' => AssessmentSubmission::IN_PROGRESS,
                'submitted_at' => null,
                'score' => 0,
                'percentage' => null,
                'graded_by' => null,
                'graded_at' => null,
            ]);

            return $submission->fresh(['answers', 'student']);
        });
    }

    /**
     * Return every assessment with aggregate stats (read-only views).
     */
    public function aggregateList(): array
    {
        return Assessment::with(['class.subject', 'creator'])
            ->latest()
            ->get()
            ->map(fn (Assessment $a) => array_merge(
                $a->toArray(),
                ['stats' => $this->aggregateStats($a)]
            ))
            ->all();
    }

    /**
     * Store uploaded assessment images on the private local disk.
     *
     * @param  string  $ownerFolder  Folder key, e.g. student-12 or staff-3.
     * @param  array  $files  UploadedFile instances.
     * @return array Stored relative paths.
     */
    public function storeUploads(string $ownerFolder, array $files): array
    {
        $stored = [];

        foreach (array_values($files) as $file) {
            $extension = strtolower((string) $file->getClientOriginalExtension());
            $extension = $extension ?: 'img';

            $stored[] = $file->storeAs(
                'assessment-uploads/'.$ownerFolder,
                Str::uuid().'.'.$extension,
                'local'
            );
        }

        return $stored;
    }

    /**
     * Compute aggregate submission statistics for an assessment.
     *
     * Returns enrollment counts, submission status counts, average percentage and
     * pass rate without exposing individual student answers.
     */
    public function aggregateStats(Assessment $assessment): array
    {
        $enrolledIds = $this->eligibleEnrolledStudentIds($assessment);

        $submissions = AssessmentSubmission::where('assessment_id', $assessment->id)
            ->whereNull('deleted_at')
            ->get();

        $graded = $submissions->where('status', AssessmentSubmission::GRADED);
        $submitted = $submissions->where('status', AssessmentSubmission::SUBMITTED);
        $absent = $submissions->where('status', AssessmentSubmission::ABSENT);
        $inProgress = $submissions->where('status', AssessmentSubmission::IN_PROGRESS);

        $submittedStudentIds = $submissions->pluck('student_id')->map(fn ($id) => (int) $id)->toArray();
        $notStarted = $enrolledIds->reject(fn ($id) => in_array((int) $id, $submittedStudentIds, true));

        $avgPercentage = $graded->avg('percentage');
        $passMark = (float) $assessment->pass_mark;
        $passed = $graded->filter(fn ($s) => $s->percentage !== null && (float) $s->percentage >= $passMark)->count();

        return [
            'total_students' => $enrolledIds->count(),
            'submitted_count' => $submitted->count() + $graded->count(),
            'graded_count' => $graded->count(),
            'in_progress_count' => $inProgress->count(),
            'absent_count' => $absent->count(),
            'not_started_count' => $notStarted->count(),
            'average_percentage' => $avgPercentage === null ? null : round((float) $avgPercentage, 2),
            'pass_rate' => $graded->isEmpty() ? null : round($passed / $graded->count() * 100, 2),
            'pass_mark' => $passMark,
        ];
    }

    /**
     * Close past-due published assessments and mark non-submitters as absent.
     */
    public function markUnattended(): void
    {
        Assessment::where('status', Assessment::PUBLISHED)
            ->where('due_at', '<', now())
            ->chunkById(100, function ($assessments) {
                foreach ($assessments as $assessment) {
                    $this->closeAndMarkAbsent($assessment);
                }
            });
    }

    /**
     * Close one assessment and create/update absent submissions for students who did not submit.
     */
    private function closeAndMarkAbsent(Assessment $assessment): void
    {
        DB::transaction(function () use ($assessment) {
            $locked = Assessment::lockForUpdate()->find($assessment->id);
            if (! $locked || $locked->status !== Assessment::PUBLISHED) {
                return;
            }

            $locked->update(['status' => Assessment::CLOSED]);

            $enrolledIds = $this->eligibleEnrolledStudentIds($locked);

            $existing = AssessmentSubmission::where('assessment_id', $locked->id)
                ->whereIn('student_id', $enrolledIds)
                ->get()
                ->keyBy('student_id');

            foreach ($existing as $submission) {
                if ($submission->status === AssessmentSubmission::IN_PROGRESS) {
                    $submission->update(['status' => AssessmentSubmission::ABSENT]);
                }
            }

            $missing = $enrolledIds->reject(fn ($id) => $existing->has($id));

            foreach ($missing as $studentId) {
                AssessmentSubmission::create([
                    'assessment_id' => $locked->id,
                    'student_id' => $studentId,
                    'status' => AssessmentSubmission::ABSENT,
                    'total_marks' => $locked->total_marks,
                ]);
            }
        });
    }

    /**
     * Persist the questions of an assessment.
     *
     * Validates MCQ options (exactly one correct) and that any model image belongs
     * to the tutor who owns the assessment.
     */
    private function storeQuestions(Assessment $assessment, array $questions): void
    {
        foreach (array_values($questions) as $index => $qdata) {
            if (! empty($qdata['model_image'])) {
                $prefix = 'assessment-uploads/staff-'.$assessment->created_by.'/';

                if (! str_starts_with((string) $qdata['model_image'], $prefix)
                    || ! Storage::disk('local')->exists($qdata['model_image'])) {
                    throw ValidationException::withMessages([
                        "questions.{$index}.model_image" => 'The model image is invalid or does not belong to you.',
                    ]);
                }
            }

            $question = AssessmentQuestion::create([
                'assessment_id' => $assessment->id,
                'type' => ($qdata['type'] === 'theory') ? 'essay' : $qdata['type'],
                'question' => $qdata['question'],
                'marks' => $qdata['marks'] ?? 1,
                'order' => $index,
                'explanation' => $qdata['explanation'] ?? null,
                'model_image' => $qdata['model_image'] ?? null,
            ]);

            if ($question->type === 'mcq' && isset($qdata['options'])) {
                $correctCount = collect($qdata['options'])->filter(fn ($o) => ! empty($o['is_correct']))->count();

                if ($correctCount !== 1) {
                    throw ValidationException::withMessages([
                        "questions.{$index}.options" => 'Each MCQ must have exactly one correct option.',
                    ]);
                }

                foreach ($qdata['options'] as $option) {
                    AssessmentQuestionOption::create([
                        'question_id' => $question->id,
                        'option_text' => $option['option_text'],
                        'is_correct' => (bool) ($option['is_correct'] ?? false),
                    ]);
                }
            }
        }
    }

    /**
     * Replace the file attachments for a paper_submission answer with validated uploads.
     *
     * @param  Student  $student  Owner whose uploads are allowed.
     * @param  AssessmentAnswer  $answer  The answer row.
     * @param  array  $paths  Stored upload paths from the student.
     */
    private function syncAnswerFiles(Student $student, AssessmentAnswer $answer, array $paths): void
    {
        $paths = array_values(array_filter($paths));

        if (empty($paths)) {
            throw ValidationException::withMessages([
                'answers' => 'At least one image is required for a paper submission question.',
            ]);
        }

        if (count($paths) > 5) {
            throw ValidationException::withMessages([
                'answers' => 'A paper submission question accepts at most 5 images.',
            ]);
        }

        $this->validateStudentOwnedPaths($student, $paths);

        $answer->files()->delete();

        foreach ($paths as $path) {
            $answer->files()->create([
                'file_path' => $path,
                'file_name' => basename($path),
                'file_type' => $this->guessImageType($path),
            ]);
        }
    }

    /**
     * Ensure every given file path belongs to the student's own upload folder and exists.
     */
    private function validateStudentOwnedPaths(Student $student, array $paths): void
    {
        $prefix = 'assessment-uploads/student-'.$student->id.'/';

        foreach ($paths as $path) {
            if (! str_starts_with((string) $path, $prefix) || ! Storage::disk('local')->exists($path)) {
                throw ValidationException::withMessages([
                    'answers' => 'One of the uploaded files is invalid or does not belong to you.',
                ]);
            }
        }
    }

    /**
     * Derive an image type/extension label from a stored path.
     */
    private function guessImageType(string $path): string
    {
        return strtolower((string) pathinfo($path, PATHINFO_EXTENSION));
    }

    /**
     * Throw a validation error unless the assessment is still a draft.
     */
    private function ensureDraft(Assessment $assessment): void
    {
        if ($assessment->status !== Assessment::DRAFT) {
            throw ValidationException::withMessages(['assessment' => 'Only draft assessments can be edited or deleted.']);
        }
    }

    /**
     * Throw unless the tutor is assigned to the given class.
     */
    private function ensureTutorAssignedToClass(Staff $tutor, Classes $class): void
    {
        $assigned = ClassStaff::where('class_id', $class->id)
            ->where('staff_id', $tutor->id)
            ->exists();

        if (! $assigned) {
            throw ValidationException::withMessages(['class_id' => 'You are not assigned to this class.']);
        }
    }

    /**
     * Throw unless the tutor is assigned to the assessment's class or created it.
     */
    private function ensureTutorCanManage(Staff $tutor, Assessment $assessment): void
    {
        if (in_array(strtolower($tutor->role ?? ""), ['admin', 'super_admin', 'coo'], true)) {
            return;
        }
        $assigned = ClassStaff::where('class_id', $assessment->class_id)
            ->where('staff_id', $tutor->id)
            ->exists();

        if (! $assigned && $assessment->created_by !== $tutor->id) {
            throw ValidationException::withMessages(['assessment' => 'You do not have permission to manage this assessment.']);
        }
    }

    /**
     * Restrict course enrollments to active, paid, non-expired records.
     */
    private function applyActiveEnrollmentFilter($query, ?array $courseIds = null): void
    {
        $now = now();

        $query->whereNull('deleted_at')
            ->where('status', 'active')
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

        if (! empty($courseIds)) {
            $query->whereIn('course_id', $courseIds);
        }
    }

    /**
     * Normalize known subject naming variants across tracks.
     */
    private function normalizeSubjectVariants(?string $name): array
    {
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
        } elseif ($norm === 'further mathematics') {
            $variants[] = 'furher mathematics';
        }

        return array_values(array_unique($variants));
    }

    /**
     * Resolve course track and matching subject IDs/variants for an assessment.
     */
    private function resolveAssessmentTrack(Assessment $assessment): array
    {
        $assessment->loadMissing(['class.subject', 'subject']);
        $class = $assessment->class;
        $subject = $assessment->subject ?: $class?->subject;
        $primarySubjectId = (int) ($assessment->subject_id ?: ($class?->subject_id ?: 0));
        $title = strtolower(trim((string) ($class?->title ?? '')));

        $courseIds = null;
        if ($title !== '' && (
            str_starts_with($title, 'o-level') ||
            str_starts_with($title, 'waec') ||
            str_starts_with($title, 'neco') ||
            str_starts_with($title, 'gce')
        )) {
            $resolved = Course::where(function ($q) {
                $q->whereRaw("LOWER(title) LIKE '%waec%'")
                    ->orWhereRaw("LOWER(title) LIKE '%neco%'")
                    ->orWhereRaw("LOWER(title) LIKE '%gce%'")
                    ->orWhereRaw("LOWER(title) LIKE '%o-level%'")
                    ->orWhereRaw("LOWER(title) LIKE '%o level%'");
            })->pluck('id')->all();
            $courseIds = ! empty($resolved) ? array_map('intval', $resolved) : [2, 3, 4];
        } elseif ($title !== '' && str_starts_with($title, 'jamb')) {
            $resolved = Course::whereRaw("LOWER(title) LIKE '%jamb%'")->pluck('id')->all();
            $courseIds = ! empty($resolved) ? array_map('intval', $resolved) : [1];
        } elseif ($primarySubjectId > 0) {
            $linkedCourseIds = DB::table('course_subject')
                ->where('subject_id', $primarySubjectId)
                ->pluck('course_id')
                ->map(fn ($id) => (int) $id)
                ->all();
            if (! empty($linkedCourseIds)) {
                $courseIds = $linkedCourseIds;
            }
        }

        $variants = $courseIds !== null ? $this->normalizeSubjectVariants($subject?->name) : [];
        $subjectIds = collect([$primarySubjectId, (int) ($class?->subject_id ?? 0)])
            ->filter()
            ->unique()
            ->values();

        if (! empty($variants)) {
            $variantIds = Subject::whereIn(DB::raw('LOWER(TRIM(name))'), $variants)
                ->pluck('id');
            $subjectIds = $subjectIds->concat($variantIds)->map(fn ($id) => (int) $id)->unique()->values();
        }

        return [
            'course_ids' => $courseIds,
            'subject_ids' => $subjectIds->all(),
            'variants' => $variants,
            'primary_subject_id' => $primarySubjectId,
        ];
    }

    /**
     * Resolve strictly active, paid student IDs eligible for an assessment.
     */
    private function eligibleEnrolledStudentIds(Assessment $assessment): Collection
    {
        $assessment->loadMissing(['class.privateEnrollment', 'class.privateStudent', 'class.subject', 'subject']);
        $class = $assessment->class;

        if ($class && $class->is_private) {
            $studentId = (int) ($class->private_student_id ?? 0);
            if (! $studentId) {
                return collect();
            }

            $priv = $class->privateEnrollment;
            if ($priv) {
                $isActivePrivate = $priv->status === 'active'
                    && (! $priv->expires_at || $priv->expires_at->copy()->endOfDay()->gte(now()))
                    && ((int) $priv->session_quota <= 0 || (int) $priv->sessions_completed < (int) $priv->session_quota);

                return $isActivePrivate ? collect([$studentId]) : collect();
            }

            if (PrivateClassEnrollment::withTrashed()->where('class_id', $class->id)->exists()) {
                return collect();
            }

            if (CoursesEnrollment::where('student_id', $studentId)->exists()) {
                $hasActiveCourse = CoursesEnrollment::where('student_id', $studentId)
                    ->where(fn ($q) => $this->applyActiveEnrollmentFilter($q))
                    ->exists();

                return $hasActiveCourse ? collect([$studentId]) : collect();
            }

            return collect([$studentId]);
        }

        $track = $this->resolveAssessmentTrack($assessment);
        $subjectIds = $track['subject_ids'];
        $courseIds = $track['course_ids'];

        if (empty($subjectIds)) {
            return collect();
        }

        // 1. Students with explicit active paid subject enrollments matching the track/subject
        $directIds = CoursesEnrollment::query()
            ->where(fn ($q) => $this->applyActiveEnrollmentFilter($q, $courseIds))
            ->whereHas('subjects', function ($sq) use ($subjectIds) {
                $sq->whereNull('deleted_at')->whereIn('subject_id', $subjectIds);
            })
            ->pluck('student_id');

        // 2. Active paid course enrollments without explicit subject selections (course-wide fallback)
        $courseSubjectCourseIds = DB::table('course_subject')
            ->whereIn('subject_id', $subjectIds)
            ->pluck('course_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $fallbackIds = collect();
        $effectiveCourseIds = $courseIds !== null
            ? array_values(array_intersect($courseIds, $courseSubjectCourseIds))
            : $courseSubjectCourseIds;

        if (! empty($effectiveCourseIds)) {
            $fallbackIds = CoursesEnrollment::query()
                ->where(fn ($q) => $this->applyActiveEnrollmentFilter($q, $effectiveCourseIds))
                ->whereDoesntHave('subjects', fn ($sq) => $sq->whereNull('deleted_at'))
                ->pluck('student_id');
        }

        return $directIds
            ->concat($fallbackIds)
            ->map(fn ($id) => (int) $id)
            ->filter()
            ->unique()
            ->values();
    }

    /**
     * Build an in-memory map of a student's active paid enrollments and subjects.
     */
    private function buildStudentEligibilityContext(Student $student): array
    {
        $activeEnrollments = CoursesEnrollment::with(['subjects.subject'])
            ->where('student_id', $student->id)
            ->where(fn ($q) => $this->applyActiveEnrollmentFilter($q))
            ->get();

        $byCourse = [];
        foreach ($activeEnrollments as $enrollment) {
            $cid = (int) $enrollment->course_id;
            if (! isset($byCourse[$cid])) {
                $byCourse[$cid] = ['subject_ids' => [], 'variants' => []];
            }

            $activeSubs = $enrollment->subjects->whereNull('deleted_at');
            if ($activeSubs->isNotEmpty()) {
                foreach ($activeSubs as $subEnrollment) {
                    $sid = (int) $subEnrollment->subject_id;
                    if ($sid) {
                        $byCourse[$cid]['subject_ids'][$sid] = true;
                    }
                    foreach ($this->normalizeSubjectVariants($subEnrollment->subject?->name) as $variant) {
                        $byCourse[$cid]['variants'][$variant] = true;
                    }
                }
            } else {
                $linkedSubjectIds = DB::table('course_subject')
                    ->where('course_id', $cid)
                    ->pluck('subject_id');
                $linkedSubjects = Subject::whereIn('id', $linkedSubjectIds)->get(['id', 'name']);
                foreach ($linkedSubjects as $linked) {
                    $byCourse[$cid]['subject_ids'][(int) $linked->id] = true;
                    foreach ($this->normalizeSubjectVariants($linked->name) as $variant) {
                        $byCourse[$cid]['variants'][$variant] = true;
                    }
                }
            }
        }

        return ['by_course' => $byCourse];
    }

    private function studentCanAccessAssessmentWithContext(Student $student, Assessment $assessment, array $context): bool
    {
        $assessment->loadMissing(['class.privateEnrollment', 'class.subject', 'subject']);
        $class = $assessment->class;

        if ($class && $class->is_private) {
            if ((int) $class->private_student_id !== (int) $student->id) {
                return false;
            }
            $priv = $class->privateEnrollment;
            if ($priv) {
                return $priv->status === 'active'
                    && (! $priv->expires_at || $priv->expires_at->copy()->endOfDay()->gte(now()))
                    && ((int) $priv->session_quota <= 0 || (int) $priv->sessions_completed < (int) $priv->session_quota);
            }
            if (PrivateClassEnrollment::withTrashed()->where('class_id', $class->id)->exists()) {
                return false;
            }
            if (CoursesEnrollment::where('student_id', $student->id)->exists()) {
                return ! empty($context['by_course']);
            }
            return true;
        }

        $track = $this->resolveAssessmentTrack($assessment);
        $allowedCourseIds = $track['course_ids'];
        $targetSubjectIds = $track['subject_ids'];
        $targetVariants = $track['variants'];

        foreach ($context['by_course'] as $courseId => $entry) {
            if ($allowedCourseIds !== null && ! in_array((int) $courseId, $allowedCourseIds, true)) {
                continue;
            }

            foreach ($targetSubjectIds as $sid) {
                if (isset($entry['subject_ids'][(int) $sid])) {
                    return true;
                }
            }

            foreach ($targetVariants as $variant) {
                if (isset($entry['variants'][$variant])) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Throw unless the student is actively enrolled in the assessment's subject/class.
     */
    private function ensureStudentEnrolled(Student $student, Assessment $assessment): void
    {
        $hasSubmission = AssessmentSubmission::where('assessment_id', $assessment->id)
            ->where('student_id', $student->id)
            ->exists();
        if ($hasSubmission) {
            return;
        }

        $context = $this->buildStudentEligibilityContext($student);
        if ($this->studentCanAccessAssessmentWithContext($student, $assessment, $context)) {
            return;
        }

        throw ValidationException::withMessages(['assessment' => 'You are not enrolled in this assessment.']);
    }

    /**
     * Fetch the student's existing submission (with answers and files) if any.
     */
    private function submissionFor(Student $student, Assessment $assessment): ?AssessmentSubmission
    {
        return AssessmentSubmission::where('assessment_id', $assessment->id)
            ->where('student_id', $student->id)
            ->with('answers.files')
            ->first();
    }

    /**
     * List all student submissions for an assessment (admin view).
     */
    public function adminSubmissionsList(Assessment $assessment): array
    {
        return $assessment->submissions()
            ->with('student')
            ->latest()
            ->get()
            ->map(fn (AssessmentSubmission $s) => array_merge(
                $s->toArray(),
                ['questions_answered' => $s->answers()->whereNotNull('marks_awarded')->count()]
            ))
            ->all();
    }
}
