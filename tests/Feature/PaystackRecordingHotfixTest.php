<?php

use App\Models\Course;
use App\Models\CoursesEnrollment;
use App\Models\Payment;
use App\Models\Student;
use App\Models\Subject;
use App\Models\SubjectsEnrollment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['services.paystack.secret_key' => 'local-fixture-signing-key']);
    Http::preventStrayRequests();
    Mail::fake();
    Notification::fake();
    $this->student = Student::create([
        'firstname' => 'Synthetic', 'surname' => 'Student',
        'email' => 'student-paystack-fixture@example.test', 'tel' => '08090001302',
        'password' => Hash::make('test-only-password'), 'gender' => 'male',
        'profile_picture' => 'default.png', 'location' => 'Lagos', 'address' => 'Fixture', 'department' => 'science',
    ]);
    $this->course = Course::create([
        'title' => 'JAMB', 'slug' => 'jamb-paystack-fixture', 'banner' => 'jamb.png',
        'description' => 'Fixture', 'price' => 8000, 'status' => 'active',
    ]);
    $this->subject = Subject::create([
        'name' => 'English', 'banner' => 'english.png', 'description' => 'Fixture',
        'status' => 'active', 'departments' => ['science'],
    ]);
    $this->subject->courses()->attach($this->course->id);
    $this->enrollment = CoursesEnrollment::create([
        'student_id' => $this->student->id, 'course_id' => $this->course->id,
        'enrollment_code' => 'TMP-PAYSTACK-TEST', 'status' => 'pending', 'billing_cycle' => 'monthly',
        'cost' => 8000, 'start_date' => now(), 'end_date' => now()->addMonth(),
    ]);
    $this->event = [
        'event' => 'charge.success',
        'data' => [
            'reference' => 'LOCAL-FIXTURE-001',
            'channel' => 'bank_transfer',
            'status' => 'success',
            'currency' => 'NGN',
            'amount' => 800000,
            'paid_at' => now()->utc()->toIso8601String(),
            'customer' => ['email' => $this->student->email],
            'metadata' => [
                'type' => 'student_enrollment',
                'student_id' => $this->student->id,
                'courses' => [['course_id' => $this->course->id, 'billing_cycle' => 'monthly', 'price' => 8000]],
            ],
        ],
    ];
});

function sendPaystackRecordingFixture($test, array $event, bool $valid = true)
{
    $raw = json_encode($event, JSON_THROW_ON_ERROR);
    $signature = hash_hmac('sha512', $raw, $valid ? 'local-fixture-signing-key' : 'different-fixture-key');
    return $test->call('POST', '/api/paystack/webhook', [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_PAYSTACK_SIGNATURE' => $signature,
    ], $raw);
}

it('records a signed successful charge with the correct local method and default subject even when the selection is absent', function (string $channel, string $method) {
    $event = $this->event;
    $event['data']['channel'] = $channel;
    sendPaystackRecordingFixture($this, $event)->assertOk();
    $payment = Payment::where('gateway_reference', 'LOCAL-FIXTURE-001')->sole();
    expect($payment->payment_method)->toBe($method);
    expect($payment->gateway)->toBe('paystack');
    expect($payment->meta['paystack_channel'])->toBe($channel);
    expect($payment->status)->toBe('successful');
    expect($payment->amount)->toBe('8000.00');
    expect($payment->course_enrollment_id)->toBe($this->enrollment->id);
    expect($this->enrollment->fresh()->status)->toBe('active');
    expect(SubjectsEnrollment::where('course_enrollment_id', $this->enrollment->id)->sole()->subject_id)->toBe($this->subject->id);
    $expiry = $this->enrollment->fresh()->end_date;
    sendPaystackRecordingFixture($this, $event)->assertOk();
    expect(Payment::count())->toBe(1);
    expect($this->enrollment->fresh()->end_date->eq($expiry))->toBeTrue();
})->with([
    'Pay with Transfer' => ['bank_transfer', 'bank_transfer'],
    'Pay with Bank' => ['bank', 'bank_transfer'],
    'USSD' => ['ussd', 'ussd'],
    'OPay' => ['opay', 'wallet'],
    'Mobile money' => ['mobile_money', 'wallet'],
    'Card' => ['card', 'card'],
]);

it('ignores outgoing transfers and rejects unsigned or incomplete charges without granting access', function () {
    sendPaystackRecordingFixture($this, $this->event, false)->assertBadRequest();
    $outgoing = $this->event;
    $outgoing['event'] = 'transfer.success';
    sendPaystackRecordingFixture($this, $outgoing)->assertOk();
    $ongoing = $this->event;
    $ongoing['data']['status'] = 'ongoing';
    sendPaystackRecordingFixture($this, $ongoing)->assertBadRequest();
    $foreign = $this->event;
    $foreign['data']['currency'] = 'USD';
    sendPaystackRecordingFixture($this, $foreign)->assertBadRequest();
    expect(Payment::count())->toBe(0);
    expect($this->enrollment->fresh()->status)->toBe('pending');
});

