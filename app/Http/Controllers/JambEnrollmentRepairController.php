<?php

namespace App\Http\Controllers;

use App\Models\CoursesEnrollment;
use App\Models\Payment;
use App\Models\Staff;
use App\Models\Student;
use App\Models\StudentSubjectChange;
use App\Models\Subject;
use App\Models\SubjectsEnrollment;
use App\Services\SubjectEnrollmentSyncService;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use JsonException;

class JambEnrollmentRepairController extends Controller
{
    public function preview(Request $request, int $studentId, int $enrollmentId): JsonResponse
    {
        $staff = $this->admin($request);
        $state = $this->snapshot($studentId, $enrollmentId)['view'];
        $eval = $this->evaluateRegistrationPayments($state);

        if ($eval['status'] !== 'resolved') {
            $manualEligible = $eval['status'] === 'missing'
                && (count($state['subjects']) > 4 || count($state['subjects']) === 0);

            return $this->json([
                'message' => $eval['message'],
                'manual_resolution_eligible' => $manualEligible,
                'reason_code' => $eval['status'],
                'payments' => $state['payments'],
            ], 409);
        }

        $payment = $eval['payment'];
        $keep = $payment['selected_subject_ids'];
        $this->assertKeep($state, $keep);

        return $this->json([
            'preview_token' => Crypt::encryptString(json_encode([
                'purpose' => 'jamb_enrollment_repair_v1',
                'staff_id' => (int) $staff->id,
                'student_id' => $studentId,
                'enrollment_id' => $enrollmentId,
                'revision' => $state['revision'],
                'expires' => now()->addMinutes(10)->timestamp,
            ], JSON_THROW_ON_ERROR)),
            'enrollment_code' => $state['enrollment_code'],
            'payment' => $payment,
            'keep' => array_values(array_filter($state['subjects'], fn ($row) => in_array($row['id'], $keep, true))),
            'remove' => array_values(array_filter($state['subjects'], fn ($row) => ! in_array($row['id'], $keep, true))),
        ]);
    }

    public function apply(Request $request, int $studentId, int $enrollmentId): JsonResponse
    {
        $staff = $this->admin($request);
        $input = $request->validate([
            'preview_token' => 'required|string|max:8192',
            'confirm' => 'required|accepted',
        ]);
        $token = $this->decodeToken(
            $input['preview_token'],
            'jamb_enrollment_repair_v1',
            (int) $staff->id,
            $studentId,
            $enrollmentId
        );

        $syncService = app(SubjectEnrollmentSyncService::class);
        $result = DB::transaction(function () use ($studentId, $enrollmentId, $staff, $token, $syncService) {
            $snapshot = $this->snapshot($studentId, $enrollmentId, true);
            $state = $snapshot['view'];
            abort_unless(hash_equals($state['revision'], $token['revision']), 409, 'The enrollment changed. Nothing was applied. Reload and review again.');
            $payment = $this->registrationPayment($state);
            $keep = $payment['selected_subject_ids'];
            $this->assertKeep($state, $keep);
            $time = now();
            $audit = "JAMB enrollment repair from linked registration payment #{$payment['id']}; retained subject IDs: ".implode(', ', $keep).'.';
            $removed = 0;

            foreach ($snapshot['links'] as $link) {
                if (in_array((int) $link->subject_id, $keep, true)) {
                    continue;
                }
                abort_unless($link->delete(), 409, 'A subject could not be changed. Nothing was applied.');
                StudentSubjectChange::create([
                    'student_id' => $studentId,
                    'course_enrollment_id' => $enrollmentId,
                    'action_type' => 'remove',
                    'old_subject_id' => $link->subject_id,
                    'new_subject_id' => null,
                    'reason' => $audit,
                    'changed_by_staff_id' => $staff->id,
                    // Audit only; do not queue one student popup for each removed link.
                    'acknowledged_at' => $time,
                ]);
                $removed++;
            }

            $remaining = SubjectsEnrollment::where('course_enrollment_id', $enrollmentId)
                ->where('student_id', $studentId)->lockForUpdate()->get(['subject_id']);
            abort_unless(
                $remaining->count() === count($keep) && $syncService->normalizePositiveIds($remaining->pluck('subject_id')->all()) === $keep,
                409,
                'Subject rows changed during repair. Nothing was applied.'
            );

            return ['remaining_count' => count($keep), 'removed_count' => $removed];
        }, 3);

        return $this->json($result + ['message' => 'JAMB subjects corrected for this enrollment.']);
    }

