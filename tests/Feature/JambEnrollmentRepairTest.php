<?php

use App\Models\Course;
use App\Models\CoursesEnrollment;
use App\Models\Payment;
use App\Models\Staff;
use App\Models\Student;
use App\Models\StudentSubjectChange;
use App\Models\Subject;
use App\Models\SubjectsEnrollment;

function repairFixture(): array
{
    $student = Student::create([
        'firstname' => 'Fixture', 'surname' => 'Student', 'email' => 'repair-student@example.test',
        'tel' => '08031000001', 'password' => bcrypt('fixture-only'), 'gender' => 'male',
        'profile_picture' => 'default.png', 'location' => 'Lagos', 'address' => 'Fixture',
        'department' => 'science',
    ]);
    $admin = Staff::create([
        'staff_id' => 'TC-FIXTURE-ADMIN', 'firstname' => 'Fixture', 'surname' => 'Admin',
        'email' => 'repair-admin@example.test', 'tel' => '08031000002',
        'password' => bcrypt('fixture-only'), 'gender' => 'male', 'profile_picture' => 'default.png',
        'location' => 'Lagos', 'address' => 'Fixture', 'role' => 'admin',
    ]);
    $other = Course::create([
        'title' => 'WAEC fixture', 'slug' => 'waec-fixture', 'banner' => 'waec.png',
        'description' => 'Fixture', 'status' => 'active', 'price' => 1000,
    ]);
    $jamb = Course::create([
        'title' => 'JAMB fixture', 'slug' => 'jamb-fixture', 'banner' => 'jamb.png',
        'description' => 'Fixture', 'status' => 'active', 'price' => 1000,
    ]);
    $makeEnrollment = fn ($course, $code) => CoursesEnrollment::create([
        'enrollment_code' => $code, 'course_id' => $course->id, 'student_id' => $student->id,
        'status' => 'active', 'billing_cycle' => 'monthly', 'cost' => 0,
        'start_date' => now()->subDays(2), 'end_date' => now()->addDays(27),
    ]);
    $enrollment = $makeEnrollment($jamb, 'ENR-REPAIR-JAMB');
    $waec = $makeEnrollment($other, 'ENR-REPAIR-WAEC');
    $ids = [];
    for ($i = 1; $i <= 25; $i++) {
        $subject = Subject::create([
            'name' => "Repair subject {$i}", 'description' => 'Fixture',
            'banner' => 'subject.png', 'status' => 'active', 'departments' => ['science'],
        ]);
        $subject->courses()->attach($jamb->id);
        $ids[] = (int) $subject->id;
        SubjectsEnrollment::create([
            'student_id' => $student->id, 'course_enrollment_id' => $enrollment->id,
            'subject_id' => $subject->id, 'progress' => 20.5,
        ]);
    }
    SubjectsEnrollment::create([
        'student_id' => $student->id, 'course_enrollment_id' => $waec->id,
        'subject_id' => $ids[24], 'progress' => 40,
    ]);
    $keep = [$ids[0], $ids[4], $ids[11], $ids[19]];
    $makePayment = fn ($linked, $reference, $subjectIds, $renewal = false) => Payment::create([
        'student_id' => $student->id, 'course_enrollment_id' => $linked->id,
        'amount' => 0, 'currency' => 'NGN', 'payment_method' => 'bank_transfer',
        'gateway_reference' => $reference, 'status' => 'successful', 'billing_cycle' => 'monthly',
        'paid_at' => now()->subDays(2), 'meta' => [
            'is_waived' => true,
            'bank_transfer' => ['subjects' => $subjectIds, 'is_renewal' => $renewal],
        ],
    ]);
    $payment = $makePayment($enrollment, 'FIXTURE-WAIVER-JAMB', $keep);
    $makePayment($waec, 'FIXTURE-WAIVER-WAEC', [$ids[24]]);
    $makePayment($enrollment, 'FIXTURE-RENEWAL', [$ids[24]], true);
    $route = "/api/admin/students/{$student->id}/enrollments/{$enrollment->id}/jamb-repair";
    $headers = ['Authorization' => 'Bearer '.$admin->createToken('repair-fixture')->plainTextToken];

    return compact('student', 'admin', 'enrollment', 'waec', 'payment', 'ids', 'keep', 'route', 'headers', 'makePayment');
}