it('does not guess the method for an unknown channel or expose errors to the provider', function () {
    $event = $this->event;
    $event['data']['channel'] = 'unrecognized-fixture';
    sendPaystackRecordingFixture($this, $event)->assertStatus(500)
        ->assertExactJson(['message' => 'Error recording payment.']);
    expect(Payment::count())->toBe(0);
    expect($this->enrollment->fresh()->status)->toBe('pending');
    expect(SubjectsEnrollment::count())->toBe(0);
});

it('records a guardian checkout against the linked student from provider metadata', function () {
    $event = $this->event;
    $event['data']['channel'] = 'bank';
    $event['data']['customer']['email'] = 'guardian-paystack-fixture@example.test';
    $event['data']['metadata'] = json_encode([
        'type' => 'guardian_enrollment',
        'students' => [[
            'student_id' => $this->student->id,
            'courses' => [['course_id' => $this->course->id, 'billing_cycle' => 'monthly', 'price' => 8000]],
        ]],
    ], JSON_THROW_ON_ERROR);
    sendPaystackRecordingFixture($this, $event)->assertOk();
    $payment = Payment::where('gateway_reference', 'LOCAL-FIXTURE-001')->sole();
    expect($payment->student_id)->toBe($this->student->id);
    expect($payment->course_enrollment_id)->toBe($this->enrollment->id);
    expect($payment->payment_method)->toBe('bank_transfer');
});

it('persists selected JAMB subjects at Paystack initiation and restores exact subjects when gateway metadata is stripped', function () {
    $jambSubjects = [$this->subject->id];
    foreach (['Mathematics', 'Physics', 'Chemistry', 'Biology', 'Economics'] as $name) {
        $s = Subject::create([
            'name' => $name, 'banner' => 's.png', 'description' => 'Fixture',
            'status' => 'active', 'departments' => ['science'],
        ]);
        $s->courses()->attach($this->course->id);
        $jambSubjects[] = (int) $s->id;
    }

    $chosenFour = [$jambSubjects[0], $jambSubjects[1], $jambSubjects[3], $jambSubjects[4]];

    $this->postJson('/api/payments/paystack/initiate', [
        'reference' => 'PS-INIT-4001',
        'type' => 'student_enrollment',
        'student_id' => $this->student->id,
        'courses' => [[
            'course_id' => $this->course->id,
            'course_enrollment_id' => $this->enrollment->id,
            'billing_cycle' => 'monthly',
            'price' => 8000,
            'subjects' => $chosenFour,
        ]],
    ])->assertStatus(201)->assertJsonPath('reference', 'PS-INIT-4001');

    // Abandoned Paystack initiation must NOT pollute student myPayments or mark student pending_approval
    $studentHeaders = ['Authorization' => 'Bearer ' . $this->student->createToken('stu')->plainTextToken];
    $this->getJson('/api/students/payments', $studentHeaders)
        ->assertOk()
        ->assertJsonCount(0, 'payments');

    $admin = \App\Models\Staff::create([
        'staff_id' => 'TC-PS-ADMIN', 'firstname' => 'Admin', 'surname' => 'Pay',
        'email' => 'ps-admin@example.test', 'tel' => '08090001999',
        'password' => Hash::make('test-only'), 'gender' => 'male',
        'profile_picture' => 'default.png', 'location' => 'Lagos', 'address' => 'Fixture', 'role' => 'admin',
    ]);
    $adminHeaders = ['Authorization' => 'Bearer ' . $admin->createToken('adm')->plainTextToken];
    $studentRows = $this->getJson('/api/admin/students/all', $adminHeaders)->assertOk()->json('students');
    $targetStudentRow = collect($studentRows)->firstWhere('id', $this->student->id);
    expect($targetStudentRow['enrollment_status'])->toBe('pending_approval');
    $this->enrollment->update(['status' => 'cancelled']);
    $studentRowsAfter = $this->getJson('/api/admin/students/all', $adminHeaders)->assertOk()->json('students');
    expect(collect($studentRowsAfter)->firstWhere('id', $this->student->id)['enrollment_status'])->toBe('inactive');
    $this->enrollment->update(['status' => 'pending']);

    // Webhook fires with NO metadata whatsoever
    $webhook = [
        'event' => 'charge.success',
        'data' => [
            'reference' => 'PS-INIT-4001',
            'channel' => 'bank_transfer',
            'status' => 'success',
            'currency' => 'NGN',
            'amount' => 800000,
            'paid_at' => now()->utc()->toIso8601String(),
            'customer' => ['email' => 'different-email@example.test'],
            'metadata' => null,
        ],
    ];
    sendPaystackRecordingFixture($this, $webhook)->assertOk();

    $payment = Payment::where('gateway_reference', 'PS-INIT-4001')->sole();
    expect($payment->status)->toBe('successful');
    expect($payment->payment_method)->toBe('bank_transfer');
    expect($payment->meta['selected_subjects'])->toBe($chosenFour);
    expect($this->enrollment->fresh()->status)->toBe('active');
    expect(SubjectsEnrollment::where('course_enrollment_id', $this->enrollment->id)->orderBy('subject_id')->pluck('subject_id')->map(fn ($id) => (int) $id)->all())
        ->toBe($chosenFour);
});