    public function manualPreview(Request $request, int $studentId, int $enrollmentId): JsonResponse
    {
        $staff = $this->admin($request);
        $snapshot = $this->snapshot($studentId, $enrollmentId);
        $state = $snapshot['view'];

        abort_unless(
            count($state['subjects']) > 4 || count($state['subjects']) === 0,
            409,
            'Manual resolution is only allowed when JAMB subjects are missing or exceed 4.'
        );

        $eval = $this->evaluateRegistrationPayments($state);
        abort_if($eval['status'] === 'conflict' || $eval['status'] === 'invalid', 409, $eval['message']);
        abort_if($eval['status'] === 'resolved', 409, 'Linked payment evidence exists for this enrollment. Use payment-backed repair instead.');

        return $this->json([
            'manual_token' => Crypt::encryptString(json_encode([
                'purpose' => 'jamb_enrollment_manual_repair_v1',
                'staff_id' => (int) $staff->id,
                'student_id' => $studentId,
                'enrollment_id' => $enrollmentId,
                'revision' => $state['revision'],
                'expires' => now()->addMinutes(10)->timestamp,
            ], JSON_THROW_ON_ERROR)),
            'enrollment_code' => $state['enrollment_code'],
            'course_title' => $state['course_title'],
            'current_subjects' => $state['subjects'],
            'available_subjects' => $snapshot['available_subjects'],
            'payments' => $state['payments'],
        ]);
    }

    public function manualApply(Request $request, int $studentId, int $enrollmentId): JsonResponse
    {
        $staff = $this->admin($request);
        $input = $request->validate([
            'manual_token' => 'required|string|max:8192',
            'subject_ids' => 'required|array|min:1|max:4',
            'subject_ids.*' => 'integer|min:1',
            'reason' => 'required|string|min:5|max:500',
            'confirm' => 'required|accepted',
        ]);

        $token = $this->decodeToken(
            $input['manual_token'],
            'jamb_enrollment_manual_repair_v1',
            (int) $staff->id,
            $studentId,
            $enrollmentId
        );

        $syncService = app(SubjectEnrollmentSyncService::class);
        $keep = $syncService->normalizePositiveIds($input['subject_ids']);
        abort_if(
            count($keep) < 1 || count($keep) > 4 || count($keep) !== count($input['subject_ids']),
            422,
            'Select 1 to 4 distinct valid JAMB subjects.'
        );

        $result = DB::transaction(function () use ($studentId, $enrollmentId, $staff, $token, $keep, $input, $syncService) {
            $snapshot = $this->snapshot($studentId, $enrollmentId, true);
            $state = $snapshot['view'];
            abort_unless(hash_equals($state['revision'], $token['revision']), 409, 'The enrollment changed. Nothing was applied. Reload and review again.');
            abort_unless(
                count($state['subjects']) > 4 || count($state['subjects']) === 0,
                409,
                'Manual resolution is only allowed when JAMB subjects are missing or exceed 4.'
            );

            $eval = $this->evaluateRegistrationPayments($state);
            abort_if($eval['status'] === 'conflict' || $eval['status'] === 'invalid', 409, $eval['message']);
            abort_if($eval['status'] === 'resolved', 409, 'Linked payment evidence exists for this enrollment. Use payment-backed repair instead.');

            $mappedCount = Subject::query()
                ->whereIn('id', $keep)
                ->where('status', 'active')
                ->whereHas('courses', fn ($query) => $query->whereKey($snapshot['course']->id))
                ->count();
            abort_unless($mappedCount === count($keep), 422, 'One or more selected subjects are not active or not mapped to this JAMB course.');

            $time = now();
            $audit = 'Manual JAMB enrollment resolution: '.trim($input['reason']).'; confirmed subject IDs: '.implode(', ', $keep).'.';
            $removed = 0;
            $added = 0;
            $activeIds = [];

            foreach ($snapshot['links'] as $link) {
                $sid = (int) $link->subject_id;
                if (in_array($sid, $keep, true)) {
                    $activeIds[] = $sid;
                    continue;
                }
                abort_unless($link->delete(), 409, 'A subject could not be changed. Nothing was applied.');
                StudentSubjectChange::create([
                    'student_id' => $studentId,
                    'course_enrollment_id' => $enrollmentId,
                    'action_type' => 'remove',
                    'old_subject_id' => $sid,
                    'new_subject_id' => null,
                    'reason' => $audit,
                    'changed_by_staff_id' => $staff->id,
                    'acknowledged_at' => $time,
                ]);
                $removed++;
            }

            foreach ($keep as $subId) {
                if (in_array($subId, $activeIds, true)) {
                    continue;
                }
                $existing = SubjectsEnrollment::withTrashed()
                    ->where('course_enrollment_id', $enrollmentId)
                    ->where('student_id', $studentId)
                    ->where('subject_id', $subId)
                    ->first();

                if ($existing) {
                    if ($existing->trashed()) {
                        $existing->restore();
                    }
                } else {
                    SubjectsEnrollment::create([
                        'course_enrollment_id' => $enrollmentId,
                        'student_id' => $studentId,
                        'subject_id' => $subId,
                    ]);
                }

                StudentSubjectChange::create([
                    'student_id' => $studentId,
                    'course_enrollment_id' => $enrollmentId,
                    'action_type' => 'add',
                    'old_subject_id' => null,
                    'new_subject_id' => $subId,
                    'reason' => $audit,
                    'changed_by_staff_id' => $staff->id,
                    'acknowledged_at' => $time,
                ]);
                $added++;
            }

            // Record confirmed subjects and clear needs_subject_selection flag on linked successful payments.
            foreach ($snapshot['payment_models'] as $paymentModel) {
                $pMeta = is_array($paymentModel->meta) ? $paymentModel->meta : [];
                unset($pMeta['needs_subject_selection']);
                $pMeta['selected_subjects'] = $keep;
                $pMeta['manual_subject_resolution'] = [
                    'by_staff_id' => (int) $staff->id,
                    'reason' => trim($input['reason']),
                    'subject_ids' => $keep,
                    'at' => $time->toIso8601String(),
                ];
                $paymentModel->update(['meta' => $pMeta]);
            }

            $remaining = SubjectsEnrollment::where('course_enrollment_id', $enrollmentId)
                ->where('student_id', $studentId)->lockForUpdate()->get(['subject_id']);
            abort_unless(
                $remaining->count() === count($keep) && $syncService->normalizePositiveIds($remaining->pluck('subject_id')->all()) === $keep,
                409,
                'Subject rows changed during resolution. Nothing was applied.'
            );

            return [
                'remaining_count' => count($keep),
                'removed_count' => $removed,
                'added_count' => $added,
                'kept_subject_ids' => $keep,
            ];
        }, 3);

        return $this->json($result + ['message' => 'JAMB subjects confirmed and updated for this enrollment.']);
    }

