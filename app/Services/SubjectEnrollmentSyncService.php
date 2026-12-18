<?php

namespace App\Services;

use App\Models\Course;
use App\Models\CoursesEnrollment;
use App\Models\Payment;
use App\Models\StudentSubjectChange;
use App\Models\Subject;
use App\Models\SubjectsEnrollment;
use Illuminate\Support\Collection;

class SubjectEnrollmentSyncService
{
    public const JAMB_MAX_SUBJECTS = 4;
    public const OLEVEL_MAX_SUBJECTS = 9;

    public function isJambCourse(?Course $course, ?CoursesEnrollment $enrollment = null): bool
    {
        $track = strtoupper(trim((string) ($enrollment?->exam_track ?? '')));
        if ($track === 'JAMB') {
            return true;
        }

        $courseId = (int) ($course?->id ?? $enrollment?->course_id ?? 0);
        if ($courseId === 1) {
            return true;
        }

        $title = strtolower((string) ($course?->title ?? ''));
        $slug = strtolower((string) ($course?->slug ?? ''));

        return str_contains($title, 'jamb') || str_contains($slug, 'jamb');
    }

    public function maxSubjectsForCourse(?Course $course, ?CoursesEnrollment $enrollment = null): int
    {
        return $this->isJambCourse($course, $enrollment)
            ? self::JAMB_MAX_SUBJECTS
            : self::OLEVEL_MAX_SUBJECTS;
    }