it('enforces JAMB max 4 cap across initiation/enrollment endpoints and blocks >4 catalogue fallback without dropping Paystack payment', function () {
    $jambSubjects = [$this->subject->id];
    foreach (['Mathematics', 'Physics', 'Chemistry', 'Biology', 'Geography'] as $name) {
        $s = Subject::create([
            'name' => $name, 'banner' => 's.png', 'description' => 'Fixture',
            'status' => 'active', 'departments' => ['science'],
        ]);
        $s->courses()->attach($this->course->id);
        $jambSubjects[] = (int) $s->id;
    }

    // 1. Reject >4 on Paystack initiation
    $this->postJson('/api/payments/paystack/initiate', [
        'student_id' => $this->student->id,
        'course_id' => $this->course->id,
        'subjects' => array_slice($jambSubjects, 0, 5),
    ])->assertStatus(422);

    // 2. Reject >4 on course enrollment & enforce max 4 on direct subjectEnroll
    $this->student->forceFill(['email_verified_at' => now()])->save();
    $this->postJson('/api/course/enrollment', [
        'student_id' => $this->student->id,
        'course_id' => $this->course->id,
        'billing_cycle' => 'monthly',
        'subjects' => array_slice($jambSubjects, 0, 5),
    ])->assertStatus(422);

    foreach (array_slice($jambSubjects, 0, 4) as $sid) {
        $this->postJson('/api/subject/enrollment', [
            'course_enrollment_id' => $this->enrollment->id,
            'student_id' => $this->student->id,
            'subject_id' => $sid,
        ])->assertStatus(201);
    }
    $this->postJson('/api/subject/enrollment', [
        'course_enrollment_id' => $this->enrollment->id,
        'student_id' => $this->student->id,
        'subject_id' => $jambSubjects[4],
    ])->assertStatus(422);

    // 3. Uninitiated Paystack webhook with empty subjects and >4 catalogue never attaches 6 subjects but still records payment
    SubjectsEnrollment::where('course_enrollment_id', $this->enrollment->id)->forceDelete();
    $event = $this->event;
    $event['data']['reference'] = 'PS-EMPTY-NO-FALLBACK-001';
    sendPaystackRecordingFixture($this, $event)->assertOk();

    $payment = Payment::where('gateway_reference', 'PS-EMPTY-NO-FALLBACK-001')->sole();
    expect($payment->status)->toBe('successful');
    expect($payment->meta['needs_subject_selection'] ?? false)->toBeTrue();
    expect($this->enrollment->fresh()->status)->toBe('active');
    expect(SubjectsEnrollment::where('course_enrollment_id', $this->enrollment->id)->count())->toBe(0);
});

