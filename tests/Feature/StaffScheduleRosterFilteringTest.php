<?php

use App\Models\Classes;
use App\Models\ClassSchedule;
use App\Models\ClassSession;
use App\Models\Course;
use App\Models\CoursesEnrollment;
use App\Models\Payment;
use App\Models\PrivateClassEnrollment;
use App\Models\Staff;
use App\Models\Student;
use App\Models\Subject;
use App\Models\SubjectsEnrollment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

function makeScheduleStaff(string $role = 'admin'): Staff
{
    static $seq = 1;
    $seq++;

    return Staff::create([
        'staff_id' => 'TC2612' . str_pad((string) $seq, 4, '0', STR_PAD_LEFT),
        'firstname' => 'Schedule',
        'surname' => ucfirst($role),
        'email' => "sched-{$role}-{$seq}@tutorialcenter.africa",
        'tel' => '0809100' . str_pad((string) $seq, 4, '0', STR_PAD_LEFT),
        'password' => Hash::make('password123'),
        'gender' => 'male',
        'profile_picture' => 'default.png',
        'location' => 'Lagos',
        'address' => '123 Tutorial Street',
        'role' => $role,
    ]);
}

function makeRosterStudent(string $firstname, string $email): Student
{
    static $seq = 1;
    $seq++;

    return Student::create([
        'firstname' => $firstname,
        'surname' => 'Learner',
        'email' => $email,
        'tel' => '0804' . str_pad((string) $seq, 7, '0', STR_PAD_LEFT),
        'password' => Hash::make('password123'),
        'gender' => 'female',
        'profile_picture' => 'default.png',
        'location' => 'Lagos',
        'address' => '123 Street',
        'department' => 'science',
    ]);
}

function makeRosterClass(Subject $subject, string $title, bool $isPrivate = false, ?Student $privateStudent = null): Classes
{
    $cls = Classes::create([
        'subject_id' => $subject->id,
        'title' => $title,
        'description' => $title,
        'status' => 'active',
        'is_private' => $isPrivate,
        'private_student_id' => $privateStudent?->id,
    ]);

    $sched = ClassSchedule::create([
        'class_id' => $cls->id,
        'day_of_week' => 'monday',
        'start_time' => '16:00:00',
        'end_time' => '17:30:00',
        'class_link' => 'https://zoom.us/j/999999',
    ]);

    ClassSession::create([
        'class_id' => $cls->id,
        'class_schedule_id' => $sched->id,
        'session_date' => now()->addDay()->toDateString(),
        'starts_at' => '16:00:00',
        'ends_at' => '17:30:00',
        'class_link' => 'https://zoom.us/j/999999',
        'status' => 'scheduled',
    ]);

    return $cls;
}