    /**
     * Extract strictly positive integer subject IDs in sorted unique order.
     */
    public function normalizePositiveIds(array $values): array
    {
        $ids = [];
        foreach ($values as $value) {
            if (is_array($value)) {
                $value = $value['id'] ?? $value['subject_id'] ?? null;
            }
            if ((is_int($value) || is_string($value)) && preg_match('/^[1-9][0-9]*$/D', trim((string) $value))) {
                $id = filter_var(trim((string) $value), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($id !== false) {
                    $ids[] = $id;
                }
            }
        }
        $ids = array_values(array_unique($ids));
        sort($ids, SORT_NUMERIC);

        return $ids;
    }

    /**
     * Resolve arbitrary subject payload items (IDs, {id}, or exact subject names) to existing Subject IDs.
     */
    public function resolveSubjectIds(array $rawItems, bool $requireActive = false): array
    {
        $numericCandidates = [];
        $nameCandidates = [];

        foreach ($rawItems as $item) {
            if (is_array($item)) {
                $rawId = $item['id'] ?? $item['subject_id'] ?? null;
                if ($rawId !== null && $rawId !== '') {
                    $numericCandidates[] = $rawId;
                } elseif (!empty($item['name']) && is_string($item['name'])) {
                    $nameCandidates[] = trim($item['name']);
                }
                continue;
            }

            if (is_numeric($item) && (int) $item > 0) {
                $numericCandidates[] = (int) $item;
            } elseif (is_string($item) && trim($item) !== '') {
                $nameCandidates[] = trim($item);
            }
        }

        $resolved = [];
        $cleanIds = $this->normalizePositiveIds($numericCandidates);
        if (!empty($cleanIds)) {
            $q = Subject::query()->whereIn('id', $cleanIds);
            if ($requireActive) {
                $q->where('status', 'active');
            }
            $resolved = array_merge($resolved, $q->pluck('id')->map(fn ($id) => (int) $id)->all());
        }

        if (!empty($nameCandidates)) {
            $q = Subject::query()->whereIn('name', array_values(array_unique($nameCandidates)));
            if ($requireActive) {
                $q->where('status', 'active');
            }
            $resolved = array_merge($resolved, $q->pluck('id')->map(fn ($id) => (int) $id)->all());
        }

        $resolved = array_values(array_unique($resolved));
        sort($resolved, SORT_NUMERIC);

        return $resolved;
    }

    /**
     * Extract saved subject selection from any supported payment meta format.
     *
     * @return array{source: ?string, raw_subjects: ?array, ids: int[], invalid: bool}
     */
    public function extractPaymentSubjectData(Payment $payment, int $studentId, int $courseId): array
    {
        $meta = is_array($payment->meta) ? $payment->meta : [];

        // 1. Canonical server-persisted Paystack initiation / selection array
        if (array_key_exists('selected_subjects', $meta) && $meta['selected_subjects'] !== null) {
            return $this->validateExtractedList('server_selected', $meta['selected_subjects']);
        }

        // 2. Direct bank transfer metadata
        $bankTransferSubjects = data_get($meta, 'bank_transfer.subjects');
        if ($bankTransferSubjects !== null) {
            return $this->validateExtractedList('bank_transfer', $bankTransferSubjects);
        }

        // 3. Paystack webhook / verified provider payload metadata
        if ($payment->gateway === 'paystack') {
            $rawPaystackMeta = data_get($meta, 'paystack.metadata');
            if (is_string($rawPaystackMeta)) {
                $decoded = json_decode($rawPaystackMeta, true);
                $rawPaystackMeta = is_array($decoded) ? $decoded : null;
            }
            if (is_array($rawPaystackMeta)) {
                $matched = $this->findSubjectsInPaystackMeta($rawPaystackMeta, $studentId, $courseId);
                if ($matched !== null) {
                    return $this->validateExtractedList('paystack_metadata', $matched);
                }
            }
        }

        return [
            'source' => null,
            'raw_subjects' => null,
            'ids' => [],
            'invalid' => false,
        ];
    }

    /**
     * Extract raw subject list matching (studentId, courseId) from Paystack metadata.
     */
    public function findSubjectsInPaystackMeta(array $meta, int $studentId, int $courseId): mixed
    {
        if (!empty($meta['students']) && is_array($meta['students'])) {
            foreach ($meta['students'] as $studentEntry) {
                if ((int) ($studentEntry['student_id'] ?? 0) !== $studentId) {
                    continue;
                }
                foreach ($studentEntry['courses'] ?? [] as $courseEntry) {
                    if ((int) ($courseEntry['course_id'] ?? 0) === $courseId && array_key_exists('subjects', $courseEntry)) {
                        return $courseEntry['subjects'];
                    }
                }
            }
        }

        if (!empty($meta['courses']) && is_array($meta['courses'])) {
            foreach ($meta['courses'] as $courseEntry) {
                $entryCourseId = (int) ($courseEntry['course_id'] ?? 0);
                if (($entryCourseId === $courseId || (count($meta['courses']) === 1 && $entryCourseId === 0))
                    && array_key_exists('subjects', $courseEntry)) {
                    return $courseEntry['subjects'];
                }
            }
        }

        $metaCourseId = (int) ($meta['course_id'] ?? 0);
        if (array_key_exists('subjects', $meta) && ($metaCourseId === 0 || $metaCourseId === $courseId)) {
            return $meta['subjects'];
        }

        return null;
    }

    /**
     * Determine whether falling back to all active subjects in a course would dangerously over-enroll a JAMB record.
     */
    public function shouldSkipDefaultCatalogueFallback(?Course $course, ?CoursesEnrollment $enrollment, Collection|array $defaultSubjects): bool
    {
        $count = is_array($defaultSubjects) ? count($defaultSubjects) : $defaultSubjects->count();

        return $this->isJambCourse($course, $enrollment) && $count > self::JAMB_MAX_SUBJECTS;
    }

    /**
     * Attach/restore validated subject IDs on an enrollment and optionally soft-delete unselected extras.
     */
    public function syncEnrollmentSubjects(
        CoursesEnrollment $enrollment,
        array $subjectIds,
        bool $pruneExtras = false,
        ?int $staffId = null,
        ?string $auditReason = null
    ): array {
        $ids = $this->normalizePositiveIds($subjectIds);
        $studentId = (int) $enrollment->student_id;

        foreach ($ids as $subId) {
            $existing = SubjectsEnrollment::withTrashed()
                ->where('course_enrollment_id', $enrollment->id)
                ->where('student_id', $studentId)
                ->where('subject_id', $subId)
                ->first();

            if ($existing) {
                if ($existing->trashed()) {
                    $existing->restore();
                }
            } else {
                SubjectsEnrollment::create([
                    'course_enrollment_id' => $enrollment->id,
                    'student_id' => $studentId,
                    'subject_id' => $subId,
                ]);
            }
        }

        $removedCount = 0;
        if ($pruneExtras && !empty($ids)) {
            $extras = SubjectsEnrollment::query()
                ->where('course_enrollment_id', $enrollment->id)
                ->where('student_id', $studentId)
                ->whereNotIn('subject_id', $ids)
                ->get();

            $now = now();
            foreach ($extras as $extra) {
                if ($extra->delete()) {
                    $removedCount++;
                    if ($auditReason !== null) {
                        StudentSubjectChange::create([
                            'student_id' => $studentId,
                            'course_enrollment_id' => $enrollment->id,
                            'action_type' => 'remove',
                            'old_subject_id' => $extra->subject_id,
                            'new_subject_id' => null,
                            'reason' => $auditReason,
                            'changed_by_staff_id' => $staffId,
                            'acknowledged_at' => $now,
                        ]);
                    }
                }
            }
        }

        return [
            'kept_ids' => $ids,
            'removed_count' => $removedCount,
        ];
    }

    private function validateExtractedList(string $source, mixed $raw): array
    {
        if (!is_array($raw)) {
            return [
                'source' => $source,
                'raw_subjects' => null,
                'ids' => [],
                'invalid' => true,
            ];
        }

        $ids = $this->normalizePositiveIds($raw);

        return [
            'source' => $source,
            'raw_subjects' => $raw,
            'ids' => $ids,
            'invalid' => count($raw) > self::JAMB_MAX_SUBJECTS || count($raw) !== count($ids),
        ];
    }
}