beforeEach(function () {
    // No production migrations or database access, including accidental test execution.
    if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:') {
        $this->markTestSkipped('This suite requires a disposable in-memory SQLite database.');
    }
    config(['app.key' => 'base64:'.base64_encode(str_repeat('f', 32))]);
    $this->artisan('migrate:fresh', ['--database' => 'sqlite', '--force' => true])->assertExitCode(0);
});

it('repairs the exact JAMB enrollment from the linked registration payment without touching other data', function () {
    $f = repairFixture();
    $before = $f['payment']->fresh()->getAttributes();
    $preview = $this->getJson($f['route'].'/preview', $f['headers'])
        ->assertOk()->assertJsonCount(21, 'remove')
        ->assertJsonPath('payment.reference', 'FIXTURE-WAIVER-JAMB')
        ->assertJsonPath('payment.selected_subject_ids', $f['keep']);
    expect($f['enrollment']->subjects()->count())->toBe(25);
    $payload = ['preview_token' => $preview->json('preview_token'), 'confirm' => true];
    $this->postJson($f['route'].'/apply', $payload, $f['headers'])
        ->assertOk()->assertJsonPath('remaining_count', 4)->assertJsonPath('removed_count', 21);
    expect($f['enrollment']->subjects()->orderBy('subject_id')->pluck('subject_id')->map(fn ($id) => (int) $id)->all())->toBe($f['keep']);
    expect((float) $f['enrollment']->subjects()->first()->progress)->toBe(20.5);
    expect($f['waec']->subjects()->count())->toBe(1);
    expect($f['payment']->fresh()->getAttributes())->toBe($before);
    expect(StudentSubjectChange::where('course_enrollment_id', $f['enrollment']->id)->count())->toBe(21);
    expect(StudentSubjectChange::where('student_id', $f['student']->id)->whereNull('acknowledged_at')->count())->toBe(0);
    $this->postJson($f['route'].'/apply', $payload, $f['headers'])->assertStatus(409);
    expect(StudentSubjectChange::count())->toBe(21);
});

it('rejects conflicting or missing payment evidence and does not delete subjects', function () {
    $f = repairFixture();
    $conflict = ($f['makePayment'])($f['enrollment'], 'FIXTURE-CONFLICT', [$f['ids'][22]]);
    $this->getJson($f['route'].'/preview', $f['headers'])->assertStatus(409);
    $conflict->delete();
    $f['payment']->delete();
    $this->getJson($f['route'].'/preview', $f['headers'])->assertStatus(409);
    expect($f['enrollment']->subjects()->count())->toBe(25);
});

it('refuses a stale preview and rejects a non-admin preview', function () {
    $f = repairFixture();
    $preview = $this->getJson($f['route'].'/preview', $f['headers'])->assertOk();
    $f['enrollment']->subjects()->where('subject_id', $f['ids'][24])->firstOrFail()->delete();
    $this->postJson($f['route'].'/apply', [
        'preview_token' => $preview->json('preview_token'), 'confirm' => true,
    ], $f['headers'])->assertStatus(409);
    expect($f['enrollment']->subjects()->count())->toBe(24);
    expect(StudentSubjectChange::count())->toBe(0);
    $f['admin']->update(['role' => 'moderator']);
    $this->app['auth']->forgetGuards();
    $this->getJson($f['route'].'/preview', $f['headers'])->assertForbidden();
});

it('repairs a Paystack-paid JAMB enrollment (including Paystack bank transfer channel) from paystack metadata', function () {
    $f = repairFixture();
    $f['payment']->delete();

    $paystackKeep = [$f['ids'][1], $f['ids'][5], $f['ids'][9], $f['ids'][14]];
    Payment::create([
        'student_id' => $f['student']->id,
        'course_enrollment_id' => $f['enrollment']->id,
        'amount' => 8000,
        'currency' => 'NGN',
        'payment_method' => 'bank_transfer',
        'gateway' => 'paystack',
        'gateway_reference' => 'PS-PAY-REPAIR-001',
        'status' => 'successful',
        'billing_cycle' => 'monthly',
        'paid_at' => now()->subDay(),
        'meta' => [
            'paystack_channel' => 'bank_transfer',
            'paystack' => [
                'channel' => 'bank_transfer',
                'metadata' => [
                    'type' => 'student_enrollment',
                    'student_id' => $f['student']->id,
                    'courses' => [[
                        'course_id' => $f['enrollment']->course_id,
                        'subjects' => $paystackKeep,
                    ]],
                ],
            ],
        ],
    ]);

    $preview = $this->getJson($f['route'].'/preview', $f['headers'])
        ->assertOk()
        ->assertJsonPath('payment.gateway', 'paystack')
        ->assertJsonPath('payment.source', 'paystack_metadata')
        ->assertJsonPath('payment.selected_subject_ids', $paystackKeep)
        ->assertJsonCount(21, 'remove');

    $this->postJson($f['route'].'/apply', [
        'preview_token' => $preview->json('preview_token'),
        'confirm' => true,
    ], $f['headers'])
        ->assertOk()
        ->assertJsonPath('remaining_count', 4)
        ->assertJsonPath('removed_count', 21);

    expect($f['enrollment']->subjects()->orderBy('subject_id')->pluck('subject_id')->map(fn ($id) => (int) $id)->all())
        ->toBe($paystackKeep);
});

