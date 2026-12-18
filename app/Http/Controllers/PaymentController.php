<?php

namespace App\Http\Controllers;

use App\Models\Course;
use App\Models\CoursesEnrollment;
use App\Models\Payment;
use App\Models\Staff;
use App\Models\Student;
use App\Models\Subject;
use App\Models\SubjectsEnrollment;
use App\Services\AdminNotificationService;
use App\Services\BankTransferNotificationService;
use App\Services\ExamPreparationAchievementService;
use App\Services\PaystackService;
use App\Services\StudentNotificationService;
use App\Services\SubjectEnrollmentSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class PaymentController extends Controller
{
    // Public: Store a new payment
    public function store(Request $request)
    {
        // Validation must run outside the try/catch so a ValidationException
        // still produces a 422 (not a masked 500) for the client.
        $validated = $request->validate([
            'student_id' => 'required|exists:students,id',
            'course_enrollment_id' => 'required|exists:courses_enrollments,id',
            'amount' => 'required|numeric|min:0',
            'payment_method' => 'required|in:card,bank_transfer,ussd,wallet,manual,pos,free_grant',
            'billing_cycle' => 'required|in:monthly,quarterly,semi_annual,annual',
            'gateway' => 'nullable|string',
            'status' => 'required|in:pending,successful,failed,cancelled,refunded',
            // A single gateway reference can legitimately cover several enrollments
            // (one payment, many courses), so uniqueness is per enrollment.
            'gateway_reference' => [
                'nullable',
                'string',
                Rule::unique('payments', 'gateway_reference')
                    ->where(fn ($query) => $query->where('course_enrollment_id', $request->input('course_enrollment_id'))),
            ],
            'meta' => 'nullable|array',
            'paid_at' => 'nullable|date',
        ]);

        // This route is public because registration pays before login, so a
        // client must never be able to settle its own payment: marking a row
        // "successful" activates the enrollment for free. Only an authenticated
        // admin may record a settlement or refund; everyone else may only create
        // or update a non-settling row.
        if (in_array($validated['status'], ['successful', 'refunded'], true)) {
            $actor = auth('sanctum')->user();
            $isAdmin = $actor instanceof Staff && strtolower((string) $actor->role) === 'admin';

            if (!$isAdmin) {
                Log::warning('Blocked unprivileged attempt to set a settling payment status', [
                    'status' => $validated['status'],
                    'student_id' => $validated['student_id'],
                    'course_enrollment_id' => $validated['course_enrollment_id'],
                    'actor_id' => $actor?->id,
                    'actor_type' => $actor ? get_class($actor) : null,
                    'ip' => $request->ip(),
                ]);

                return response()->json([
                    'message' => 'Only an administrator can record a settled or refunded payment.',
                ], 403);
            }
        }

        $enrollment = CoursesEnrollment::withTrashed()->find($validated['course_enrollment_id']);

        if ((int) $enrollment->student_id !== (int) $validated['student_id']) {
            return response()->json([
                'message' => 'The payment does not belong to the enrollment student.',
            ], 422);
        }

        // One row per (reference, enrollment). Re-posting an already-confirmed
        // payment is a no-op; a pending/failed row is upgraded in place below.
        $existing = !empty($validated['gateway_reference'])
            ? Payment::where('gateway_reference', $validated['gateway_reference'])
                ->where('course_enrollment_id', $enrollment->id)
                ->first()
            : null;

        if ($existing && $existing->status === 'successful') {
            return response()->json([
                'message' => 'Payment already recorded for this enrollment.',
                'payment' => $existing,
                'new_achievements' => [],
            ], 200);
        }

        try {
            $payment = DB::transaction(function () use ($validated, $enrollment, $existing) {
                if ($existing) {
                    $existing->update(array_merge($validated, [
                        'meta' => array_merge(
                            $existing->meta ?? [],
                            (array) ($validated['meta'] ?? [])
                        ),
                    ]));
                    $payment = $existing->fresh();
                } else {
                    $payment = Payment::create($validated);
                }

                // Only a confirmed payment may activate the enrollment. A pending
                // or failed row must never unlock course access.
                if ($payment->status === 'successful') {
                    $cycle = $locked->billing_cycle ?: $enrollment->billing_cycle ?: 'monthly';
                $months = match ($cycle) {
                    'quarterly' => 3,
                    'semi_annual' => 6,
                    'annual' => 12,
                    default => 1,
                };
                // If renewing an active course, extend seamlessly from existing end date; otherwise from now
                $isCurrentlyActive = $enrollment && $enrollment->status === 'active' && $enrollment->end_date && \Carbon\Carbon::parse($enrollment->end_date)->isFuture();
                $baseDate = $isCurrentlyActive ? \Carbon\Carbon::parse($enrollment->end_date) : now();
                $startDate = $isCurrentlyActive ? ($enrollment->start_date ?: now()) : now();
                $endDate = $baseDate->copy()->addMonths($months);

                if ($enrollment->trashed()) {
                    $enrollment->restore();
                }

                $permanentCode = \App\Models\CoursesEnrollment::generatePermanentCode($enrollment->id);
                $enrollment->update([
                    'enrollment_code' => $permanentCode,
                    'status' => 'active',
                    'start_date' => $startDate,
                    'end_date' => $endDate,
                    'billing_cycle' => $cycle,
                    'paid_at' => $paidAt,
                    'expires_at' => null,
                    'termination_reason' => null,
                ]);
                }

                return $payment;
            });

            $newAchievements = $payment->status === 'successful'
                ? app(ExamPreparationAchievementService::class)->evaluatePayment($payment)
                : [];

            return response()->json([
                'message' => 'Payment created successfully.',
                'payment' => $payment,
                'new_achievements' => collect($newAchievements)
                    ->map(function ($award) {
                        $award->loadMissing('achievement');

                        return [
                            'id' => $award->id,
                            'code' => $award->achievement?->code,
                            'name' => $award->achievement?->name,
                            'category' => $award->achievement?->category,
                            'type' => $award->achievement?->type,
                            'tier' => $award->tier,
                            'awarded_at' => $award->awarded_at,
                        ];
                    })->values()->all(),
            ], 201);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Failed to create payment.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    // Student: View my payments
    public function myPayments(Request $request)
    {
        try {
            $studentId = $request->user()->id;
            $payments = Payment::with(['enrollment' => function ($query) {
                $query->withTrashed()->with('course');
            }])
            ->where('student_id', $studentId)
            ->where(function ($q) {
                // Only return payments that are:
                // 1) Successful payments
                // 2) Settled/failed/refunded Paystack payments (exclude uncompleted pending checkouts)
                // 3) Non-bank/non-paystack manual rows
                // 4) Pending bank transfers ONLY if the student actually claimed payment
                $q->where('status', 'successful')
                  ->orWhere(function ($ps) {
                      $ps->where('gateway', 'paystack')
                         ->where('status', '!=', 'pending');
                  })
                  ->orWhere(function ($other) {
                      $other->whereNotIn('gateway', ['bank', 'paystack']);
                  })
                  ->orWhere(function ($bank) {
                      $bank->where('gateway', 'bank')
                           ->whereNotNull('meta->bank_transfer->claimed_paid_at');
                  });
            })
            ->latest()
            ->get();
            $paymentsData = $payments->map(function ($payment) {
                return [
                    ...$payment->toArray(),
                    'course_title' => optional($payment->enrollment?->course)->title ?? null,
                ];
            });
            return response()->json([
                'payments' => $paymentsData,
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Failed to retrieve payments.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    // Admin: View all payments with filters, search, dynamic pagination, and global summary metrics
    public function index(Request $request)
    {
        try {
            $query = Payment::with(['student.guardian', 'enrollment.course']);

            // 1. Search Query across Reference, Student Name, Email, Phone, Course Title
            if ($request->filled('search')) {
                $search = trim($request->search);
                $query->where(function ($q) use ($search) {
                    $q->where('gateway_reference', 'like', "%{$search}%");
                    if (ctype_digit($search)) {
                        $q->orWhere('id', (int) $search);
                    }
                    $q->orWhereHas('student', function ($sq) use ($search) {
                        $sq->where('firstname', 'like', "%{$search}%")
                            ->orWhere('surname', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%")
                            ->orWhere('tel', 'like', "%{$search}%");
                    })->orWhereHas('enrollment.course', function ($cq) use ($search) {
                        $cq->where('title', 'like', "%{$search}%");
                    });
                });
            }

            if ($request->filled('student_id')) {
                $query->where('student_id', $request->student_id);
            }

            if ($request->filled('course_id')) {
                $query->whereHas('enrollment', function ($q) use ($request) {
                    $q->where('course_id', $request->course_id);
                });
            }

            // 2. Status Filter
            if ($request->filled('status') && $request->status !== 'all') {
                $status = strtolower(trim($request->status));
                if ($status === 'failed') {
                    $query->whereIn('status', ['failed', 'cancelled', 'refunded']);
                } elseif ($status === 'free') {
                    $query->where('amount', '<=', 0);
                } else {
                    $query->where('status', $status);
                }
            }

            if ($request->filled('payment_method')) {
                $query->where('payment_method', $request->payment_method);
            }

            // 3. Timeframe / Date Filters (against effective activity/payment date)
            if ($request->filled('timeframe') && $request->timeframe !== 'all') {
                $tf = strtolower(trim($request->timeframe));
                if ($tf === 'today') {
                    $query->whereRaw('DATE(COALESCE(paid_at, created_at)) = ?', [\Carbon\Carbon::today()->toDateString()]);
                } elseif ($tf === 'week') {
                    $query->whereRaw('COALESCE(paid_at, created_at) >= ?', [\Carbon\Carbon::now()->subDays(7)->toDateTimeString()]);
                } elseif ($tf === 'month') {
                    $query->whereRaw('COALESCE(paid_at, created_at) >= ?', [\Carbon\Carbon::now()->subDays(30)->toDateTimeString()]);
                }
            }

            if ($request->filled('from_date')) {
                $query->whereRaw('DATE(COALESCE(paid_at, created_at)) >= ?', [$request->from_date]);
            }

            if ($request->filled('to_date')) {
                $query->whereRaw('DATE(COALESCE(paid_at, created_at)) <= ?', [$request->to_date]);
            }

            // 4. Global & Filtered Financial Summaries across the entire database
            // Strictly include any successful transaction with amount > 0 as official revenue
            $payingPaymentsBase = Payment::where('status', 'successful')
                ->where('amount', '>', 0);

            $lifetimeRevenue = (float) $payingPaymentsBase->sum('amount');
            $lifetimeTotal = Payment::count();
            $lifetimeSuccessful = Payment::where('status', 'successful')->count();
            $lifetimePending = Payment::where('status', 'pending')->count();
            $lifetimeFailed = Payment::whereIn('status', ['failed', 'cancelled', 'refunded'])->count();
            $lifetimeFreeGrants = Payment::where('status', 'successful')
                ->where('amount', '<=', 0)
                ->count();

            $filteredQuery = clone $query;
            $filteredRevenue = (float) (clone $filteredQuery)->where('status', 'successful')
                ->where('amount', '>', 0)
                ->sum('amount');
            $filteredTotal = (clone $filteredQuery)->count();

            $summary = [
                'total_revenue' => $lifetimeRevenue,
                'total_transactions' => $lifetimeTotal,
                'total_successful' => $lifetimeSuccessful,
                'total_paying' => $lifetimeSuccessful - $lifetimeFreeGrants,
                'total_pending' => $lifetimePending,
                'total_failed' => $lifetimeFailed,
                'total_free_grants' => $lifetimeFreeGrants,
                'filtered_revenue' => $filteredRevenue,
                'filtered_total' => $filteredTotal,
            ];

            // 5. Pagination vs Full List
            $wantsAll = $request->boolean('all') ||
                $request->input('all') === 'true' ||
                $request->input('paginate') === 'false' ||
                $request->input('per_page') === 'all';

            $query->orderByRaw('COALESCE(paid_at, created_at) DESC')->orderByDesc('id');

            if ($wantsAll) {
                $paymentsList = $query->get();
                return response()->json([
                    'payments' => $paymentsList,
                    'data' => $paymentsList,
                    'summary' => $summary,
                ], 200);
            }

            $perPage = min(max((int) $request->input('per_page', 20), 1), 500);
            $payments = $query->paginate($perPage);

            return response()->json([
                'payments' => $payments,
                'summary' => $summary,
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Failed to retrieve payments.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    // Admin: Find payments and enrollments that may need registration recovery or completion
    public function searchRegistrationRecovery(Request $request)
    {
        $validated = $request->validate([
            'search' => 'nullable|string|max:255',
        ]);

        $search = !empty($validated['search']) ? trim($validated['search']) : null;

        $paymentsQuery = Payment::with(['student', 'enrollment.course', 'enrollment.subjects.subject']);

        if ($search) {
            // Admin is searching explicitly for a reference, payment ID, or student
            $paymentsQuery->where(function ($query) use ($search) {
                $query->where('gateway_reference', 'like', "%{$search}%");

                if (ctype_digit($search)) {
                    $query->orWhere('id', (int) $search);
                }

                $query->orWhereHas('student', function ($studentQuery) use ($search) {
                    $studentQuery->where('email', 'like', "%{$search}%")
                        ->orWhere('tel', 'like', "%{$search}%")
                        ->orWhere('firstname', 'like', "%{$search}%")
                        ->orWhere('surname', 'like', "%{$search}%");

                    if (ctype_digit($search)) {
                        $studentQuery->orWhere('id', (int) $search);
                    }
                });
            });
        } else {
            // Default view: fetch actionable payments needing triage
            // 1. Pending status (excluding cancelled)
            // 2. Failed online gateway payments (e.g. dropped Paystack attempts), but NOT bank transfers rejected by staff
            // 3. Orphaned payment (no course enrollment)
            // 4. Payment where enrollment has no course or no subjects
            $paymentsQuery->where(function ($query) {
                $query->where('status', 'pending')
                    ->orWhere(function ($q) {
                        $q->where('status', 'failed')
                            ->where('payment_method', '!=', 'bank_transfer');
                    })
                    ->orWhereNull('course_enrollment_id')
                    ->orWhereDoesntHave('enrollment')
                    ->orWhereHas('enrollment', function ($q) {
                        $q->whereNull('course_id')
                            ->orWhereDoesntHave('subjects');
                    });
            });
        }

        $payments = $paymentsQuery->whereNotIn('status', ['cancelled', 'refunded'])
            ->latest()
            ->limit(50)
            ->get()
            ->filter(function ($payment) {
                if ($payment->payment_method === 'bank_transfer') {
                    if (in_array($payment->status, ['failed', 'cancelled', 'refunded'], true)) {
                        return false;
                    }
                    $reviewAction = $payment->meta['bank_transfer']['review']['action'] ?? $payment->meta['review']['action'] ?? null;
                    if (in_array($reviewAction, ['rejected', 'superseded'], true)) {
                        return false;
                    }
                    // Exclude abandoned bank transfers where student never clicked "I have paid"
                    $claimedAt = $payment->meta['bank_transfer']['claimed_paid_at'] ?? null;
                    if (empty($claimedAt) && $payment->status !== 'successful') {
                        return false;
                    }
                }
                return true;
            })
            ->values();

        $paymentStudentIds = $payments->pluck('student_id')->filter()->unique()->values()->all();

        // Also fetch students who signed up but have incomplete registration
        // (no active course enrollment, or active enrollment with 0 subjects)
        $incompleteQuery = Student::with(['courseEnrollments.course', 'courseEnrollments.subjects.subject'])
            ->whereNotIn('id', $paymentStudentIds)
            ->where(function ($query) {
                $query->whereDoesntHave('courseEnrollments', function ($q) {
                    $q->where('status', 'active');
                })
                ->orWhereHas('courseEnrollments', function ($q) {
                    $q->where('status', 'active')
                        ->whereDoesntHave('subjects');
                });
            });

        if ($search) {
            $incompleteQuery->where(function ($query) use ($search) {
                $query->where('email', 'like', "%{$search}%")
                    ->orWhere('tel', 'like', "%{$search}%")
                    ->orWhere('firstname', 'like', "%{$search}%")
                    ->orWhere('surname', 'like', "%{$search}%");

                if (ctype_digit($search)) {
                    $query->orWhere('id', (int) $search);
                }
            });
        }

        $incompleteStudents = $incompleteQuery->latest()->limit(50)->get();

        return response()->json([
            'message' => ($payments->isEmpty() && $incompleteStudents->isEmpty())
                ? 'No actionable payment or incomplete registration was found.'
                : 'Actionable recovery and incomplete registration records retrieved successfully.',
            'payments' => $payments,
            'incomplete_students' => $incompleteStudents,
        ]);
    }

    // Admin: Complete an enrollment after independently confirming a recorded payment
    public function completeRegistrationRecovery(Request $request, Payment $payment)
    {
        $validated = $request->validate([
            'gateway_reference' => 'required|string|max:255',
            'reason' => 'required|string|min:5|max:1000',
            'paid_at' => 'nullable|date',
            'access_start' => 'nullable|string|in:today,payment_date',
        ]);

        try {
            $result = DB::transaction(function () use ($request, $payment, $validated) {
                $lockedPayment = Payment::query()
                    ->with(['enrollment.course', 'student'])
                    ->lockForUpdate()
                    ->findOrFail($payment->id);

                if (is_null($lockedPayment->gateway_reference)) {
                    abort(422, 'This payment has no gateway reference to confirm.');
                }

                if (!hash_equals($lockedPayment->gateway_reference, $validated['gateway_reference'])) {
                    abort(422, 'The supplied gateway reference does not match this payment.');
                }

                if (in_array($lockedPayment->status, ['cancelled', 'refunded'], true)) {
                    abort(422, "A {$lockedPayment->status} payment cannot be used for registration recovery.");
                }

                if ($lockedPayment->status === 'failed' && $lockedPayment->payment_method === 'bank_transfer') {
                    abort(422, 'A rejected bank transfer cannot be recovered.');
                }

                $enrollment = CoursesEnrollment::query()
                    ->lockForUpdate()
                    ->findOrFail($lockedPayment->course_enrollment_id);

                if ((int) $lockedPayment->student_id !== (int) $enrollment->student_id) {
                    abort(422, 'The payment does not belong to the enrollment student.');
                }

                if (abs((float) $lockedPayment->amount - (float) $enrollment->cost) > 0.01) {
                    abort(422, 'The payment amount does not match the enrollment cost.');
                }

                $alreadyCompleted = $lockedPayment->status === 'successful'
                    && $enrollment->status === 'active';

                if (!$alreadyCompleted) {
                    // Distinguish when the student made payment vs when staff verified/saw it
                    $actualPaidAt = !empty($validated['paid_at'])
                        ? \Carbon\Carbon::parse($validated['paid_at'])
                        : ($lockedPayment->paid_at
                            ? \Carbon\Carbon::parse($lockedPayment->paid_at)
                            : (!empty($lockedPayment->meta['bank_transfer']['claimed_paid_at'])
                                ? \Carbon\Carbon::parse($lockedPayment->meta['bank_transfer']['claimed_paid_at'])
                                : ($lockedPayment->created_at ? \Carbon\Carbon::parse($lockedPayment->created_at) : now())));

                    $verifiedAt = now();

                    $lockedPayment->update([
                        'status' => 'successful',
                        'paid_at' => $actualPaidAt,
                        'meta' => array_merge($lockedPayment->meta ?? [], [
                            'registration_recovery' => [
                                'completed_by_staff_id' => $request->user()->id,
                                'reason' => $validated['reason'],
                                'actual_paid_at' => $actualPaidAt->toIso8601String(),
                                'completed_at' => $verifiedAt->toIso8601String(),
                                'confirmation_type' => 'admin_confirmed',
                            ],
                        ]),
                    ]);

                    $cycle = $lockedPayment->billing_cycle ?: $enrollment->billing_cycle ?: 'monthly';
                    $months = match ($cycle) {
                        'quarterly' => 3,
                        'semi_annual' => 6,
                        'annual' => 12,
                        default => 1,
                    };

                    $startFromPayment = ($validated['access_start'] ?? 'today') === 'payment_date';
                    $startDate = $startFromPayment ? $actualPaidAt : now();
                    $endDate = $startDate->copy()->addMonths($months);

                    $permanentCode = \App\Models\CoursesEnrollment::generatePermanentCode($enrollment->id);
                    $enrollment->update([
                        'enrollment_code' => $permanentCode,
                        'status' => 'active',
                        'start_date' => $startDate,
                        'end_date' => $endDate,
                        'billing_cycle' => $cycle,
                        'paid_at' => $actualPaidAt,
                        'expires_at' => null,
                        'termination_reason' => null,
                    ]);

                    // Also restore/activate SubjectsEnrollment rows if soft-deleted
                    \App\Models\SubjectsEnrollment::withTrashed()
                        ->where('course_enrollment_id', $enrollment->id)
                        ->where('student_id', $enrollment->student_id)
                        ->restore();
                }

                return [
                    'already_completed' => $alreadyCompleted,
                    'payment' => $lockedPayment->fresh(['student', 'enrollment.course']),
                ];
            });

            return response()->json([
                'message' => $result['already_completed']
                    ? 'This registration was already completed.'
                    : 'Registration recovery completed successfully.',
                'payment' => $result['payment'],
            ]);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            return response()->json(['message' => $e->getMessage()], $e->getStatusCode());
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'message' => 'Registration recovery failed.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Public / Authenticated: Verify Paystack payment atomically and activate courses.
     */
    /**
     * Persist expected student/course/subject selections in the DB before opening Paystack checkout
     * so webhook/verify never loses selected subjects if gateway metadata is stripped or dropped.
     */
    public function initiatePaystackPayment(Request $request)
    {
        $validated = $request->validate([
            'type' => 'nullable|string|max:50',
            'reference' => 'nullable|string|max:120',
            'student_id' => 'nullable|integer|exists:students,id',
            'course_id' => 'nullable|integer|exists:courses,id',
            'course_enrollment_id' => 'nullable|integer|exists:courses_enrollments,id',
            'billing_cycle' => 'nullable|string|in:monthly,quarterly,semi_annual,annual',
            'exam_track' => 'nullable|string|max:50',
            'price' => 'nullable|numeric|min:0',
            'is_renewal' => 'nullable|boolean',
            'referral_code' => 'nullable|string|max:100',
            'guardian_id' => 'nullable|integer',
            'subjects' => 'nullable|array',
            'subjects.*' => 'nullable',
            'courses' => 'nullable|array|min:1',
            'courses.*.course_id' => 'required_with:courses|integer|exists:courses,id',
            'courses.*.course_enrollment_id' => 'nullable|integer|exists:courses_enrollments,id',
            'courses.*.billing_cycle' => 'nullable|string|in:monthly,quarterly,semi_annual,annual',
            'courses.*.exam_track' => 'nullable|string|max:50',
            'courses.*.price' => 'nullable|numeric|min:0',
            'courses.*.is_renewal' => 'nullable|boolean',
            'courses.*.subjects' => 'nullable|array',
            'students' => 'nullable|array|min:1',
            'students.*.student_id' => 'required_with:students|integer|exists:students,id',
            'students.*.courses' => 'required_with:students|array|min:1',
            'students.*.courses.*.course_id' => 'required_with:students|integer|exists:courses,id',
            'students.*.courses.*.course_enrollment_id' => 'nullable|integer|exists:courses_enrollments,id',
            'students.*.courses.*.billing_cycle' => 'nullable|string|in:monthly,quarterly,semi_annual,annual',
            'students.*.courses.*.exam_track' => 'nullable|string|max:50',
            'students.*.courses.*.price' => 'nullable|numeric|min:0',
            'students.*.courses.*.is_renewal' => 'nullable|boolean',
            'students.*.courses.*.subjects' => 'nullable|array',
        ]);

        $type = $validated['type'] ?? (!empty($validated['students']) ? 'guardian_enrollment' : 'student_enrollment');
        $entries = [];

        if (!empty($validated['students'])) {
            foreach ($validated['students'] as $studentEntry) {
                foreach ($studentEntry['courses'] as $courseEntry) {
                    $entries[] = array_merge($courseEntry, ['student_id' => (int) $studentEntry['student_id']]);
                }
            }
        } elseif (!empty($validated['courses']) && !empty($validated['student_id'])) {
            foreach ($validated['courses'] as $courseEntry) {
                $entries[] = array_merge($courseEntry, ['student_id' => (int) $validated['student_id']]);
            }
        } elseif (!empty($validated['student_id']) && !empty($validated['course_id'])) {
            $entries[] = [
                'student_id' => (int) $validated['student_id'],
                'course_id' => (int) $validated['course_id'],
                'course_enrollment_id' => $validated['course_enrollment_id'] ?? null,
                'billing_cycle' => $validated['billing_cycle'] ?? 'monthly',
                'exam_track' => $validated['exam_track'] ?? null,
                'price' => $validated['price'] ?? null,
                'is_renewal' => $validated['is_renewal'] ?? false,
                'subjects' => $validated['subjects'] ?? [],
            ];
        }

        if (empty($entries)) {
            return response()->json([
                'success' => false,
                'message' => 'No course or student payload provided for Paystack initiation.',
            ], 422);
        }

        $reference = trim((string) ($validated['reference'] ?? ''));
        if ($reference === '') {
            $reference = 'PS-' . strtoupper(Str::random(14));
        }

        if (Payment::where('gateway_reference', $reference)->where('status', 'successful')->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'This payment reference has already been settled.',
            ], 409);
        }

        $guardianId = $validated['guardian_id'] ?? null;
        if (!$guardianId && auth('sanctum')->check() && auth('sanctum')->user() instanceof \App\Models\Guardian) {
            $guardianId = auth('sanctum')->user()->id;
        }

        $syncService = app(SubjectEnrollmentSyncService::class);

        try {
            $result = DB::transaction(function () use ($entries, $type, $reference, $validated, $guardianId, $syncService) {
                $createdPayments = [];
                $subjectsByEnrollment = [];

                foreach ($entries as $entry) {
                    $student = Student::findOrFail((int) $entry['student_id']);
                    $course = Course::findOrFail((int) $entry['course_id']);
                    $billingCycle = $entry['billing_cycle'] ?? 'monthly';
                    $months = match ($billingCycle) {
                        'quarterly' => 3,
                        'semi_annual' => 6,
                        'annual' => 12,
                        default => 1,
                    };

                    $enrollment = null;
                    if (!empty($entry['course_enrollment_id'])) {
                        $enrollment = CoursesEnrollment::withTrashed()->findOrFail((int) $entry['course_enrollment_id']);
                        if ((int) $enrollment->student_id !== (int) $student->id || (int) $enrollment->course_id !== (int) $course->id) {
                            abort(422, 'The enrollment does not match the student or course.');
                        }
                    } else {
                        $enrollment = CoursesEnrollment::withTrashed()
                            ->where('course_id', $course->id)
                            ->where('student_id', $student->id)
                            ->first();
                    }

                    $isCurrentlyActive = $enrollment && !$enrollment->trashed()
                        && $enrollment->status === 'active'
                        && $enrollment->end_date
                        && \Carbon\Carbon::parse($enrollment->end_date)->isFuture();
                    $isRenewal = (bool) ($entry['is_renewal'] ?? ($type === 'course_renewal' || $isCurrentlyActive));

                    $calcPrice = (float) ($course->price * $months);
                    if ($months > 1) {
                        $calcPrice *= 0.95;
                    }
                    $price = ($enrollment && (float) $enrollment->cost > 0 && $enrollment->billing_cycle === $billingCycle)
                        ? (float) $enrollment->cost
                        : ($calcPrice > 0 ? $calcPrice : (float) ($entry['price'] ?? 0));

                    $examTrack = !empty($entry['exam_track'])
                        ? strtoupper(trim($entry['exam_track']))
                        : ($enrollment?->exam_track ?: match ((int) $course->id) {
                            1 => 'JAMB',
                            2 => 'WAEC',
                            3 => 'NECO',
                            4 => 'GCE',
                            default => 'WAEC',
                        });

                    if (!$enrollment) {
                        $enrollment = CoursesEnrollment::create([
                            'course_id' => $course->id,
                            'exam_track' => $examTrack,
                            'student_id' => $student->id,
                            'enrollment_code' => CoursesEnrollment::generateTemporaryCode(),
                            'status' => 'pending',
                            'billing_cycle' => $billingCycle,
                            'cost' => $price,
                            'start_date' => now(),
                            'end_date' => now()->addMonths($months),
                            'expires_at' => now()->addHours(48),
                        ]);
                    } else {
                        if ($enrollment->trashed()) {
                            $enrollment->restore();
                        }
                        if (!$isCurrentlyActive && empty($enrollment->enrollment_code)) {
                            $enrollment->update([
                                'enrollment_code' => CoursesEnrollment::generateTemporaryCode(),
                                'expires_at' => $enrollment->expires_at ?: now()->addHours(48),
                                'billing_cycle' => $billingCycle,
                                'cost' => $price,
                                'exam_track' => $examTrack,
                            ]);
                        }
                    }

                    $rawSubjects = is_array($entry['subjects'] ?? null) ? $entry['subjects'] : [];
                    $resolvedSubjectIds = !empty($rawSubjects) ? $syncService->resolveSubjectIds($rawSubjects) : [];
                    $isJamb = $syncService->isJambCourse($course, $enrollment);

                    if ($isJamb && (count($rawSubjects) > SubjectEnrollmentSyncService::JAMB_MAX_SUBJECTS || count($resolvedSubjectIds) > SubjectEnrollmentSyncService::JAMB_MAX_SUBJECTS)) {
                        abort(422, 'JAMB students can select at most ' . SubjectEnrollmentSyncService::JAMB_MAX_SUBJECTS . ' subjects.');
                    }

                    if (empty($resolvedSubjectIds)) {
                        $existingSubjectIds = SubjectsEnrollment::where('course_enrollment_id', $enrollment->id)
                            ->where('student_id', $student->id)
                            ->pluck('subject_id')
                            ->map(fn ($id) => (int) $id)
                            ->values()
                            ->all();

                        if (!empty($existingSubjectIds) && (!$isJamb || count($existingSubjectIds) <= SubjectEnrollmentSyncService::JAMB_MAX_SUBJECTS)) {
                            $resolvedSubjectIds = $existingSubjectIds;
                        }
                    }

                    if ($isJamb && empty($resolvedSubjectIds)) {
                        abort(422, 'Please select 1 to 4 subjects for JAMB before proceeding to payment.');
                    }

                    if (!empty($resolvedSubjectIds) && !$isCurrentlyActive && !$isRenewal) {
                        $syncService->syncEnrollmentSubjects($enrollment, $resolvedSubjectIds, pruneExtras: true);
                    }

                    Payment::where('course_enrollment_id', $enrollment->id)
                        ->where('student_id', $student->id)
                        ->where('gateway', 'paystack')
                        ->where('status', 'pending')
                        ->where('gateway_reference', '!=', $reference)
                        ->get()
                        ->each(function (Payment $stale) use ($reference) {
                            $staleMeta = $stale->meta ?? [];
                            $staleMeta['paystack_superseded'] = [
                                'by_reference' => $reference,
                                'at' => now()->toIso8601String(),
                            ];
                            $stale->update([
                                'status' => 'cancelled',
                                'meta' => $staleMeta,
                            ]);
                        });

                    $payment = Payment::updateOrCreate(
                        [
                            'gateway_reference' => $reference,
                            'course_enrollment_id' => $enrollment->id,
                        ],
                        [
                            'student_id' => $student->id,
                            'amount' => $price,
                            'currency' => 'NGN',
                            'payment_method' => 'card',
                            'gateway' => 'paystack',
                            'status' => 'pending',
                            'billing_cycle' => $billingCycle,
                            'meta' => [
                                'selected_subjects' => $resolvedSubjectIds,
                                'paystack_initiated' => [
                                    'type' => $type,
                                    'reference' => $reference,
                                    'student_id' => $student->id,
                                    'course_id' => $course->id,
                                    'course_enrollment_id' => $enrollment->id,
                                    'billing_cycle' => $billingCycle,
                                    'exam_track' => $examTrack,
                                    'price' => $price,
                                    'is_renewal' => $isRenewal,
                                    'referral_code' => $validated['referral_code'] ?? null,
                                    'guardian_id' => $guardianId,
                                    'initiated_at' => now()->toIso8601String(),
                                ],
                            ],
                        ]
                    );

                    $subjectsByEnrollment[$enrollment->id] = $resolvedSubjectIds;
                    $createdPayments[] = $payment;
                }

                return [
                    'payments' => $createdPayments,
                    'subjects_by_enrollment' => $subjectsByEnrollment,
                ];
            });

            return response()->json([
                'success' => true,
                'reference' => $reference,
                'selected_subjects_by_enrollment' => $result['subjects_by_enrollment'],
                'payments' => $result['payments'],
            ], 201);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], $e->getStatusCode());
        } catch (\Throwable $e) {
            Log::error('initiatePaystackPayment error', [
                'reference' => $reference,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to initiate Paystack checkout.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function verifyPaystackPayment(Request $request, PaystackService $paystackService)
    {
        $validated = $request->validate([
            'reference' => 'required|string',
            'fallback_metadata' => 'nullable|array',
        ]);

        $reference = trim($validated['reference']);

        try {
            // 1. Verify with Paystack server-to-server
            $verifyResult = $paystackService->verifyTransaction($reference);

            if (!$verifyResult['status'] || empty($verifyResult['data'])) {
                // SECURITY HARDENING: Fallback is strictly disallowed in production
                $isLocalOrTesting = app()->environment('local', 'testing') || config('app.env') === 'local';
                $isMockAllowed = $isLocalOrTesting && (
                    str_starts_with($reference, 'TCA_') || 
                    str_starts_with($reference, 'TCR_') ||
                    str_starts_with($reference, 'TC-') ||
                    str_starts_with($reference, 'TC-REN-') ||
                    empty(config('services.paystack.secret_key')) ||
                    config('services.paystack.mock_fallback', false)
                );

                $isGuardianEnrollment = ($validated['fallback_metadata']['type'] ?? null) === 'guardian_enrollment' || !empty($validated['fallback_metadata']['students']);
                $hasValidFallbackData = !empty($validated['fallback_metadata']['courses']) 
                    || !empty($validated['fallback_metadata']['student_id']) 
                    || !empty($validated['fallback_metadata']['course_id'])
                    || $isGuardianEnrollment;

                if ($isMockAllowed && !empty($validated['fallback_metadata']) && $hasValidFallbackData) {
                    \Illuminate\Support\Facades\Log::info('Local mock verification used for reference', ['reference' => $reference]);
                    $price = (float) (
                        $validated['fallback_metadata']['price'] 
                        ?? ($validated['fallback_metadata']['amount'] ?? null)
                        ?? ($validated['fallback_metadata']['courses'][0]['price'] ?? null)
                        ?? ($validated['fallback_metadata']['students'][0]['courses'][0]['price'] ?? 8000)
                    );
                    $mockData = [
                        'reference' => $reference,
                        'amount' => $price * 100,
                        'status' => 'success',
                        'paid_at' => now()->toIso8601String(),
                        'channel' => 'card',
                        'metadata' => $validated['fallback_metadata'],
                    ];
                    $processResult = $paystackService->processSuccessfulPayment(
                        $mockData,
                        $validated['fallback_metadata']
                    );

                    return response()->json([
                        'success' => true,
                        'message' => 'Payment verified (Development Mode) and courses activated.',
                        'payments' => $processResult['payments'],
                    ], 200);
                }

                return response()->json([
                    'success' => false,
                    'message' => $verifyResult['message'] ?? 'Payment verification failed on Paystack.',
                ], 400);
            }

            // 2. Process and activate course in database atomically
            $processResult = $paystackService->processSuccessfulPayment(
                $verifyResult['data'],
                $validated['fallback_metadata'] ?? []
            );

            return response()->json([
                'success' => true,
                'message' => $processResult['already_processed']
                    ? 'Payment was already verified and activated.'
                    : 'Payment verified and courses activated successfully.',
                'payments' => $processResult['payments'],
            ], 200);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('verifyPaystackPayment error', [
                'reference' => $reference,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to process payment verification.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Direct Bank Transfer
    |--------------------------------------------------------------------------
    | Manual flow: the student transfers to the bank using the short reference,
    | then taps "I have paid". An admin checks the bank/WhatsApp receipt and
    | confirms, which activates the enrollment.
    */

    // Public: Start (or resume) a bank-transfer payment for an enrollment.
    public function initiateBankTransfer(Request $request)
    {
        $validated = $request->validate([
            'student_id' => 'required|exists:students,id',
            'course_enrollment_id' => 'required|exists:courses_enrollments,id',
            'subjects' => 'nullable|array',
            'subjects.*' => 'integer',
            'exam_track' => 'nullable|string|max:50',
            'billing_cycle' => 'nullable|string|in:monthly,quarterly,semi_annual,annual',
            'is_renewal' => 'nullable|boolean',
            'guardian_id' => 'nullable|integer',
        ]);

        $enrollment = CoursesEnrollment::withTrashed()->with('course')->find($validated['course_enrollment_id']);

        if ((int) $enrollment->student_id !== (int) $validated['student_id']) {
            return response()->json([
                'message' => 'The enrollment does not belong to this student.',
            ], 422);
        }

        $syncService = app(SubjectEnrollmentSyncService::class);
        $rawSubjects = is_array($validated['subjects'] ?? null) ? $validated['subjects'] : [];
        $resolvedSubjects = !empty($rawSubjects) ? $syncService->resolveSubjectIds($rawSubjects) : [];
        if ($syncService->isJambCourse($enrollment->course, $enrollment)
            && (count($rawSubjects) > SubjectEnrollmentSyncService::JAMB_MAX_SUBJECTS || count($resolvedSubjects) > SubjectEnrollmentSyncService::JAMB_MAX_SUBJECTS)) {
            return response()->json([
                'message' => 'JAMB students can select at most ' . SubjectEnrollmentSyncService::JAMB_MAX_SUBJECTS . ' subjects.',
            ], 422);
        }

        // If enrollment cost is missing or <= 0, or if billing cycle requested, recalculate from course
        if ((float) $enrollment->cost <= 0 || $request->filled('billing_cycle')) {
            $course = \App\Models\Course::find($enrollment->course_id);
            if ($course) {
                $billingCycle = $request->input('billing_cycle', $enrollment->billing_cycle ?: 'monthly');
                $months = match ($billingCycle) {
                    'quarterly' => 3,
                    'semi_annual' => 6,
                    'annual' => 12,
                    default => 1,
                };
                $calcCost = $course->price * $months;
                if ($months > 1) {
                    $calcCost *= 0.95;
                }
                $enrollment->update([
                    'cost' => $calcCost,
                    'billing_cycle' => $billingCycle,
                ]);
                $enrollment->refresh();
            }
        }

        // The enrollment cost is authoritative; never trust a client amount.
        if ((float) $enrollment->cost <= 0) {
            return response()->json([
                'message' => 'This enrollment has no payable amount.',
            ], 422);
        }

        $isCurrentlyActiveAndPaid = $enrollment->status === 'active'
            && $enrollment->end_date
            && \Carbon\Carbon::parse($enrollment->end_date)->isFuture()
            && Payment::where('course_enrollment_id', $enrollment->id)->where('status', 'successful')->exists();

        $isRenewal = $request->boolean('is_renewal')
            || ($isCurrentlyActiveAndPaid && ($request->filled('billing_cycle') || $request->input('is_renewal')));

        if ($isCurrentlyActiveAndPaid && !$isRenewal) {
            return response()->json([
                'message' => 'This enrollment is already active and paid.',
            ], 409);
        }

        $guardianId = $request->input('guardian_id');
        $isGuardianPayer = false;
        if ($guardianId) {
            $isGuardianPayer = true;
        } elseif (auth('sanctum')->check() && auth('sanctum')->user() instanceof \App\Models\Guardian) {
            $guardianId = auth('sanctum')->user()->id;
            $isGuardianPayer = true;
        }

        $guardianModel = null;
        if ($isGuardianPayer && $guardianId) {
            $guardianModel = \App\Models\Guardian::find($guardianId);
            if (!$guardianModel) {
                $isGuardianPayer = false;
                $guardianId = null;
            }
        }

        return DB::transaction(function () use ($enrollment, $validated, $request, $isRenewal, $guardianId, $guardianModel, $isGuardianPayer) {
            // Find all open bank transfers for this enrollment with row-level lock
            $existingPayments = Payment::where('course_enrollment_id', $enrollment->id)
                ->where('payment_method', 'bank_transfer')
                ->where('gateway', 'bank')
                ->whereIn('status', ['pending', 'failed'])
                ->lockForUpdate()
                ->orderByDesc('id')
                ->get();

            $payment = $existingPayments->first();
            $created = false;

            // Supersede stale unclaimed (> 48h) or failed open transfers instead of reusing old rows
            if ($payment) {
                $firstBankMeta = $payment->meta['bank_transfer'] ?? [];
                $isUnclaimedStale = empty($firstBankMeta['claimed_paid_at'])
                    && $payment->created_at
                    && $payment->created_at->lt(now()->subHours(48));

                if ($payment->status === 'failed' || $isUnclaimedStale) {
                    foreach ($existingPayments as $stale) {
                        $staleMeta = $stale->meta ?? [];
                        $staleMeta['review'] = [
                            'action' => 'superseded',
                            'reason' => 'Stale or failed transfer replaced by fresh initiation.',
                            'at' => now()->toIso8601String(),
                        ];
                        $stale->update([
                            'status' => 'cancelled',
                            'meta' => $staleMeta,
                        ]);
                    }
                    $payment = null;
                }
            }

            // If duplicate open payments exist, cancel/supersede older duplicates
            if ($payment && $existingPayments->count() > 1) {
                foreach ($existingPayments->slice(1) as $duplicate) {
                    $dupMeta = $duplicate->meta ?? [];
                    $dupMeta['review'] = [
                        'action' => 'superseded',
                        'reason' => 'Duplicate transfer superseded by active reference ' . ($payment ? $payment->gateway_reference : ''),
                        'at' => now()->toIso8601String(),
                    ];
                    $duplicate->update([
                        'status' => 'cancelled',
                        'meta' => $dupMeta,
                    ]);
                }
            }

            if (empty($enrollment->enrollment_code)) {
                $enrollment->update([
                    'enrollment_code' => \App\Models\CoursesEnrollment::generateTemporaryCode(),
                    'expires_at' => $enrollment->expires_at ?: now()->addHours(48),
                ]);
            }

            if ($payment) {
                if (abs((float) $payment->amount - (float) $enrollment->cost) > 0.01) {
                    $payment->update([
                        'amount' => $enrollment->cost,
                        'billing_cycle' => $enrollment->billing_cycle,
                    ]);
                }
                $meta = $payment->meta ?? [];
                $bankTransfer = $meta['bank_transfer'] ?? [];
                $accessToken = $bankTransfer['access_token'] ?? null;
                if (empty($accessToken)) {
                    $accessToken = Str::random(48);
                    $bankTransfer['access_token'] = $accessToken;
                }
                if (empty($payment->gateway_reference)) {
                    $payment->gateway_reference = $this->generateBankTransferReference();
                }
                if (empty($payment->currency)) {
                    $payment->currency = 'NGN';
                }
                if (!empty($validated['subjects'])) {
                    $bankTransfer['subjects'] = $validated['subjects'];
                }
                if (!empty($validated['exam_track'])) {
                    $bankTransfer['exam_track'] = $validated['exam_track'];
                }
                if ($isRenewal) {
                    $bankTransfer['is_renewal'] = true;
                }
                $bankTransfer['payer_type'] = $isGuardianPayer ? 'guardian' : 'student';
                $bankTransfer['is_guardian_sponsored'] = (bool) $isGuardianPayer;
                if ($isGuardianPayer) {
                    $bankTransfer['guardian_id'] = $guardianId;
                    if ($guardianModel) {
                        $bankTransfer['guardian_name'] = trim($guardianModel->firstname . ' ' . $guardianModel->surname);
                        $bankTransfer['guardian_email'] = $guardianModel->email;
                        $bankTransfer['guardian_tel'] = $guardianModel->tel;
                        $bankTransfer['guardian_relationship'] = $guardianModel->pivot?->relationship ?? $guardianModel->relationship ?? null;
                    }
                } else {
                    unset($bankTransfer['guardian_id'], $bankTransfer['guardian_name'], $bankTransfer['guardian_email'], $bankTransfer['guardian_tel'], $bankTransfer['guardian_relationship']);
                }
                $payment->update([
                    'currency' => $payment->currency ?: 'NGN',
                    'gateway_reference' => $payment->gateway_reference,
                    'meta' => array_merge($meta, ['bank_transfer' => $bankTransfer])
                ]);
            } else {
                $accessToken = Str::random(48);

                $payment = Payment::create([
                    'student_id' => $enrollment->student_id,
                    'course_enrollment_id' => $enrollment->id,
                    'amount' => $enrollment->cost,
                    'currency' => 'NGN',
                    'payment_method' => 'bank_transfer',
                    'gateway' => 'bank',
                    'status' => 'pending',
                    'billing_cycle' => $enrollment->billing_cycle,
                    'gateway_reference' => $this->generateBankTransferReference($isGuardianPayer),
                    'meta' => [
                        'bank_transfer' => [
                            'access_token' => $accessToken,
                            'initiated_at' => now()->toIso8601String(),
                            'is_renewal' => (bool) $isRenewal,
                            'payer_type' => $isGuardianPayer ? 'guardian' : 'student',
                            'is_guardian_sponsored' => (bool) $isGuardianPayer,
                            'guardian_id' => $isGuardianPayer ? $guardianId : null,
                            'guardian_name' => $isGuardianPayer && $guardianModel ? trim($guardianModel->firstname . ' ' . $guardianModel->surname) : null,
                            'guardian_email' => $isGuardianPayer ? $guardianModel?->email : null,
                            'guardian_tel' => $isGuardianPayer ? $guardianModel?->tel : null,
                            'guardian_relationship' => $isGuardianPayer ? ($guardianModel?->pivot?->relationship ?? $guardianModel?->relationship ?? null) : null,
                            'subjects' => $validated['subjects'] ?? [],
                            'exam_track' => $validated['exam_track'] ?? null,
                        ],
                    ],
                ]);

                $created = true;
            }

            return response()->json([
                'message' => $created
                    ? 'Bank transfer initiated. Use the reference as your transfer narration.'
                    : 'An open bank transfer already exists for this enrollment.',
                'payment_id' => $payment->id,
                'reference' => $payment->gateway_reference,
                'access_token' => $accessToken,
                'amount' => $payment->amount,
                'currency' => $payment->currency,
                'state' => $this->bankTransferState($payment),
                'enrollment_code' => $enrollment->fresh()->enrollment_code,
                'expires_at' => $enrollment->fresh()->expires_at?->toIso8601String(),
            ], $created ? 201 : 200);
        });
    }

    /**
     * Batch initiate direct bank transfer for a guardian paying for one or more wards.
     */
    public function initiateGuardianBankTransfer(Request $request)
    {
        $validated = $request->validate([
            'guardian_id' => 'nullable|integer',
            'students' => 'required|array|min:1',
            'students.*.student_id' => 'required|exists:students,id',
            'students.*.courses' => 'required|array|min:1',
            'students.*.courses.*.course_id' => 'required|exists:courses,id',
            'students.*.courses.*.billing_cycle' => 'nullable|string|in:monthly,quarterly,semi_annual,annual',
            'students.*.courses.*.price' => 'nullable|numeric',
            'students.*.courses.*.subjects' => 'nullable|array',
        ]);

        $guardianId = $validated['guardian_id'] ?? null;
        if (!$guardianId && auth('sanctum')->check() && auth('sanctum')->user() instanceof \App\Models\Guardian) {
            $guardianId = auth('sanctum')->user()->id;
        }

        $guardianModel = $guardianId ? \App\Models\Guardian::find($guardianId) : null;

        return DB::transaction(function () use ($validated, $guardianId, $guardianModel) {
            $reference = $this->generateBankTransferReference(true);
            $accessToken = Str::random(48);
            $totalAmount = 0;
            $breakdown = [];

            foreach ($validated['students'] as $studentData) {
                $student = Student::findOrFail($studentData['student_id']);
                $studentName = trim($student->firstname . ' ' . $student->surname);
                $studentCourses = [];

                foreach ($studentData['courses'] as $courseData) {
                    $courseId = (int) $courseData['course_id'];
                    $course = Course::findOrFail($courseId);
                    $billingCycle = $courseData['billing_cycle'] ?? 'monthly';
                    $months = match ($billingCycle) {
                        'quarterly' => 3,
                        'semi_annual' => 6,
                        'annual' => 12,
                        default => 1,
                    };
                    $calcPrice = (float) ($course->price * $months);
                    if ($months > 1) {
                        $calcPrice *= 0.95;
                    }
                    $price = isset($courseData['price']) && (float) $courseData['price'] > 0
                        ? (float) $courseData['price']
                        : $calcPrice;

                    $totalAmount += $price;

                    // Find or create pending enrollment
                    $enrollment = CoursesEnrollment::withTrashed()
                        ->where('course_id', $courseId)
                        ->where('student_id', $student->id)
                        ->first();

                    if ($enrollment) {
                        if ($enrollment->trashed()) {
                            $enrollment->restore();
                        }
                        if (empty($enrollment->enrollment_code)) {
                            $enrollment->update([
                                'enrollment_code' => CoursesEnrollment::generateTemporaryCode(),
                                'expires_at' => $enrollment->expires_at ?: now()->addHours(48),
                                'billing_cycle' => $billingCycle,
                                'cost' => $price,
                            ]);
                        }
                    } else {
                        $enrollment = CoursesEnrollment::create([
                            'course_id' => $courseId,
                            'student_id' => $student->id,
                            'enrollment_code' => CoursesEnrollment::generateTemporaryCode(),
                            'status' => 'pending',
                            'billing_cycle' => $billingCycle,
                            'cost' => $price,
                            'start_date' => now(),
                            'end_date' => now()->addMonths($months),
                            'expires_at' => now()->addHours(48),
                        ]);
                    }

                    // Attach subjects (enforcing JAMB max 4 and validating IDs cleanly)
                    $syncService = app(SubjectEnrollmentSyncService::class);
                    $subjects = is_array($courseData['subjects'] ?? null) ? $courseData['subjects'] : [];
                    $resolvedGuardianSubjects = !empty($subjects) ? $syncService->resolveSubjectIds($subjects) : [];
                    if ($syncService->isJambCourse($course, $enrollment)
                        && (count($subjects) > SubjectEnrollmentSyncService::JAMB_MAX_SUBJECTS || count($resolvedGuardianSubjects) > SubjectEnrollmentSyncService::JAMB_MAX_SUBJECTS)) {
                        abort(422, 'JAMB students can select at most ' . SubjectEnrollmentSyncService::JAMB_MAX_SUBJECTS . ' subjects.');
                    }
                    if (!empty($resolvedGuardianSubjects)) {
                        $syncService->syncEnrollmentSubjects($enrollment, $resolvedGuardianSubjects, pruneExtras: false);
                        $subjects = $resolvedGuardianSubjects;
                    }

                    // Create open bank payment row
                    Payment::create([
                        'student_id' => $student->id,
                        'course_enrollment_id' => $enrollment->id,
                        'amount' => $price,
                        'currency' => 'NGN',
                        'payment_method' => 'bank_transfer',
                        'gateway' => 'bank',
                        'status' => 'pending',
                        'billing_cycle' => $billingCycle,
                        'gateway_reference' => $reference,
                        'meta' => [
                            'bank_transfer' => [
                                'access_token' => $accessToken,
                                'initiated_at' => now()->toIso8601String(),
                                'is_renewal' => false,
                                'payer_type' => 'guardian',
                                'is_guardian_sponsored' => true,
                                'guardian_id' => $guardianId,
                                'guardian_name' => $guardianModel ? trim($guardianModel->firstname . ' ' . $guardianModel->surname) : null,
                                'guardian_email' => $guardianModel?->email,
                                'guardian_tel' => $guardianModel?->tel,
                                'guardian_relationship' => $guardianModel?->pivot?->relationship ?? $guardianModel?->relationship ?? null,
                                'subjects' => $subjects,
                                'course_title' => $course->title,
                                'student_name' => $studentName,
                            ],
                        ],
                    ]);

                    $studentCourses[] = [
                        'course_id' => $courseId,
                        'title' => $course->title,
                        'billing_cycle' => $billingCycle,
                        'price' => $price,
                    ];
                }

                $breakdown[] = [
                    'student_id' => $student->id,
                    'student_name' => $studentName,
                    'courses' => $studentCourses,
                ];
            }

            return response()->json([
                'success' => true,
                'message' => 'Bank transfer details generated successfully. Use the reference as your transfer narration.',
                'reference' => $reference,
                'access_token' => $accessToken,
                'total_amount' => $totalAmount,
                'currency' => 'NGN',
                'bank_details' => [
                    'bank_name' => 'Zenith Bank',
                    'account_name' => 'Tutorial Center LTD',
                    'account_number' => '1312411265',
                ],
                'students_breakdown' => $breakdown,
            ], 201);
        });
    }

    // Public (reference + token): the student or guardian confirms they have paid.
    public function claimBankTransferPaid(Request $request, string $reference)
    {
        $validated = $request->validate([
            'access_token' => 'required|string',
            'paid_from_account_name' => 'nullable|string|max:255',
            'amount_paid' => 'nullable|numeric|min:0',
            'note' => 'nullable|string|max:1000',
        ]);

        return DB::transaction(function () use ($reference, $validated) {
            $payments = Payment::where('gateway_reference', $reference)
                ->where('payment_method', 'bank_transfer')->where('gateway', 'bank')
                ->lockForUpdate()->get();

            if ($payments->isEmpty()) {
                return response()->json(['message' => 'Bank transfer payment not found.'], 404);
            }

            $primaryPayment = $payments->first();

            if (!$this->bankTransferTokenMatches($primaryPayment, $validated['access_token'])) {
                return response()->json(['message' => 'Invalid payment token.'], 403);
            }

            $allActive = $payments->every(fn($p) => in_array($p->status, ['successful', 'cancelled', 'refunded'], true));
            if ($allActive) {
                return response()->json([
                    'message' => "This payment is already finalized and cannot be claimed.",
                ], 422);
            }

            if ($this->bankTransferState($primaryPayment) === 'awaiting_confirmation') {
                return response()->json(['message' => 'Your claim is already awaiting confirmation.', 'reference' => $primaryPayment->gateway_reference, 'state' => 'awaiting_confirmation']);
            }

            foreach ($payments as $payment) {
                if (in_array($payment->status, ['successful', 'cancelled', 'refunded'], true)) {
                    continue;
                }
                $meta = $payment->meta ?? [];
                $bankTransfer = $meta['bank_transfer'] ?? [];

                $payment->update([
                    'status' => 'pending',
                    'meta' => array_merge($meta, [
                        'bank_transfer' => array_merge($bankTransfer, [
                            'paid_from_account_name' => $validated['paid_from_account_name'] ?? null,
                            'amount_paid' => isset($validated['amount_paid']) ? (float) $validated['amount_paid'] : null,
                            'note' => $validated['note'] ?? null,
                            'claimed_paid_at' => now()->toIso8601String(),
                            'review' => null,
                        ]),
                    ]),
                ]);
            }

            app(BankTransferNotificationService::class)->send($primaryPayment, 'claimed');

            $totalAmount = $payments->sum('amount');
            AdminNotificationService::notify(
                'bank_transfer_payment_claimed',
                "Payment reference {$primaryPayment->gateway_reference} (Total NGN {$totalAmount}) marked as paid by sender {$validated['paid_from_account_name']}.",
                [
                    'payment_id' => $primaryPayment->id,
                    'reference' => $primaryPayment->gateway_reference,
                    'student_id' => $primaryPayment->student_id,
                ]
            );

            return response()->json([
                'message' => 'Payment noted. An admin will confirm it shortly.',
                'reference' => $primaryPayment->gateway_reference,
                'state' => $this->bankTransferState($primaryPayment->fresh()),
            ]);
        });
    }

    // Public (reference + token): check the status of a bank transfer.
    public function bankTransferStatus(Request $request, string $reference)
    {
        $payment = $this->findBankTransfer($reference);

        if (!$payment) {
            return response()->json(['message' => 'Bank transfer payment not found.'], 404);
        }

        $token = (string) ($request->query('token') ?? $request->header('X-Payment-Token'));

        if (!$this->bankTransferTokenMatches($payment, $token)) {
            return response()->json(['message' => 'Invalid payment token.'], 403);
        }

        $bankTransfer = ($payment->meta ?? [])['bank_transfer'] ?? [];

        return response()->json([
            'reference' => $payment->gateway_reference,
            'amount' => $payment->amount,
            'currency' => $payment->currency,
            'status' => $payment->status,
            'state' => $this->bankTransferState($payment),
            'claimed_paid_at' => $bankTransfer['claimed_paid_at'] ?? null,
            'review' => $bankTransfer['review'] ?? null,
        ]);
    }

    // Admin: list bank transfers for review.
    public function adminBankTransfers(Request $request)
    {
        $state = $request->input('state');

        $query = Payment::with(['student.guardian', 'enrollment.course'])
            ->where('payment_method', 'bank_transfer')
            ->where('gateway', 'bank');

        // Admins arrive here from a WhatsApp message carrying the reference.
        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));

            $query->where(function ($q) use ($search) {
                $q->where('gateway_reference', 'like', "%{$search}%")
                    ->orWhereHas('student', function ($studentQuery) use ($search) {
                        $studentQuery->where('firstname', 'like', "%{$search}%")
                            ->orWhere('surname', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%")
                            ->orWhere('tel', 'like', "%{$search}%");
                    });
            });
        }

        switch ($state) {
            case 'awaiting_confirmation':
                $query->where('status', 'pending')->whereNotNull('meta->bank_transfer->claimed_paid_at');
                break;
            case 'initiated':
                $query->where('status', 'pending')->whereNull('meta->bank_transfer->claimed_paid_at');
                break;
            case 'approved':
                $query->where('status', 'successful');
                break;
            case 'rejected':
                $query->where('status', 'failed');
                break;
            case 'cancelled':
                $query->whereIn('status', ['cancelled', 'refunded']);
                break;
        }

        $payments = $query->orderByDesc('created_at')->paginate(20);

        // Attach full guardian details so admin UI can highlight the sponsor
        $payments->getCollection()->transform(function ($payment) {
            $metaBank = $payment->meta['bank_transfer'] ?? [];
            $metaGuardianId = $metaBank['guardian_id'] ?? $payment->student?->guardian_id;
            $guardian = $payment->student?->guardian;
            if (!$guardian && $metaGuardianId) {
                $guardian = \App\Models\Guardian::find($metaGuardianId);
            }
            if ($guardian) {
                $payment->setRelation('guardian', $guardian);
                $payment->guardian = [
                    'id' => $guardian->id,
                    'firstname' => $guardian->firstname,
                    'surname' => $guardian->surname,
                    'name' => trim($guardian->firstname . ' ' . $guardian->surname),
                    'email' => $guardian->email,
                    'tel' => $guardian->tel,
                    'relationship' => $guardian->relationship ?? ($metaBank['guardian_relationship'] ?? null),
                ];
            } elseif (!empty($metaBank['guardian_name'])) {
                $payment->guardian = [
                    'id' => $metaGuardianId,
                    'name' => $metaBank['guardian_name'],
                    'email' => $metaBank['guardian_email'] ?? null,
                    'tel' => $metaBank['guardian_tel'] ?? null,
                    'relationship' => $metaBank['guardian_relationship'] ?? null,
                ];
            }
            return $payment;
        });

        return response()->json([
            'payments' => $payments,
            'state' => $state,
        ]);
    }

    // Admin: confirm a bank transfer and activate the enrollment.
    public function approveBankTransfer(Request $request, Payment $payment)
    {
        $validated = $request->validate([
            'confirmed_amount' => 'nullable|numeric|min:0',
            'is_waived' => 'nullable|boolean',
            'waiver_type' => 'nullable|string|in:scholarship,test_account,admin_waiver',
            'waiver_reason' => 'nullable|string|max:1000',
            'bank_reference' => 'nullable|string|max:255',
            'reason' => 'nullable|string|max:1000',
            'paid_at' => 'nullable|date',
        ]);

        if ($payment->payment_method !== 'bank_transfer' || $payment->gateway !== 'bank') {
            return response()->json(['message' => 'This payment is not a bank transfer.'], 422);
        }

        try {
            $result = DB::transaction(function () use ($payment, $validated, $request) {
                $locked = Payment::lockForUpdate()->findOrFail($payment->id);

                if ($locked->status === 'successful') {
                    return ['already' => true, 'payment' => $locked->fresh(['student', 'enrollment.course'])];
                }

                if (in_array($locked->status, ['cancelled', 'refunded'], true)) {
                    abort(422, "A {$locked->status} payment cannot be approved.");
                }

                $enrollment = CoursesEnrollment::withTrashed()->lockForUpdate()->findOrFail($locked->course_enrollment_id);

                if ((int) $enrollment->student_id !== (int) $locked->student_id) {
                    abort(422, 'The payment does not belong to the enrollment student.');
                }

                $meta = $locked->meta ?? [];
                $bankTransfer = $meta['bank_transfer'] ?? [];
                $isRenewal = !empty($bankTransfer['is_renewal']);

                // Never create a second settled payment for one enrollment unless it is a renewal. If the
                // student already paid via Paystack (or another transfer) while this
                // one sat in the queue, approving would double-count the money.
                if (!$isRenewal) {
                    $conflictingPayment = Payment::where('course_enrollment_id', $locked->course_enrollment_id)
                        ->where('id', '!=', $locked->id)
                        ->where('status', 'successful')
                        ->where('created_at', '>=', $locked->created_at->copy()->subHours(24))
                        ->first();

                    if ($conflictingPayment) {
                        abort(422, sprintf(
                            'This enrollment is already settled by %s (%s). Reject this transfer instead of approving, and refund if the student also transferred.',
                            $conflictingPayment->gateway_reference,
                            $conflictingPayment->payment_method
                        ));
                    }
                }

                $isWaived = (bool) ($validated['is_waived'] ?? false);
                $confirmedAmount = $isWaived ? 0.00 : (float) ($validated['confirmed_amount'] ?? 0);

                if (!$isWaived) {
                    if (!isset($validated['confirmed_amount']) || abs((float) $locked->amount - (float) $validated['confirmed_amount']) > 0.01) {
                        abort(422, sprintf(
                            'Confirmed amount does not match. Expected %.2f, got %.2f.',
                            (float) $locked->amount,
                            (float) ($validated['confirmed_amount'] ?? 0)
                        ));
                    }
                }

                $meta = $locked->meta ?? [];
                $bankTransfer = $meta['bank_transfer'] ?? [];

                $paidAt = !empty($validated['paid_at'])
                    ? \Carbon\Carbon::parse($validated['paid_at'])
                    : (!empty($bankTransfer['claimed_paid_at'])
                        ? \Carbon\Carbon::parse($bankTransfer['claimed_paid_at'])
                        : now());

                $previousEndDate = $enrollment->end_date
                    ? \Carbon\Carbon::parse($enrollment->end_date)->toIso8601String()
                    : null;

                $locked->update([
                    'status' => 'successful',
                    'amount' => $isWaived ? 0.00 : $locked->amount,
                    'paid_at' => $paidAt,
                    'meta' => array_merge($meta, [
                        'original_amount' => $locked->amount,
                        'is_waived' => $isWaived,
                        'waiver_type' => $isWaived ? ($validated['waiver_type'] ?? 'test_account') : null,
                        'previous_end_date' => $previousEndDate,
                        'bank_transfer' => array_merge($bankTransfer, [
                            'review' => [
                                'action' => 'approved',
                                'by_staff_id' => $request->user()->id,
                                'reason' => $validated['reason'] ?? $validated['waiver_reason'] ?? null,
                                'confirmed_amount' => $confirmedAmount,
                                'is_waived' => $isWaived,
                                'waiver_type' => $validated['waiver_type'] ?? null,
                                'waiver_reason' => $validated['waiver_reason'] ?? null,
                                'bank_reference' => $validated['bank_reference'] ?? null,
                                'at' => now()->toIso8601String(),
                            ],
                        ]),
                    ]),
                ]);

                $cycle = $locked->billing_cycle ?: $enrollment->billing_cycle ?: 'monthly';
                $months = match ($cycle) {
                    'quarterly' => 3,
                    'semi_annual' => 6,
                    'annual' => 12,
                    default => 1,
                };
                // If renewing an active course, extend seamlessly from existing end date; otherwise from now
                $isCurrentlyActive = $enrollment && $enrollment->status === 'active' && $enrollment->end_date && \Carbon\Carbon::parse($enrollment->end_date)->isFuture();
                $baseDate = $isCurrentlyActive ? \Carbon\Carbon::parse($enrollment->end_date) : now();
                $startDate = $isCurrentlyActive ? ($enrollment->start_date ?: now()) : now();
                $endDate = $baseDate->copy()->addMonths($months);

                if ($enrollment->trashed()) {
                    $enrollment->restore();
                }

                $permanentCode = \App\Models\CoursesEnrollment::generatePermanentCode($enrollment->id);
                $enrollment->update([
                    'enrollment_code' => $permanentCode,
                    'status' => 'active',
                    'start_date' => $startDate,
                    'end_date' => $endDate,
                    'billing_cycle' => $cycle,
                    'paid_at' => $paidAt,
                    'expires_at' => null,
                    'termination_reason' => null,
                ]);

                // Activate/create SubjectsEnrollment rows using explicit saved selection and guarding JAMB catalogue fallback
                $syncService = app(SubjectEnrollmentSyncService::class);
                $this->syncSubjectsOnApproval($enrollment, $locked, $syncService, $isRenewal);

                app(BankTransferNotificationService::class)->send($locked, 'approved');

                // Also approve any pending sibling payments sharing the same gateway_reference (e.g. guardian batch)
                $siblings = Payment::where('gateway_reference', $locked->gateway_reference)
                    ->where('id', '!=', $locked->id)
                    ->where('status', 'pending')
                    ->where('payment_method', 'bank_transfer')
                    ->where('gateway', 'bank')
                    ->get();

                foreach ($siblings as $sibling) {
                    $sibMeta = $sibling->meta ?? [];
                    $sibIsRenewal = !empty(($sibMeta['bank_transfer'] ?? [])['is_renewal']);
                    $sibEnrollment = CoursesEnrollment::withTrashed()->find($sibling->course_enrollment_id);
                    if ($sibEnrollment) {
                        $sibCycle = $sibling->billing_cycle ?: $sibEnrollment->billing_cycle ?: 'monthly';
                        $sibMonths = match ($sibCycle) {
                            'quarterly' => 3,
                            'semi_annual' => 6,
                            'annual' => 12,
                            default => 1,
                        };
                        $sibBaseDate = ($sibEnrollment->status === 'active' && $sibEnrollment->end_date && \Carbon\Carbon::parse($sibEnrollment->end_date)->isFuture())
                            ? \Carbon\Carbon::parse($sibEnrollment->end_date)
                            : now();
                        if ($sibEnrollment->trashed()) {
                            $sibEnrollment->restore();
                        }
                        $sibEnrollment->update([
                            'enrollment_code' => \App\Models\CoursesEnrollment::generatePermanentCode($sibEnrollment->id),
                            'status' => 'active',
                            'start_date' => now(),
                            'end_date' => $sibBaseDate->copy()->addMonths($sibMonths),
                            'billing_cycle' => $sibCycle,
                            'paid_at' => $paidAt,
                            'expires_at' => null,
                            'termination_reason' => null,
                        ]);
                    }
                    $sibling->update([
                        'status' => 'successful',
                        'paid_at' => $paidAt,
                        'meta' => array_merge($sibMeta, [
                            'bank_transfer' => array_merge($sibMeta['bank_transfer'] ?? [], [
                                'review' => [
                                    'action' => 'approved',
                                    'by_staff_id' => auth('sanctum')->id(),
                                    'at' => now()->toIso8601String(),
                                    'confirmed_amount' => (float) $sibling->amount,
                                    'reason' => 'Batch guardian transfer approved',
                                ],
                            ]),
                        ]),
                    ]);
                    if ($sibEnrollment) {
                        $this->syncSubjectsOnApproval($sibEnrollment, $sibling, $syncService, $sibIsRenewal);
                    }
                    app(BankTransferNotificationService::class)->send($sibling, 'approved');
                    if ($sibling->student) {
                        StudentNotificationService::notify($sibling->student, 'bank transfer approved', [
                            'reference' => $sibling->gateway_reference,
                            'amount' => $sibling->amount,
                        ]);
                    }
                }

                return ['already' => false, 'payment' => $locked->fresh(['student', 'enrollment.course'])];
            });
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            return response()->json(['message' => $e->getMessage()], $e->getStatusCode());
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'message' => 'Failed to approve bank transfer.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }

        if (!$result['already']) {
            try {
                app(ExamPreparationAchievementService::class)->evaluatePayment($result['payment']);
            } catch (\Throwable $e) {
                report($e);
            }

            StudentNotificationService::notify($result['payment']->student, 'bank transfer approved', [
                'reference' => $result['payment']->gateway_reference,
                'amount' => $result['payment']->amount,
            ]);
        }

        return response()->json([
            'message' => $result['already']
                ? 'This bank transfer was already approved.'
                : 'Bank transfer approved and enrollment activated.',
            'payment' => $result['payment'],
        ]);
    }

    // Admin: reject a bank transfer so the student can resubmit.
    public function rejectBankTransfer(Request $request, Payment $payment)
    {
        $validated = $request->validate([
            'reason' => 'required|string|min:5|max:1000',
            'purge_unverified_account' => 'nullable|boolean',
        ]);

        if ($payment->payment_method !== 'bank_transfer' || $payment->gateway !== 'bank') {
            return response()->json(['message' => 'This payment is not a bank transfer.'], 422);
        }

        return DB::transaction(function () use ($payment, $request, $validated) {
            $payment = Payment::lockForUpdate()->findOrFail($payment->id);
            if (in_array($payment->status, ['successful', 'cancelled', 'refunded'], true)) {
                return response()->json([
                    'message' => 'This payment is already settled or closed and cannot be rejected.',
                ], 422);
            }

            if ($this->bankTransferState($payment) === 'rejected') {
                return response()->json(['message' => 'This bank transfer was already rejected.', 'payment' => $payment]);
            }

            $meta = $payment->meta ?? [];
            $bankTransfer = $meta['bank_transfer'] ?? [];

            $payment->update([
                'status' => 'failed',
                'meta' => array_merge($meta, [
                    'bank_transfer' => array_merge($bankTransfer, [
                        'review' => [
                            'action' => 'rejected',
                            'by_staff_id' => $request->user()->id,
                            'reason' => $validated['reason'],
                            'at' => now()->toIso8601String(),
                        ],
                    ]),
                ]),
            ]);

            $purgeRequested = (bool) ($validated['purge_unverified_account'] ?? false);
            if ($purgeRequested) {
                $hasSettled = Payment::where('student_id', $payment->student_id)->where('status', 'successful')->exists();
                if (!$hasSettled) {
                    CoursesEnrollment::where('id', $payment->course_enrollment_id)->delete();
                    Student::where('id', $payment->student_id)->delete();
                }
            }

            app(BankTransferNotificationService::class)->send($payment, 'rejected');
            $payment->loadMissing('student');
            if ($payment->student) {
                StudentNotificationService::notify($payment->student, 'bank transfer rejected', [
                    'reference' => $payment->gateway_reference,
                    'reason' => $validated['reason'],
                ]);
            }

            return response()->json([
                'message' => 'Bank transfer rejected. The student can upload a new receipt.',
                'payment' => $payment->fresh(['student', 'enrollment.course']),
            ]);
        });
    }

    public function resendBankTransferReceipt(Request $request, Payment $payment)
    {
        return DB::transaction(function () use ($payment) {
            $payment = Payment::lockForUpdate()->findOrFail($payment->id);
            if ($payment->payment_method !== 'bank_transfer' || $payment->gateway !== 'bank' || $payment->status !== 'successful') {
                return response()->json(['message' => 'Only approved bank transfers have receipts.'], 422);
            }
            if (! filter_var($payment->student?->email, FILTER_VALIDATE_EMAIL)) {
                return response()->json(['message' => 'The student does not have a valid email address.'], 422);
            }
            app(BankTransferNotificationService::class)->send($payment, 'approved');
            return response()->json(['message' => 'Receipt email sent.']);
        });
    }

    // Derived queue state for a bank transfer payment.
    protected function bankTransferState(Payment $payment): string
    {
        $bankTransfer = ($payment->meta ?? [])['bank_transfer'] ?? [];

        if ($payment->status === 'successful') {
            return 'approved';
        }

        if ($payment->status === 'failed' && ($bankTransfer['review']['action'] ?? null) === 'rejected') {
            return 'rejected';
        }

        // A transfer that was abandoned for another method (e.g. the student
        // completed Paystack) is closed out, never left looking "awaiting".
        if (in_array($payment->status, ['cancelled', 'refunded'], true)) {
            return $payment->status;
        }

        if (!empty($bankTransfer['claimed_paid_at'])) {
            return 'awaiting_confirmation';
        }

        return 'initiated';
    }

    protected function findBankTransfer(string $reference): ?Payment
    {
        return Payment::where('gateway_reference', $reference)
            ->where('payment_method', 'bank_transfer')
            ->where('gateway', 'bank')
            ->first();
    }

    protected function bankTransferTokenMatches(Payment $payment, ?string $token): bool
    {
        $stored = ($payment->meta ?? [])['bank_transfer']['access_token'] ?? null;

        if (empty($stored) || empty($token)) {
            return false;
        }

        return hash_equals((string) $stored, $token);
    }

    /**
     * Short, human-readable, unique, unguessable code used as the transfer
     * narration and the WhatsApp reference (e.g. TC-7K2M9Q).
     */
    protected function generateBankTransferReference(bool $isGuardian = false): string
    {
        // No 0/O/1/I so the code can be read out or copied without ambiguity.
        $alphabet = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
        $prefix = $isGuardian ? 'TCG-' : 'TC-';

        for ($attempt = 0; $attempt < 10; $attempt++) {
            $code = $prefix;

            for ($i = 0; $i < 6; $i++) {
                $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }

            if (!Payment::withTrashed()->where('gateway_reference', $code)->exists()) {
                return $code;
            }
        }

        return $prefix . strtoupper((string) Str::ulid());
    }


    public function terminateBankTransfer(Request $request, Payment $payment): JsonResponse
    {
        if ($payment->payment_method !== 'bank_transfer' || $payment->gateway !== 'bank') {
            return response()->json([
                'message' => 'Only bank transfer payments can be terminated with this endpoint.',
            ], 422);
        }

        $validated = $request->validate([
            'reason' => 'nullable|string|max:500',
        ]);

        $reason = $validated['reason'] ?? 'Terminated by administrator due to unconfirmed payment within 48 hours.';

        DB::transaction(function () use ($payment, $reason, $request) {
            $meta = $payment->meta ?? [];
            $bankTransfer = $meta['bank_transfer'] ?? [];
            
            $payment->update([
                'status' => 'failed',
                'meta' => array_merge($meta, [
                    'bank_transfer' => array_merge($bankTransfer, [
                        'review' => [
                            'action' => 'terminated',
                            'by_staff_id' => $request->user()->id,
                            'reason' => $reason,
                            'at' => now()->toIso8601String(),
                        ],
                    ]),
                ]),
            ]);

            if ($payment->enrollment) {
                $payment->enrollment->update([
                    'status' => 'terminated',
                    'termination_reason' => $reason,
                ]);

                \App\Models\SubjectsEnrollment::where('course_enrollment_id', $payment->enrollment->id)->delete();
            }
        });

        return response()->json([
            'success' => true,
            'message' => 'Enrollment and bank transfer successfully terminated.',
            'payment' => $payment->fresh(['student', 'enrollment.course']),
        ]);
    }

    public function terminateEnrollment(Request $request, int $id): JsonResponse
    {
        $enrollment = \App\Models\CoursesEnrollment::with(['payments', 'student'])->find($id);
        if (!$enrollment) {
            return response()->json([
                'success' => false,
                'message' => 'Enrollment not found.',
            ], 404);
        }

        $validated = $request->validate([
            'reason' => 'nullable|string|max:500',
        ]);

        $reason = $validated['reason'] ?? 'Terminated by administrator due to unconfirmed payment within 48 hours.';

        DB::transaction(function () use ($enrollment, $reason, $request) {
            $enrollment->update([
                'status' => 'terminated',
                'termination_reason' => $reason,
            ]);

            $enrollment->payments()->where('status', 'pending')->each(function ($payment) use ($reason, $request) {
                $meta = $payment->meta ?? [];
                $bankTransfer = $meta['bank_transfer'] ?? [];
                $payment->update([
                    'status' => 'failed',
                    'meta' => array_merge($meta, [
                        'bank_transfer' => array_merge($bankTransfer, [
                            'review' => [
                                'action' => 'terminated',
                                'by_staff_id' => $request->user()->id,
                                'reason' => $reason,
                                'at' => now()->toIso8601String(),
                            ],
                        ]),
                    ]),
                ]);
            });

            \App\Models\SubjectsEnrollment::where('course_enrollment_id', $enrollment->id)->delete();
        });

        return response()->json([
            'success' => true,
            'message' => 'Enrollment terminated successfully.',
            'enrollment' => $enrollment->fresh(['course', 'student', 'payments']),
        ]);
    }

    public function approveEnrollment(Request $request, int $id): JsonResponse
    {
        $enrollment = \App\Models\CoursesEnrollment::with(['payments', 'student', 'course'])->find($id);
        if (!$enrollment) {
            return response()->json([
                'success' => false,
                'message' => 'Enrollment not found.',
            ], 404);
        }

        try {
            DB::transaction(function () use ($enrollment, $request) {
                $now = now();
                $hadPriorSuccessfulPayment = $enrollment->payments()->where('status', 'successful')->exists();
                $permanentCode = \App\Models\CoursesEnrollment::generatePermanentCode($enrollment->id);

                $enrollment->update([
                    'enrollment_code' => $permanentCode,
                    'status' => 'active',
                    'paid_at' => $now,
                    'expires_at' => null,
                    'termination_reason' => null,
                ]);

                // Find pending or initiated payment
                $payment = $enrollment->payments()->whereIn('status', ['pending', 'initiated'])->latest()->first();
                $isRenewal = $hadPriorSuccessfulPayment;

                if ($payment) {
                    $meta = $payment->meta ?? [];
                    $bankTransfer = $meta['bank_transfer'] ?? [];
                    $isRenewal = $isRenewal || !empty($bankTransfer['is_renewal']);

                    $payment->update([
                        'status' => 'successful',
                        'paid_at' => $now,
                        'meta' => array_merge($meta, [
                            'bank_transfer' => array_merge($bankTransfer, [
                                'review' => [
                                    'action' => 'approved',
                                    'by_staff_id' => $request->user()->id,
                                    'reason' => 'Approved by administrator via student profile modal.',
                                    'at' => $now->toIso8601String(),
                                ],
                            ]),
                        ]),
                    ]);
                }

                $subjectSourcePayment = $payment ?? $enrollment->payments()->latest('id')->first();
                $this->syncSubjectsOnApproval(
                    $enrollment,
                    $subjectSourcePayment,
                    app(SubjectEnrollmentSyncService::class),
                    $isRenewal
                );
            });

            return response()->json([
                'success' => true,
                'message' => 'Enrollment approved and student subjects activated successfully.',
                'enrollment' => $enrollment->fresh(['course', 'student', 'payments', 'subjects.subject']),
            ]);
        } catch (\Throwable $e) {
            report($e);
            return response()->json([
                'success' => false,
                'message' => 'Failed to approve enrollment: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Activate or restore approved subjects from payment metadata while blocking >4 JAMB catalogue fallback.
     */
    protected function syncSubjectsOnApproval(
        CoursesEnrollment $enrollment,
        ?Payment $payment,
        SubjectEnrollmentSyncService $syncService,
        bool $isRenewal
    ): void {
        $enrollment->loadMissing('course');
        $savedSubjectIds = [];

        if ($payment) {
            $extracted = $syncService->extractPaymentSubjectData($payment, (int) $enrollment->student_id, (int) $enrollment->course_id);
            $rawSubjects = $extracted['raw_subjects'] ?? data_get($payment->meta ?? [], 'bank_transfer.subjects', []);
            if (is_array($rawSubjects) && !empty($rawSubjects)) {
                $savedSubjectIds = $syncService->resolveSubjectIds($rawSubjects);
            } elseif (!empty($extracted['ids'])) {
                $savedSubjectIds = $extracted['ids'];
            }
        }

        if (!empty($savedSubjectIds)) {
            if ($syncService->isJambCourse($enrollment->course, $enrollment) && count($savedSubjectIds) > SubjectEnrollmentSyncService::JAMB_MAX_SUBJECTS) {
                Log::warning('Truncating oversized subject list on JAMB approval', [
                    'enrollment_id' => $enrollment->id,
                    'payment_id' => $payment?->id,
                    'count' => count($savedSubjectIds),
                ]);
                $savedSubjectIds = array_slice($savedSubjectIds, 0, SubjectEnrollmentSyncService::JAMB_MAX_SUBJECTS);
            }
            $syncService->syncEnrollmentSubjects($enrollment, $savedSubjectIds, pruneExtras: !$isRenewal);
            return;
        }

        $restoredCount = SubjectsEnrollment::withTrashed()
            ->where('course_enrollment_id', $enrollment->id)
            ->where('student_id', $enrollment->student_id)
            ->restore();

        if ($restoredCount > 0 || SubjectsEnrollment::where('course_enrollment_id', $enrollment->id)->exists()) {
            return;
        }

        $previousSubjectIds = SubjectsEnrollment::where('student_id', $enrollment->student_id)
            ->whereHas('courseEnrollment', fn ($q) => $q->where('course_id', $enrollment->course_id))
            ->pluck('subject_id')
            ->unique()
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        if (!empty($previousSubjectIds)) {
            $syncService->syncEnrollmentSubjects($enrollment, $previousSubjectIds, pruneExtras: false);
            return;
        }

        $queryCourseId = in_array((int) $enrollment->course_id, [2, 3, 4], true) ? 4 : $enrollment->course_id;
        $defaultSubjects = Subject::whereHas('courses', function ($cq) use ($queryCourseId) {
            $cq->where('courses.id', $queryCourseId);
        })->where('status', 'active')->get();

        if ($syncService->shouldSkipDefaultCatalogueFallback($enrollment->course, $enrollment, $defaultSubjects)) {
            Log::warning('Skipped default subject catalogue fallback for JAMB approval without saved subjects', [
                'enrollment_id' => $enrollment->id,
                'payment_id' => $payment?->id,
                'catalogue_count' => $defaultSubjects->count(),
            ]);
            if ($payment) {
                $meta = $payment->meta ?? [];
                $meta['needs_subject_selection'] = true;
                $payment->update(['meta' => $meta]);
            }
            return;
        }

        $syncService->syncEnrollmentSubjects($enrollment, $defaultSubjects->pluck('id')->all(), pruneExtras: false);
    }
}