it('shows 0 enrolled students for schedules without active paid students and excludes unpaid, expired, and cancelled enrollments', function () {
    $jamb = Course::create([
        'title' => 'JAMB',
        'slug' => 'jamb',
        'banner' => 'jamb.png',
        'description' => 'JAMB',
        'price' => 10000,
        'status' => 'active',
    ]);

    $chemistry = Subject::create([
        'name' => 'Chemistry',
        'description' => 'Chemistry',
        'banner' => 'chem.png',
        'status' => 'active',
        'departments' => ['science'],
    ]);
    $biology = Subject::create([
        'name' => 'Biology',
        'description' => 'Biology',
        'banner' => 'bio.png',
        'status' => 'active',
        'departments' => ['science'],
    ]);
    $chemistry->courses()->attach([$jamb->id]);
    $biology->courses()->attach([$jamb->id]);

    $chemClass = makeRosterClass($chemistry, 'JAMB - Chemistry');
    $bioClass = makeRosterClass($biology, 'JAMB - Biology');

    // Active paid student ONLY in Chemistry
    $activeStudent = makeRosterStudent('Active', 'active-sched@example.com');
    $activeEnrollment = CoursesEnrollment::create([
        'enrollment_code' => 'ENR-2026-10001',
        'course_id' => $jamb->id,
        'student_id' => $activeStudent->id,
        'status' => 'active',
        'billing_cycle' => 'monthly',
        'cost' => 10000,
        'start_date' => now()->subDay(),
        'end_date' => now()->addMonth(),
        'paid_at' => now()->subDay(),
    ]);
    SubjectsEnrollment::create([
        'course_enrollment_id' => $activeEnrollment->id,
        'subject_id' => $chemistry->id,
        'student_id' => $activeStudent->id,
    ]);

    // Pending/unpaid student in Biology & Chemistry
    $unpaidStudent = makeRosterStudent('Unpaid', 'unpaid-sched@example.com');
    $unpaidEnrollment = CoursesEnrollment::create([
        'enrollment_code' => 'TMP-ENR-2026-10002',
        'course_id' => $jamb->id,
        'student_id' => $unpaidStudent->id,
        'status' => 'pending',
        'billing_cycle' => 'monthly',
        'cost' => 10000,
        'start_date' => now(),
        'end_date' => now()->addMonth(),
    ]);
    SubjectsEnrollment::create(['course_enrollment_id' => $unpaidEnrollment->id, 'subject_id' => $biology->id, 'student_id' => $unpaidStudent->id]);
    SubjectsEnrollment::create(['course_enrollment_id' => $unpaidEnrollment->id, 'subject_id' => $chemistry->id, 'student_id' => $unpaidStudent->id]);

    // Expired/inactive student in Biology
    $expiredStudent = makeRosterStudent('Expired', 'expired-sched@example.com');
    $expiredEnrollment = CoursesEnrollment::create([
        'enrollment_code' => 'ENR-2026-10003',
        'course_id' => $jamb->id,
        'student_id' => $expiredStudent->id,
        'status' => 'active',
        'billing_cycle' => 'monthly',
        'cost' => 10000,
        'start_date' => now()->subMonths(2),
        'end_date' => now()->subDay(),
        'paid_at' => now()->subMonths(2),
    ]);
    SubjectsEnrollment::create(['course_enrollment_id' => $expiredEnrollment->id, 'subject_id' => $biology->id, 'student_id' => $expiredStudent->id]);

    // Cancelled student in Biology
    $cancelledStudent = makeRosterStudent('Cancelled', 'cancelled-sched@example.com');
    $cancelledEnrollment = CoursesEnrollment::create([
        'enrollment_code' => 'ENR-2026-10004',
        'course_id' => $jamb->id,
        'student_id' => $cancelledStudent->id,
        'status' => 'cancelled',
        'billing_cycle' => 'monthly',
        'cost' => 10000,
        'start_date' => now()->subDay(),
        'end_date' => now()->addMonth(),
    ]);
    SubjectsEnrollment::create(['course_enrollment_id' => $cancelledEnrollment->id, 'subject_id' => $biology->id, 'student_id' => $cancelledStudent->id]);

    // Active status with failed payment and no paid_at in Biology
    $failedPayStudent = makeRosterStudent('FailedPay', 'failedpay-sched@example.com');
    $failedPayEnrollment = CoursesEnrollment::create([
        'enrollment_code' => 'TMP-ENR-2026-10005',
        'course_id' => $jamb->id,
        'student_id' => $failedPayStudent->id,
        'status' => 'active',
        'billing_cycle' => 'monthly',
        'cost' => 10000,
        'start_date' => now()->subDay(),
        'end_date' => now()->addMonth(),
    ]);
    Payment::create([
        'student_id' => $failedPayStudent->id,
        'course_enrollment_id' => $failedPayEnrollment->id,
        'amount' => 10000,
        'currency' => 'NGN',
        'payment_method' => 'card',
        'gateway' => 'paystack',
        'gateway_reference' => 'FAIL-10005',
        'status' => 'failed',
        'billing_cycle' => 'monthly',
    ]);
    SubjectsEnrollment::create(['course_enrollment_id' => $failedPayEnrollment->id, 'subject_id' => $biology->id, 'student_id' => $failedPayStudent->id]);

    $admin = makeScheduleStaff('admin');
    $token = $admin->createToken('staff-token')->plainTextToken;

    $res = $this->withHeaders(['Authorization' => "Bearer {$token}"])
        ->getJson('/api/admin/classes/all');

    $res->assertOk();

    $classesById = collect($res->json('classes'))->keyBy('id');
    expect($classesById[$bioClass->id]['enrolled_count'])->toBe(0);
    expect($classesById[$bioClass->id]['enrolled_students'])->toBe([]);
    expect($classesById[$chemClass->id]['enrolled_count'])->toBe(1);
    expect(collect($classesById[$chemClass->id]['enrolled_students'])->pluck('id')->all())->toBe([$activeStudent->id]);

    $sessionsByClass = collect($res->json('sessions'))->keyBy('class_id');
    expect($sessionsByClass[$bioClass->id]['enrolled_count'])->toBe(0);
    expect($sessionsByClass[$bioClass->id]['enrolled_students'])->toBe([]);
    expect($sessionsByClass[$chemClass->id]['enrolled_count'])->toBe(1);
});