    private function json(array $body, int $status = 200): JsonResponse
    {
        return response()->json($body, $status)->header('Cache-Control', 'no-store');
    }

    private function admin(Request $request): Staff
    {
        $staff = $request->user();
        abort_unless($staff instanceof Staff && strtolower((string) $staff->role) === 'admin', 403);

        return $staff;
    }

    private function decodeToken(string $rawToken, string $expectedPurpose, int $staffId, int $studentId, int $enrollmentId): array
    {
        try {
            $token = json_decode(Crypt::decryptString($rawToken), true, 512, JSON_THROW_ON_ERROR);
        } catch (DecryptException | JsonException) {
            abort(422, 'Invalid repair preview. Reload and preview again.');
        }

        abort_unless(
            is_array($token)
            && ($token['purpose'] ?? null) === $expectedPurpose
            && ($token['staff_id'] ?? null) === $staffId
            && ($token['student_id'] ?? null) === $studentId
            && ($token['enrollment_id'] ?? null) === $enrollmentId
            && ($token['expires'] ?? 0) > now()->timestamp,
            409,
            'The preview expired or belongs to a different record. Reload and review again.'
        );

        return $token;
    }

    private function assertKeep(array $state, array $keep): void
    {
        abort_unless(count($state['subjects']) > 4, 409, 'This JAMB enrollment is not over the limit.');
        $eligible = array_column(array_filter($state['subjects'], fn ($row) => $row['can_keep']), 'id');
        abort_if(count($keep) < 1 || count($keep) > 4 || array_diff($keep, $eligible) !== [], 422,
            'The payment’s subject list does not match existing subjects mapped to this JAMB enrollment. Nothing was changed.');
    }

    private function snapshot(int $studentId, int $enrollmentId, bool $lock = false): array
    {
        $syncService = app(SubjectEnrollmentSyncService::class);
        $studentQuery = Student::query()->whereKey($studentId);
        $enrollmentQuery = CoursesEnrollment::query()->whereKey($enrollmentId)->where('student_id', $studentId);
        if ($lock) {
            $studentQuery->lockForUpdate();
            $enrollmentQuery->lockForUpdate();
        }
        $studentQuery->firstOrFail();
        $enrollment = $enrollmentQuery->firstOrFail();
        $course = $enrollment->course;
        abort_unless($course && ! $course->trashed() && $syncService->isJambCourse($course, $enrollment), 404, 'JAMB enrollment not found.');
        abort_unless($enrollment->status === 'active' && ! ($enrollment->end_date?->isPast()), 409,
            'Only an active, unexpired JAMB enrollment can be corrected here.');

        $linkQuery = SubjectsEnrollment::query()->where('course_enrollment_id', $enrollmentId)->orderBy('id');
        if ($lock) {
            $linkQuery->lockForUpdate();
        }
        $links = $linkQuery->get();
        abort_if($links->contains(fn ($link) => (int) $link->student_id !== $studentId), 409,
            'Inconsistent student link. Do not apply a repair.');
        $subjectIds = $syncService->normalizePositiveIds($links->pluck('subject_id')->all());
        abort_unless(count($subjectIds) === $links->count(), 409, 'Duplicate subject rows require separate review.');
        $names = Subject::withTrashed()->whereIn('id', $subjectIds)->pluck('name', 'id');
        $mapped = Subject::query()->whereIn('id', $subjectIds)
            ->whereHas('courses', fn ($query) => $query->whereKey($course->id))
            ->pluck('subjects.id')->map(fn ($id) => (int) $id)->all();

        $subjects = array_map(fn ($id) => [
            'id' => $id,
            'name' => $names[$id] ?? "Subject #{$id}",
            'can_keep' => in_array($id, $mapped, true),
        ], $subjectIds);

        $availableSubjects = Subject::query()
            ->where('status', 'active')
            ->whereHas('courses', fn ($query) => $query->whereKey($course->id))
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn ($s) => ['id' => (int) $s->id, 'name' => $s->name])
            ->values()
            ->all();

