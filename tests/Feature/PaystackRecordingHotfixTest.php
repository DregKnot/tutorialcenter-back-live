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