it('restores guardian multi-ward Paystack subjects when webhook strips all metadata and guards bank transfer approval fallback', function () {
    $jambSubjects = [$this->subject->id];
    foreach (['Mathematics', 'Physics', 'Chemistry', 'Biology', 'Literature'] as $name) {
        $s = Subject::create([
            'name' => $name, 'banner' => 's.png', 'description' => 'Fixture',
            'status' => 'active', 'departments' => ['science'],
        ]);
        $s->courses()->attach($this->course->id);
        $jambSubjects[] = (int) $s->id;
    }

    $wardTwo = Student::create([
        'firstname' => 'Ward', 'surname' => 'Two',
        'email' => 'ward-two-fixture@example.test', 'tel' => '08090001388',
        'password' => Hash::make('test-only-password'), 'gender' => 'female',
        'profile_picture' => 'default.png', 'location' => 'Lagos', 'address' => 'Fixture', 'department' => 'science',
    ]);

    $wardOneSubs = [$jambSubjects[0], $jambSubjects[1], $jambSubjects[2], $jambSubjects[3]];
    $wardTwoSubs = [$jambSubjects[0], $jambSubjects[1], $jambSubjects[4], $jambSubjects[5]];

    $this->postJson('/api/payments/paystack/initiate', [
        'reference' => 'PS-GUARDIAN-STRIP-001',
        'type' => 'guardian_enrollment',
        'students' => [
            [
                'student_id' => $this->student->id,
                'courses' => [[
                    'course_id' => $this->course->id,
                    'course_enrollment_id' => $this->enrollment->id,
                    'billing_cycle' => 'monthly',
                    'price' => 8000,
                    'subjects' => $wardOneSubs,
                ]],
            ],
            [
                'student_id' => $wardTwo->id,
                'courses' => [[
                    'course_id' => $this->course->id,
                    'billing_cycle' => 'monthly',
                    'price' => 8000,
                    'subjects' => $wardTwoSubs,
                ]],
            ],
        ],
    ])->assertStatus(201)->assertJsonPath('reference', 'PS-GUARDIAN-STRIP-001');

    // Webhook arrives with zero metadata and unknown customer email
    $webhook = [
        'event' => 'charge.success',
        'data' => [
            'reference' => 'PS-GUARDIAN-STRIP-001',
            'channel' => 'card',
            'status' => 'success',
            'currency' => 'NGN',
            'amount' => 1600000,
            'paid_at' => now()->utc()->toIso8601String(),
            'customer' => ['email' => 'stripped-guardian@example.test'],
            'metadata' => '',
        ],
    ];
    sendPaystackRecordingFixture($this, $webhook)->assertOk();

    $wardTwoEnrollment = CoursesEnrollment::where('student_id', $wardTwo->id)->where('course_id', $this->course->id)->sole();
    expect($this->enrollment->fresh()->status)->toBe('active');
    expect($wardTwoEnrollment->status)->toBe('active');
    expect(SubjectsEnrollment::where('course_enrollment_id', $this->enrollment->id)->orderBy('subject_id')->pluck('subject_id')->map(fn ($id) => (int) $id)->all())
        ->toBe($wardOneSubs);
    expect(SubjectsEnrollment::where('course_enrollment_id', $wardTwoEnrollment->id)->orderBy('subject_id')->pluck('subject_id')->map(fn ($id) => (int) $id)->all())
        ->toBe($wardTwoSubs);

    // Waived bank transfer approval without subjects must NOT fall back to 6 catalogue rows on JAMB
    $wardThree = Student::create([
        'firstname' => 'Scholar', 'surname' => 'Three',
        'email' => 'scholar-three@example.test', 'tel' => '08090001399',
        'password' => Hash::make('test-only-password'), 'gender' => 'female',
        'profile_picture' => 'default.png', 'location' => 'Lagos', 'address' => 'Fixture', 'department' => 'science',
    ]);
    $scholarEnrollment = CoursesEnrollment::create([
        'student_id' => $wardThree->id, 'course_id' => $this->course->id,
        'enrollment_code' => 'TMP-SCHOLAR', 'status' => 'pending', 'billing_cycle' => 'monthly',
        'cost' => 8000, 'start_date' => now(), 'end_date' => now()->addMonth(),
    ]);
    $bankPay = Payment::create([
        'student_id' => $wardThree->id, 'course_enrollment_id' => $scholarEnrollment->id,
        'amount' => 8000, 'currency' => 'NGN', 'payment_method' => 'bank_transfer', 'gateway' => 'bank',
        'gateway_reference' => 'BK-SCHOLAR-NO-SUBS', 'status' => 'pending', 'billing_cycle' => 'monthly',
        'meta' => ['bank_transfer' => ['claimed_paid_at' => now()->toIso8601String()]],
    ]);
    $admin = \App\Models\Staff::create([
        'staff_id' => 'TC-BT-ADMIN', 'firstname' => 'Admin', 'surname' => 'BT',
        'email' => 'bt-admin@example.test', 'tel' => '08090001977',
        'password' => Hash::make('test-only'), 'gender' => 'male',
        'profile_picture' => 'default.png', 'location' => 'Lagos', 'address' => 'Fixture', 'role' => 'admin',
    ]);
    $adminHeaders = ['Authorization' => 'Bearer ' . $admin->createToken('adm')->plainTextToken];

    $this->postJson("/api/admin/payments/{$bankPay->id}/bank-transfer/approve", [
        'is_waived' => true,
        'waiver_type' => 'scholarship',
        'waiver_reason' => 'Free scholarship grant verification',
    ], $adminHeaders)->assertOk();

    expect($scholarEnrollment->fresh()->status)->toBe('active');
    expect(SubjectsEnrollment::where('course_enrollment_id', $scholarEnrollment->id)->count())->toBe(0);
    expect($bankPay->fresh()->meta['needs_subject_selection'] ?? false)->toBeTrue();
});