        $paymentQuery = Payment::query()->where('course_enrollment_id', $enrollmentId)
            ->where('student_id', $studentId)->whereIn('status', ['successful', 'paid'])->latest('id');
        if ($lock) {
            $paymentQuery->lockForUpdate();
        }

        $paymentModels = $paymentQuery->get();
        $payments = $paymentModels->map(function (Payment $payment) use ($syncService, $studentId, $course) {
            $extracted = $syncService->extractPaymentSubjectData($payment, $studentId, (int) $course->id);
            $isRenewal = filter_var(data_get($payment->meta, 'bank_transfer.is_renewal', false), FILTER_VALIDATE_BOOLEAN)
                || filter_var(data_get($payment->meta, 'paystack_initiated.is_renewal', false), FILTER_VALIDATE_BOOLEAN)
                || data_get($payment->meta, 'paystack.metadata.type') === 'course_renewal'
                || filter_var(data_get($payment->meta, 'paystack.metadata.is_renewal', false), FILTER_VALIDATE_BOOLEAN);

            return [
                'id' => (int) $payment->id,
                'reference' => $payment->gateway_reference,
                'gateway' => $payment->gateway,
                'payment_method' => $payment->payment_method,
                'source' => $extracted['source'],
                'paid_at' => ($payment->paid_at ?? $payment->created_at)?->toISOString(),
                'selected_subject_ids' => $extracted['ids'],
                'selection_invalid' => $extracted['invalid'],
                'needs_subject_selection' => filter_var(data_get($payment->meta, 'needs_subject_selection', false), FILTER_VALIDATE_BOOLEAN),
                'renewal' => $isRenewal,
                'updated' => $payment->updated_at?->toISOString(),
            ];
        })->all();

        $view = [
            'enrollment_code' => $enrollment->enrollment_code,
            'course_title' => $course->title,
            'subjects' => $subjects,
            'payments' => $payments,
        ];
        $view['revision'] = hash('sha256', json_encode([
            $studentId, $enrollmentId, $enrollment->course_id, $enrollment->end_date?->toISOString(),
            $links->map(fn ($row) => [(int) $row->id, (int) $row->subject_id, $row->updated_at?->toISOString()])->all(),
            $view,
        ], JSON_THROW_ON_ERROR));

        return [
            'view' => $view,
            'links' => $links,
            'course' => $course,
            'available_subjects' => $availableSubjects,
            'payment_models' => $paymentModels,
        ];
    }

    private function evaluateRegistrationPayments(array $state): array
    {
        $candidate = null;
        foreach ($state['payments'] as $payment) {
            if ($payment['renewal']) {
                continue;
            }
            if ($payment['selection_invalid']) {
                return [
                    'status' => 'invalid',
                    'message' => 'A linked registration payment contains an incomplete or invalid subject list. Nothing was changed.',
                ];
            }
            if ($payment['selected_subject_ids'] === []) {
                continue;
            }
            if ($candidate && $candidate['selected_subject_ids'] !== $payment['selected_subject_ids']) {
                return [
                    'status' => 'conflict',
                    'message' => 'Linked registration payments disagree on the subject list. Nothing was changed.',
                ];
            }
            $candidate ??= $payment;
        }

        if (! $candidate) {
            return [
                'status' => 'missing',
                'message' => 'No confirmed registration payment linked to this JAMB enrollment has a saved subject list. Nothing was changed.',
            ];
        }

        return [
            'status' => 'resolved',
            'payment' => $candidate,
        ];
    }

    private function registrationPayment(array $state): array
    {
        $eval = $this->evaluateRegistrationPayments($state);
        if ($eval['status'] !== 'resolved') {
            abort(409, $eval['message']);
        }

        return $eval['payment'];
    }
}