it('does not leak public or inactive students into private class schedules', function () {
    $jamb = Course::create([
        'title' => 'JAMB',
        'slug' => 'jamb',
        'banner' => 'jamb.png',
        'description' => 'JAMB',
        'price' => 10000,
        'status' => 'active',
    ]);

    $physics = Subject::create([
        'name' => 'Physics',
        'description' => 'Physics',
        'banner' => 'phys.png',
        'status' => 'active',
        'departments' => ['science'],
    ]);
    $physics->courses()->attach([$jamb->id]);

    $publicStudent = makeRosterStudent('Public', 'public-phys@example.com');
    $pubEnrollment = CoursesEnrollment::create([
        'enrollment_code' => 'ENR-2026-20001',
        'course_id' => $jamb->id,
        'student_id' => $publicStudent->id,
        'status' => 'active',
        'billing_cycle' => 'monthly',
        'cost' => 10000,
        'start_date' => now()->subDay(),
        'end_date' => now()->addMonth(),
        'paid_at' => now()->subDay(),
    ]);
    SubjectsEnrollment::create(['course_enrollment_id' => $pubEnrollment->id, 'subject_id' => $physics->id, 'student_id' => $publicStudent->id]);

    $privateNoStudent = makeRosterClass($physics, '1-on-1 Empty Physics', true, null);

    $inactivePrivStudent = makeRosterStudent('PrivInactive', 'priv-inactive@example.com');
    $privateCancelledClass = makeRosterClass($physics, '1-on-1 Cancelled Physics', true, $inactivePrivStudent);
    PrivateClassEnrollment::create([
        'class_id' => $privateCancelledClass->id,
        'student_id' => $inactivePrivStudent->id,
        'amount_paid' => 0,
        'currency' => 'NGN',
        'payment_reference' => 'PRIV-CANC-1',
        'payment_method' => 'bank_transfer',
        'session_quota' => 4,
        'sessions_completed' => 0,
        'starts_at' => now()->subDay()->toDateString(),
        'expires_at' => now()->addMonth()->toDateString(),
        'status' => 'cancelled',
    ]);

    $admin = makeScheduleStaff('admin');
    $token = $admin->createToken('staff-token')->plainTextToken;

    $res = $this->withHeaders(['Authorization' => "Bearer {$token}"])
        ->getJson('/api/admin/classes/all');

    $res->assertOk();

    $sessionsByClass = collect($res->json('sessions'))->keyBy('class_id');
    expect($sessionsByClass[$privateNoStudent->id]['enrolled_count'])->toBe(0);
    expect($sessionsByClass[$privateNoStudent->id]['enrolled_students'])->toBe([]);
    expect($sessionsByClass[$privateCancelledClass->id]['enrolled_count'])->toBe(0);
    expect($sessionsByClass[$privateCancelledClass->id]['enrolled_students'])->toBe([]);
});
