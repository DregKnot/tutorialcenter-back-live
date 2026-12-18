<?php

namespace App\Services;

use App\Models\Course;
use App\Models\CoursesEnrollment;
use App\Models\Payment;
use App\Models\Student;
use App\Models\Subject;
use App\Models\SubjectsEnrollment;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class PaystackService
{
    protected string $secretKey;
    protected string $baseUrl;

    public function __construct()
    {
        $this->secretKey = (string) config('services.paystack.secret_key');
        $this->baseUrl = rtrim((string) config('services.paystack.payment_url', 'https://api.paystack.co'), '/');
    }

    /**
     * Verify transaction with Paystack API server-to-server.
     */
    public function verifyTransaction(string $reference): array
    {
        if (empty(trim($this->secretKey))) {
            Log::warning('Paystack secret key is not configured in environment.', ['reference' => $reference]);
            return [
                'status' => false,
                'message' => 'Paystack secret key is not configured in backend environment.',
                'data' => null,
            ];
        }

        try {
            $response = Http::withToken($this->secretKey)
                ->acceptJson()
                ->timeout(15)
                ->get("{$this->baseUrl}/transaction/verify/" . urlencode($reference));

            if (!$response->successful()) {
                Log::error('Paystack verification HTTP error', [
                    'reference' => $reference,
                    'status' => $response->status(),
                    'body' => $response->json(),
                ]);

                return [
                    'status' => false,
                    'message' => $response->json('message') ?? 'Paystack verification request failed.',
                    'data' => null,
                ];
            }

            $payload = $response->json();
            $status = $payload['status'] ?? false;
            $data = $payload['data'] ?? [];
            $gatewayStatus = $data['status'] ?? null;

            if ($status && $gatewayStatus === 'success') {
                return [
                    'status' => true,
                    'message' => 'Transaction verified successfully.',
                    'data' => $data,
                ];
            }

            return [
                'status' => false,
                'message' => $data['gateway_response'] ?? ($payload['message'] ?? 'Transaction was not successful.'),
                'data' => $data,
            ];
        } catch (\Throwable $e) {
            Log::error('Paystack verification exception', [
                'reference' => $reference,
                'error' => $e->getMessage(),
            ]);

            return [
                'status' => false,
                'message' => 'Exception during Paystack verification: ' . $e->getMessage(),
                'data' => null,
            ];
        }
    }

    /**
     * Validate incoming Paystack Webhook HMAC-SHA512 signature.
     */
    public function validateWebhookSignature(string $rawPayload, ?string $signature): bool
    {
        if (empty($signature) || empty($this->secretKey)) {
            return false;
        }

        $computedSignature = hash_hmac('sha512', $rawPayload, $this->secretKey);

        return hash_equals($computedSignature, $signature);
    }

    /**
     * Core idempotent processor for successful payments (from Webhook or Atomic Verification).
     */
    public function processSuccessfulPayment(array $data, array $fallbackContext = []): array
    {
        $reference = $data['reference'] ?? ($fallbackContext['reference'] ?? null);
        if (!$reference) {
            throw new \InvalidArgumentException('Payment reference is missing.');
        }

        return DB::transaction(function () use ($data, $reference, $fallbackContext) {
            // 1. Idempotency is keyed on (reference, enrollment), because one
            //    Paystack reference may cover several courses. Looking up a
            //    single row here previously short-circuited the whole call and
            //    left every course after the first one unactivated.
            $existingPayments = Payment::where('gateway_reference', $reference)
                ->where('status', 'successful')
                ->lockForUpdate()
                ->get();

            $initiatedPayments = Payment::where('gateway_reference', $reference)
                ->whereIn('status', ['pending', 'failed'])
                ->with('enrollment')
                ->lockForUpdate()
                ->get();

            $hadSuccessfulPayments = $existingPayments->isNotEmpty();

            $amountPaid = isset($data['amount']) ? ((float) $data['amount']) / 100 : ((float) ($fallbackContext['amount'] ?? 0));
            $paidAt = isset($data['paid_at']) ? new \DateTime($data['paid_at']) : now();
            $channel = $data['channel'] ?? ($fallbackContext['payment_method'] ?? 'card');
            $metadata = $data['metadata'] ?? ($fallbackContext['metadata'] ?? []);
            if (empty($metadata) && !empty($fallbackContext)) {
                $metadata = $fallbackContext;
            }
            if (is_string($metadata)) {
                $metadata = json_decode($metadata, true) ?: [];
            }

            $customerEmail = $data['customer']['email'] ?? ($fallbackContext['email'] ?? null);
            $processedPayments = [];

            // 2. Identify the payment structure from metadata, fallback context, or pre-initiated DB rows
            $type = $metadata['type'] ?? ($fallbackContext['type'] ?? 'student_enrollment');
            $studentsPayload = !empty($metadata['students']) && is_array($metadata['students'])
                ? $metadata['students']
                : (!empty($fallbackContext['students']) && is_array($fallbackContext['students']) ? $fallbackContext['students'] : []);

            if (($type === 'guardian_enrollment' || !empty($studentsPayload)) && !empty($studentsPayload)) {
                // Guardian paying for multiple wards
                foreach ($studentsPayload as $studentItem) {
                    $studentId = $studentItem['student_id'] ?? null;
                    if (!$studentId) {
                        Log::warning('Guardian payment entry has no student_id; skipping', [
                            'reference' => $reference,
                        ]);
                        continue;
                    }

                    $student = Student::find($studentId);
                    if (!$student) {
                        Log::warning('Guardian payment references an unknown student; skipping', [
                            'reference' => $reference,
                            'student_id' => $studentId,
                        ]);
                        continue;
                    }

                    foreach ($studentItem['courses'] ?? [] as $courseItem) {
                        $hydratedItem = $this->hydrateCourseItemFromInitiated($courseItem, (int) $student->id, $initiatedPayments);
                        $payment = $this->enrollStudentInCourse(
                            $student,
                            $hydratedItem,
                            $reference,
                            $channel,
                            $paidAt,
                            $data
                        );
                        if ($payment) {
                            $processedPayments[] = $payment;
                        }
                    }
                }
            } else {
                // Single student flow (or Paystack webhook where provider metadata was dropped)
                $studentId = $metadata['student_id'] ?? ($fallbackContext['student_id'] ?? null);
                $student = $studentId ? Student::find($studentId) : null;

                if (!$student && $customerEmail) {
                    $student = Student::where('email', $customerEmail)
                        ->orWhere('tel', explode('@', $customerEmail)[0])
                        ->first();
                }

                $coursesList = $metadata['courses'] ?? [];
                if (empty($coursesList) && !empty($metadata['course_id'])) {
                    $coursesList = [[
                        'course_id' => $metadata['course_id'],
                        'course_enrollment_id' => $metadata['course_enrollment_id'] ?? null,
                        'billing_cycle' => $metadata['billing_cycle'] ?? 'monthly',
                        'price' => $metadata['price'] ?? $amountPaid,
                        'subjects' => $metadata['subjects'] ?? [],
                        'is_renewal' => $metadata['is_renewal'] ?? ($type === 'course_renewal'),
                    ]];
                } elseif (empty($coursesList) && !empty($fallbackContext['courses'])) {
                    $coursesList = $fallbackContext['courses'];
                } elseif (empty($coursesList) && !empty($fallbackContext['course_id'])) {
                    $coursesList = [[
                        'course_id' => $fallbackContext['course_id'],
                        'course_enrollment_id' => $fallbackContext['course_enrollment_id'] ?? null,
                        'billing_cycle' => $fallbackContext['billing_cycle'] ?? 'monthly',
                        'price' => $fallbackContext['price'] ?? $amountPaid,
                        'subjects' => $fallbackContext['subjects'] ?? [],
                        'is_renewal' => $fallbackContext['is_renewal'] ?? ($type === 'course_renewal'),
                    ]];
                }

                if (empty($coursesList) && $initiatedPayments->isNotEmpty()) {
                    // Reconstruct directly from server-persisted Paystack initiation rows (covers both single & guardian batch webhooks)
                    foreach ($initiatedPayments as $initPay) {
                        $initStudent = Student::find($initPay->student_id);
                        if (!$initStudent) {
                            continue;
                        }
                        if (!$student) {
                            $student = $initStudent;
                        }
                        $initMeta = is_array($initPay->meta) ? ($initPay->meta['paystack_initiated'] ?? []) : [];
                        $initCourseId = $initPay->enrollment?->course_id ?? ($initMeta['course_id'] ?? 0);
                        $hydratedItem = $this->hydrateCourseItemFromInitiated([
                            'course_id' => $initCourseId,
                            'course_enrollment_id' => $initPay->course_enrollment_id,
                            'billing_cycle' => $initPay->billing_cycle ?: ($initMeta['billing_cycle'] ?? 'monthly'),
                            'price' => (float) ($initPay->amount ?: ($initMeta['price'] ?? $amountPaid)),
                            'exam_track' => $initMeta['exam_track'] ?? $initPay->enrollment?->exam_track,
                            'is_renewal' => (bool) ($initMeta['is_renewal'] ?? false),
                            'subjects' => $initPay->meta['selected_subjects'] ?? [],
                        ], (int) $initStudent->id, $initiatedPayments);

                        $payment = $this->enrollStudentInCourse(
                            $initStudent,
                            $hydratedItem,
                            $reference,
                            $channel,
                            $paidAt,
                            $data
                        );
                        if ($payment) {
                            $processedPayments[] = $payment;
                        }
                    }
                } else {
                    if (!$student) {
                        Log::warning('Could not resolve student for Paystack payment', [
                            'reference' => $reference,
                            'metadata' => $metadata,
                            'email' => $customerEmail,
                        ]);
                        throw new \RuntimeException("Student could not be resolved for payment reference {$reference}");
                    }

                    // If courses list is still empty (uninitiated Paystack bank transfer webhook with missing metadata),
                    // resolve the student's enrollments reliably so valid payments are never dropped.
                    if (empty($coursesList)) {
                        $pendingEnrollments = $student->courseEnrollments()->where('status', 'pending')->get();
                        if ($pendingEnrollments->isNotEmpty()) {
                            $coursesList = $pendingEnrollments->map(function ($pe) {
                                $subjects = $pe->subjects()->pluck('subject_id')->toArray();
                                return [
                                    'course_id' => $pe->course_id,
                                    'course_enrollment_id' => $pe->id,
                                    'billing_cycle' => $pe->billing_cycle ?: 'monthly',
                                    'price' => (float) $pe->cost,
                                    'subjects' => $subjects,
                                ];
                            })->toArray();
                        } else {
                            $allEnrollments = CoursesEnrollment::withTrashed()
                                ->where('student_id', $student->id)
                                ->get();

                            if ($allEnrollments->isNotEmpty()) {
                                $matchedEnrollment = $allEnrollments->first(function ($e) use ($amountPaid) {
                                    return $amountPaid > 0 && abs(((float) $e->cost) - $amountPaid) < 1.0;
                                }) ?? $allEnrollments->sortByDesc('updated_at')->first();

                                if ($matchedEnrollment) {
                                    $existingSubjects = $matchedEnrollment->subjects()->pluck('subject_id')->toArray();
                                    $coursesList = [[
                                        'course_id' => $matchedEnrollment->course_id,
                                        'course_enrollment_id' => $matchedEnrollment->id,
                                        'billing_cycle' => $matchedEnrollment->billing_cycle ?: 'monthly',
                                        'price' => $amountPaid > 0 ? $amountPaid : (float) ($matchedEnrollment->cost ?: 8000),
                                        'subjects' => $existingSubjects,
                                        'is_renewal' => true,
                                    ]];
                                    Log::info('Resolved course for Paystack renewal from student existing enrollment', [
                                        'reference' => $reference,
                                        'student_id' => $student->id,
                                        'course_id' => $matchedEnrollment->course_id,
                                        'amount_paid' => $amountPaid,
                                    ]);
                                }
                            }
                        }
                    }

                    foreach ($coursesList as $courseItem) {
                        $hydratedItem = $this->hydrateCourseItemFromInitiated($courseItem, (int) $student->id, $initiatedPayments);
                        $payment = $this->enrollStudentInCourse(
                            $student,
                            $hydratedItem,
                            $reference,
                            $channel,
                            $paidAt,
                            $data
                        );
                        if ($payment) {
                            $processedPayments[] = $payment;
                        }
                    }
                }
            }

            // 3. Process referral if present
            $referralCode = $metadata['referral_code']
                ?? ($fallbackContext['referral_code'] ?? ($initiatedPayments->first()?->meta['paystack_initiated']['referral_code'] ?? null));
            // Only on a genuinely new payment: a retried verification or webhook
            // replay must not credit the affiliate bonus twice.
            if ($referralCode && $amountPaid > 0 && !empty($processedPayments)) {
                $this->notifyAffiliateSystem($student ?? null, $referralCode, $amountPaid);
            }

            // A successful charge that records nothing is the worst outcome:
            // the caller reports success while the student stays unregistered.
            // Fail loudly so verify-paystack returns an error (and the Paystack
            // webhook returns 500 so Paystack retries) instead of silently
            // pretending the courses were activated.
            if (empty($processedPayments) && !$hadSuccessfulPayments) {
                Log::error('Paystack payment resolved no enrollments; nothing recorded', [
                    'reference' => $reference,
                    'type' => $type,
                    'email' => $customerEmail,
                    'metadata' => $metadata,
                ]);

                throw new \RuntimeException(
                    "No course or student could be processed for payment reference {$reference}."
                );
            }

            return [
                'already_processed' => $hadSuccessfulPayments && empty($processedPayments),
                'payments' => empty($processedPayments) && $hadSuccessfulPayments
                    ? $existingPayments->all()
                    : $processedPayments,
            ];
        });
    }

    /**
     * Helper to enroll student in a course, attach subjects, and record the payment row.
     */
    protected function enrollStudentInCourse(
        Student $student,
        array $courseItem,
        string $reference,
        string $channel,
        $paidAt,
        array $rawPaystackData
    ): ?Payment {
        $courseId = (int) ($courseItem['course_id'] ?? 0);
        if (!$courseId) {
            Log::warning('Paystack course entry has no course_id; skipping', [
                'reference' => $reference,
                'course_item' => $courseItem,
            ]);

            return null;
        }

        $course = Course::find($courseId);
        if (!$course) {
            Log::warning('Paystack payment references an unknown course; skipping', [
                'reference' => $reference,
                'course_id' => $courseId,
            ]);

            return null;
        }

        $billingCycle = $courseItem['billing_cycle'] ?? 'monthly';
        $months = match ($billingCycle) {
            'monthly' => 1,
            'quarterly' => 3,
            'semi_annual' => 6,
            'annual' => 12,
            default => 1,
        };

        // Price Calculation: Minimum base price derived from official Course model
        $standardPrice = (float) ($course->price * $months);
        $suppliedPrice = (float) ($courseItem['price'] ?? $standardPrice);

        // Security check: If supplied price is suspiciously low (< 100 NGN) and standard price > 1000, enforce official price
        if ($suppliedPrice < 100 && $standardPrice > 1000) {
            Log::warning('Supplied price below threshold. Enforcing official price.', [
                'supplied' => $suppliedPrice,
                'expected' => $standardPrice,
                'course_id' => $courseId
            ]);
            $suppliedPrice = $standardPrice;
        }

        // Find existing enrollment (by explicit ID first, else course+student, including soft-deleted)
        $enrollment = null;
        if (!empty($courseItem['course_enrollment_id'])) {
            $enrollment = CoursesEnrollment::withTrashed()
                ->where('id', (int) $courseItem['course_enrollment_id'])
                ->where('student_id', $student->id)
                ->where('course_id', $courseId)
                ->first();
        }
        if (!$enrollment) {
            $enrollment = CoursesEnrollment::withTrashed()
                ->where('course_id', $courseId)
                ->where('student_id', $student->id)
                ->first();
        }

        // If renewing an active course, extend seamlessly from existing end date; otherwise from now
        $isCurrentlyActive = $enrollment && $enrollment->status === 'active' && $enrollment->end_date && $enrollment->end_date->isFuture();
        $baseDate = $isCurrentlyActive ? $enrollment->end_date : now();
        $startDate = $isCurrentlyActive ? ($enrollment->start_date ?: now()) : now();
        $endDate = $baseDate->copy()->addMonths($months);
        $rawMetaExamTrack = data_get($rawPaystackData, 'metadata.exam_track');

        $existingPayment = null;

        if ($enrollment) {
            $existingPayment = Payment::where('gateway_reference', $reference)
                ->where('course_enrollment_id', $enrollment->id)
                ->first();

            if ($existingPayment && $existingPayment->status === 'successful') {
                Log::info('Payment already recorded for enrollment; skipping duplicate', [
                    'reference' => $reference,
                    'enrollment_id' => $enrollment->id,
                ]);

                return null;
            }

            if ($enrollment->trashed()) {
                $enrollment->restore();
            }
            $permanentCode = CoursesEnrollment::generatePermanentCode($enrollment->id);
            $examTrack = !empty($courseItem['exam_track'])
                ? strtoupper(trim($courseItem['exam_track']))
                : (!empty($rawMetaExamTrack)
                    ? strtoupper(trim((string) $rawMetaExamTrack))
                    : ($enrollment->exam_track ?: match ((int) $courseId) {
                        1 => 'JAMB',
                        2 => 'WAEC',
                        3 => 'NECO',
                        4 => 'GCE',
                        default => 'WAEC',
                    }));

            $enrollment->update([
                'enrollment_code' => $permanentCode,
                'exam_track' => $examTrack,
                'start_date' => $startDate,
                'end_date' => $endDate,
                'paid_at' => $paidAt,
                'expires_at' => null,
                'termination_reason' => null,
                'billing_cycle' => $billingCycle,
                'cost' => $suppliedPrice,
                'status' => 'active',
            ]);
        } else {
            $examTrack = !empty($courseItem['exam_track'])
                ? strtoupper(trim($courseItem['exam_track']))
                : (!empty($rawMetaExamTrack)
                    ? strtoupper(trim((string) $rawMetaExamTrack))
                    : match ((int) $courseId) {
                        1 => 'JAMB',
                        2 => 'WAEC',
                        3 => 'NECO',
                        4 => 'GCE',
                        default => 'WAEC',
                    });

            $enrollment = CoursesEnrollment::create([
                'course_id' => $courseId,
                'exam_track' => $examTrack,
                'student_id' => $student->id,
                'start_date' => $startDate,
                'end_date' => $endDate,
                'paid_at' => $paidAt,
                'expires_at' => null,
                'termination_reason' => null,
                'billing_cycle' => $billingCycle,
                'cost' => $suppliedPrice,
                'status' => 'active',
            ]);
            $enrollment->update([
                'enrollment_code' => CoursesEnrollment::generatePermanentCode($enrollment->id),
            ]);
        }

        // Attach/sync selected subjects safely without triggering dangerous >4 JAMB catalogue fallback
        $syncService = app(SubjectEnrollmentSyncService::class);
        $isRenewal = (bool) ($courseItem['is_renewal'] ?? $isCurrentlyActive);
        $rawSubjects = is_array($courseItem['subjects'] ?? null) ? $courseItem['subjects'] : [];
        $resolvedSubjectIds = !empty($rawSubjects) ? $syncService->resolveSubjectIds($rawSubjects) : [];
        $needsSubjectSelection = false;

        if (!empty($resolvedSubjectIds)) {
            if ($syncService->isJambCourse($course, $enrollment) && count($resolvedSubjectIds) > SubjectEnrollmentSyncService::JAMB_MAX_SUBJECTS) {
                Log::warning('Truncating oversized JAMB subject list in Paystack enrollment', [
                    'reference' => $reference,
                    'enrollment_id' => $enrollment->id,
                    'count' => count($resolvedSubjectIds),
                ]);
                $resolvedSubjectIds = array_slice($resolvedSubjectIds, 0, SubjectEnrollmentSyncService::JAMB_MAX_SUBJECTS);
            }
            $syncService->syncEnrollmentSubjects(
                $enrollment,
                $resolvedSubjectIds,
                pruneExtras: !$isCurrentlyActive && !$isRenewal
            );
        } else {
            $restoredCount = SubjectsEnrollment::withTrashed()
                ->where('course_enrollment_id', $enrollment->id)
                ->where('student_id', $student->id)
                ->restore();

            if ($restoredCount === 0 && !SubjectsEnrollment::where('course_enrollment_id', $enrollment->id)->exists()) {
                $previousSubjectIds = SubjectsEnrollment::where('student_id', $student->id)
                    ->whereHas('enrollment', fn ($q) => $q->where('course_id', $enrollment->course_id))
                    ->pluck('subject_id')
                    ->unique()
                    ->map(fn ($id) => (int) $id)
                    ->values()
                    ->all();

                if (!empty($previousSubjectIds)) {
                    $syncService->syncEnrollmentSubjects($enrollment, $previousSubjectIds, pruneExtras: false);
                    $resolvedSubjectIds = $previousSubjectIds;
                } else {
                    $queryCourseId = in_array((int) $enrollment->course_id, [2, 3, 4], true) ? 4 : $enrollment->course_id;
                    $defaultSubjects = Subject::whereHas('courses', function ($cq) use ($queryCourseId) {
                        $cq->where('courses.id', $queryCourseId);
                    })->where('status', 'active')->get();

                    if ($syncService->shouldSkipDefaultCatalogueFallback($course, $enrollment, $defaultSubjects)) {
                        $needsSubjectSelection = true;
                        Log::warning('Skipped default subject catalogue fallback for JAMB Paystack payment without subjects', [
                            'reference' => $reference,
                            'student_id' => $student->id,
                            'enrollment_id' => $enrollment->id,
                            'catalogue_count' => $defaultSubjects->count(),
                        ]);
                    } else {
                        $defaultIds = $defaultSubjects->pluck('id')->map(fn ($id) => (int) $id)->all();
                        $syncService->syncEnrollmentSubjects($enrollment, $defaultIds, pruneExtras: false);
                    }
                }
            }
        }

        $paymentMeta = [
            'paystack' => $rawPaystackData,
            'paystack_channel' => strtolower(trim($channel ?: 'card')),
            'processed_at' => now()->toIso8601String(),
        ];
        if (!empty($resolvedSubjectIds)) {
            $paymentMeta['selected_subjects'] = $resolvedSubjectIds;
        }
        if ($needsSubjectSelection) {
            $paymentMeta['needs_subject_selection'] = true;
        }

        $paymentPayload = [
            'amount' => $suppliedPrice,
            'payment_method' => $this->localPaymentMethod($channel),
            'billing_cycle' => $billingCycle,
            'gateway' => 'paystack',
            'status' => 'successful',
            'paid_at' => $paidAt,
            'meta' => $paymentMeta,
        ];

        if ($existingPayment) {
            $mergedMeta = array_merge($existingPayment->meta ?? [], $paymentMeta);
            if (!empty($resolvedSubjectIds)) {
                unset($mergedMeta['needs_subject_selection']);
            }
            $existingPayment->update(array_merge($paymentPayload, [
                'meta' => $mergedMeta,
            ]));
            $payment = $existingPayment->fresh();
        } else {
            $payment = Payment::create(array_merge($paymentPayload, [
                'student_id' => $student->id,
                'course_enrollment_id' => $enrollment->id,
                'gateway_reference' => $reference,
            ]));
        }

        // The enrollment is now settled by Paystack. Close any open bank-transfer
        // attempt for the same enrollment so an admin cannot later approve both
        // and so the student's "I have paid" claim leaves the review queue.
        $this->supersedeOpenBankTransfers($enrollment, $reference);

        // Evaluate achievements
        try {
            app(ExamPreparationAchievementService::class)->evaluatePayment($payment);
        } catch (\Throwable $e) {
            Log::warning('Achievement evaluation failed', ['error' => $e->getMessage()]);
        }

        // Send automated payment receipt and in-app notification
        try {
            $student->loadMissing('guardians');
            if (filter_var(trim((string) $student->email), FILTER_VALIDATE_EMAIL)) {
                $student->notify(new \App\Notifications\PaymentReceiptNotification($payment));
            }
            if ($student->guardians && $student->guardians->isNotEmpty()) {
                foreach ($student->guardians as $guardian) {
                    if (filter_var(trim((string) $guardian->email), FILTER_VALIDATE_EMAIL)) {
                        $guardian->notify(new \App\Notifications\PaymentReceiptNotification($payment));
                    }
                }
            }
            StudentNotificationService::notify($student, 'payment_successful', [
                'reference' => $reference,
                'amount' => $payment->amount,
                'course' => $course->title,
            ]);
        } catch (\Throwable $notifEx) {
            Log::warning('Paystack payment receipt notification failed', [
                'reference' => $reference,
                'student_id' => $student->id,
                'error' => $notifEx->getMessage(),
            ]);
        }

        return $payment;
    }

    /**
     * Hydrate course item fields and authoritative selected_subjects from pre-initiated Payment rows.
     */
    private function hydrateCourseItemFromInitiated(
        array $courseItem,
        int $studentId,
        Collection $initiatedPayments
    ): array {
        if ($initiatedPayments->isEmpty()) {
            return $courseItem;
        }

        $courseId = (int) ($courseItem['course_id'] ?? 0);
        $enrollmentId = (int) ($courseItem['course_enrollment_id'] ?? 0);

        $match = $initiatedPayments->first(function (Payment $p) use ($studentId, $courseId, $enrollmentId) {
            if ((int) $p->student_id !== $studentId) {
                return false;
            }
            if ($enrollmentId > 0 && (int) $p->course_enrollment_id === $enrollmentId) {
                return true;
            }
            $initCourseId = (int) ($p->enrollment?->course_id ?? data_get($p->meta ?? [], 'paystack_initiated.course_id', 0));
            return $courseId > 0 && $initCourseId === $courseId;
        });

        if (!$match) {
            return $courseItem;
        }

        $meta = is_array($match->meta) ? $match->meta : [];
        $initMeta = is_array($meta['paystack_initiated'] ?? null) ? $meta['paystack_initiated'] : [];
        $savedSubjects = $meta['selected_subjects'] ?? null;

        if (empty($courseItem['course_enrollment_id'])) {
            $courseItem['course_enrollment_id'] = $match->course_enrollment_id;
        }
        if (empty($courseItem['billing_cycle'])) {
            $courseItem['billing_cycle'] = $match->billing_cycle ?: ($initMeta['billing_cycle'] ?? 'monthly');
        }
        if (empty($courseItem['exam_track']) && !empty($initMeta['exam_track'])) {
            $courseItem['exam_track'] = $initMeta['exam_track'];
        }
        if (!isset($courseItem['price']) && (float) $match->amount > 0) {
            $courseItem['price'] = (float) $match->amount;
        }
        if (!isset($courseItem['is_renewal']) && array_key_exists('is_renewal', $initMeta)) {
            $courseItem['is_renewal'] = (bool) $initMeta['is_renewal'];
        }
        if (is_array($savedSubjects) && !empty($savedSubjects)) {
            $courseItem['subjects'] = $savedSubjects;
        }

        return $courseItem;
    }

    /** Keep provider channel names out of the existing payment_method enum. */
    private function localPaymentMethod(string $channel): string
    {
        return match (strtolower(trim($channel))) {
            '', 'card' => 'card',
            'bank', 'bank_transfer', 'eft' => 'bank_transfer',
            'ussd' => 'ussd',
            'wallet', 'opay', 'mobile_money', 'qr', 'apple_pay' => 'wallet',
            default => throw new \DomainException('Unsupported Paystack payment channel.'),
        };
    }

    /**
     * Close open direct-bank-transfer rows once the enrollment is paid by
     * another method, recording why so the trail is auditable (the money may
     * still have reached the bank account and need a refund).
     */
    protected function supersedeOpenBankTransfers(CoursesEnrollment $enrollment, string $reference): void
    {
        $openTransfers = Payment::where('course_enrollment_id', $enrollment->id)
            ->where('payment_method', 'bank_transfer')
            ->where('gateway', 'bank')
            ->whereIn('status', ['pending', 'failed'])
            ->get();

        foreach ($openTransfers as $transfer) {
            $meta = $transfer->meta ?? [];

            $transfer->update([
                'status' => 'cancelled',
                'meta' => array_merge($meta, [
                    'bank_transfer' => array_merge($meta['bank_transfer'] ?? [], [
                        'review' => [
                            'action' => 'superseded',
                            'by' => 'paystack',
                            'reason' => "Enrollment settled by payment {$reference}.",
                            'at' => now()->toIso8601String(),
                        ],
                    ]),
                ]),
            ]);

            Log::info('Closed superseded bank transfer after Paystack settlement', [
                'bank_reference' => $transfer->gateway_reference,
                'paystack_reference' => $reference,
                'enrollment_id' => $enrollment->id,
                'was_claimed' => !empty(($meta['bank_transfer'] ?? [])['claimed_paid_at']),
            ]);
        }
    }

    /**
     * Submit referral earnings to affiliate system if applicable.
     */
    protected function notifyAffiliateSystem(?Student $student, string $referralCode, float $totalAmount): void
    {
        try {
            $affiliateUrl = config('services.affiliate.url', env('AFFILIATE_API_URL', 'http://tutorialcenter-affiliate.test'));
            $name = $student ? trim($student->firstname . ' ' . $student->surname) : 'Student';
            $contact = $student ? ($student->tel ?: $student->email) : '';
            $earning = $totalAmount * 0.05;

            Http::timeout(10)->post("{$affiliateUrl}/api/referrals/register", [
                'name' => $name,
                'contact' => $contact,
                'referral_code' => $referralCode,
                'amount' => $earning,
            ]);
        } catch (\Throwable $e) {
            Log::warning('Affiliate notification failed', ['error' => $e->getMessage()]);
        }
    }
}