it('supports audited manual resolution when Paystack dropped metadata and blocks conflicting bypass', function () {
    $f = repairFixture();
    // Conflict must still return 409 with manual_resolution_eligible=false and block manual-preview
    $conflict = ($f['makePayment'])($f['enrollment'], 'FIXTURE-CONFLICT', [$f['ids'][22]]);
    $this->getJson($f['route'].'/preview', $f['headers'])
        ->assertStatus(409)
        ->assertJsonPath('manual_resolution_eligible', false);
    $this->getJson($f['route'].'/manual-preview', $f['headers'])->assertStatus(409);

    // Replace payments with a Paystack charge whose metadata was stripped by Paystack
    $conflict->delete();
    $f['payment']->delete();
    $missingMetaPay = Payment::create([
        'student_id' => $f['student']->id,
        'course_enrollment_id' => $f['enrollment']->id,
        'amount' => 8000,
        'currency' => 'NGN',
        'payment_method' => 'card',
        'gateway' => 'paystack',
        'gateway_reference' => 'PS-MISSING-META-001',
        'status' => 'successful',
        'billing_cycle' => 'monthly',
        'paid_at' => now()->subDay(),
        'meta' => [
            'needs_subject_selection' => true,
            'paystack' => ['channel' => 'card', 'metadata' => null],
        ],
    ]);

    $this->getJson($f['route'].'/preview', $f['headers'])
        ->assertStatus(409)
        ->assertJsonPath('manual_resolution_eligible', true);

    $manualPreview = $this->getJson($f['route'].'/manual-preview', $f['headers'])
        ->assertOk()
        ->assertJsonCount(25, 'available_subjects');

    $manualPick = [$f['ids'][2], $f['ids'][6], $f['ids'][10], $f['ids'][18]];
    $this->postJson($f['route'].'/manual-apply', [
        'manual_token' => $manualPreview->json('manual_token'),
        'subject_ids' => $manualPick,
        'reason' => 'Student confirmed subjects on support ticket',
        'confirm' => true,
    ], $f['headers'])
        ->assertOk()
        ->assertJsonPath('remaining_count', 4)
        ->assertJsonPath('removed_count', 21);

    expect($f['enrollment']->subjects()->orderBy('subject_id')->pluck('subject_id')->map(fn ($id) => (int) $id)->all())
        ->toBe($manualPick);
    expect($missingMetaPay->fresh()->meta['selected_subjects'] ?? null)->toBe($manualPick);
    expect(array_key_exists('needs_subject_selection', $missingMetaPay->fresh()->meta ?? []))->toBeFalse();
    expect(StudentSubjectChange::where('course_enrollment_id', $f['enrollment']->id)->whereNull('acknowledged_at')->count())->toBe(0);

    // Zero-subject active JAMB enrollment (blocked fallback) can also be confirmed manually
    SubjectsEnrollment::where('course_enrollment_id', $f['enrollment']->id)->delete();
    $missingMetaPay->update(['meta' => ['needs_subject_selection' => true]]);
    $zeroPreview = $this->getJson($f['route'].'/manual-preview', $f['headers'])->assertOk();
    $this->postJson($f['route'].'/manual-apply', [
        'manual_token' => $zeroPreview->json('manual_token'),
        'subject_ids' => $f['keep'],
        'reason' => 'Assigned student chosen JAMB subjects',
        'confirm' => true,
    ], $f['headers'])
        ->assertOk()
        ->assertJsonPath('remaining_count', 4)
        ->assertJsonPath('added_count', 4);
    expect($f['enrollment']->subjects()->count())->toBe(4);
});
