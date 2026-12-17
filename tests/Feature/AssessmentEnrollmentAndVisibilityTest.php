<?php

use App\Models\Assessment;
use App\Models\AssessmentQuestion;
use App\Models\Classes;
use App\Models\ClassStaff;
use App\Models\Course;
use App\Models\CoursesEnrollment;
use App\Models\Payment;
use App\Models\Staff;
use App\Models\Student;
use App\Models\Subject;
use App\Models\SubjectsEnrollment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

function makeAssessmentStaff(): Staff
{
    static $seq = 1;
    $seq++;

    return Staff::create([
        'staff_id' => 'TC2613' . str_pad((string) $seq, 4, '0', STR_PAD_LEFT),
        'firstname' => 'Tutor',
        'surname' => 'Bench',
        'email' => "assess-tutor-{$seq}@tutorialcenter.africa",
        'tel' => '0809300' . str_pad((string) $seq, 4, '0', STR_PAD_LEFT),
        'password' => Hash::make('password123'),
        'gender' => 'female',
        'profile_picture' => 'default.png',
        'location' => 'Lagos',
        'address' => '123 Street',
        'role' => 'tutor',
    ]);
}

function makeAssessmentStudent(string $firstname): Student
{
    static $seq = 1;
    $seq++;

    return Student::create([
        'firstname' => $firstname,
        'surname' => 'Scholar',
        'email' => strtolower($firstname) . "-assess-{$seq}@example.test",
        'tel' => '0806' . str_pad((string) $seq, 7, '0', STR_PAD_LEFT),
        'password' => Hash::make('password123'),
        'gender' => 'male',
        'profile_picture' => 'default.png',
        'location' => 'Lagos',
        'address' => '123 Street',
        'department' => 'science',
    ]);
}

it('counts only active paid students in tutor assessment stats and lets O-Level NECO/GCE students see O-Levels assessments', function () {
    $waec = Course::create([
        'title' => 'WAEC',
        'slug' => 'waec-assess',
        'banner' => 'waec.png',
        'description' => 'WAEC',
        'price' => 10000,
        'status' => 'active',
    ]);
    $neco = Course::create([
        'title' => 'NECO',
        'slug' => 'neco-assess',
        'banner' => 'neco.png',
        'description' => 'NECO',
        'price' => 10000,
        'status' => 'active',
    ]);
    $jamb = Course::create([
        'title' => 'JAMB',
        'slug' => 'jamb-assess',
        'banner' => 'jamb.png',
        'description' => 'JAMB',
        'price' => 10000,
        'status' => 'active',
    ]);

    $waecEnglish = Subject::create([
        'name' => 'English Language',
        'description' => 'WAEC English Language',
        'banner' => 'eng.png',
        'status' => 'active',
        'departments' => ['science'],
    ]);
    $waecEnglish->courses()->attach([$waec->id]);

    $necoEnglish = Subject::create([
        'name' => 'English Language',
        'description' => 'NECO English Language',
        'banner' => 'eng2.png',
        'status' => 'active',
        'departments' => ['science'],
    ]);
    $necoEnglish->courses()->attach([$neco->id]);

    $jambEnglish = Subject::create([
        'name' => 'English',
        'description' => 'JAMB English',
        'banner' => 'eng3.png',
        'status' => 'active',
        'departments' => ['science'],
    ]);
    $jambEnglish->courses()->attach([$jamb->id]);

    $tutor = makeAssessmentStaff();
    $class = Classes::create([
        'subject_id' => $waecEnglish->id,
        'title' => 'O-Levels - English Language',
        'description' => 'Combined O-Level English',
        'status' => 'active',
        'is_private' => false,
    ]);
    ClassStaff::create(['class_id' => $class->id, 'staff_id' => $tutor->id, 'role' => 'lead']);

    $assessment = Assessment::create([
        'class_id' => $class->id,
        'subject_id' => $waecEnglish->id,
        'created_by' => $tutor->id,
        'title' => 'English Language - Parts of speech',
        'status' => Assessment::PUBLISHED,
        'opens_at' => now()->subHour(),
        'due_at' => now()->addDays(2),
        'total_marks' => 20,
        'pass_mark' => 20,
    ]);
    AssessmentQuestion::create([
        'assessment_id' => $assessment->id,
        'type' => 'mcq',
        'question' => 'Identify the noun.',
        'marks' => 20,
        'order' => 0,
    ]);

    // 1. Active paid WAEC student -> SHOULD count & see assessment
    $waecStudent = makeAssessmentStudent('ActiveWaec');
    $waecEnroll = CoursesEnrollment::create([
        'enrollment_code' => 'ENR-WAEC-1',
        'course_id' => $waec->id,
        'student_id' => $waecStudent->id,
        'status' => 'active',
        'billing_cycle' => 'monthly',
        'cost' => 10000,
        'start_date' => now()->subDay(),
        'end_date' => now()->addMonth(),
        'paid_at' => now()->subDay(),
    ]);
    SubjectsEnrollment::create(['course_enrollment_id' => $waecEnroll->id, 'subject_id' => $waecEnglish->id, 'student_id' => $waecStudent->id]);

    // 2. Active paid NECO student with duplicate English Language subject ID -> SHOULD count & see O-Levels assessment
    $necoStudent = makeAssessmentStudent('ActiveNeco');
    $necoEnroll = CoursesEnrollment::create([
        'enrollment_code' => 'ENR-NECO-1',
        'course_id' => $neco->id,
        'student_id' => $necoStudent->id,
        'status' => 'active',
        'billing_cycle' => 'monthly',
        'cost' => 10000,
        'start_date' => now()->subDay(),
        'end_date' => now()->addMonth(),
        'paid_at' => now()->subDay(),
    ]);
    SubjectsEnrollment::create(['course_enrollment_id' => $necoEnroll->id, 'subject_id' => $necoEnglish->id, 'student_id' => $necoStudent->id]);

    // 3. Pending/unpaid TMP-ENR student in WAEC -> MUST NOT count or see assessment
    $pendingStudent = makeAssessmentStudent('PendingWaec');
    $pendingEnroll = CoursesEnrollment::create([
        'enrollment_code' => 'TMP-ENR-WAEC-2',
        'course_id' => $waec->id,
        'student_id' => $pendingStudent->id,
        'status' => 'pending',
        'billing_cycle' => 'monthly',
        'cost' => 10000,
        'start_date' => now(),
    ]);
    SubjectsEnrollment::create(['course_enrollment_id' => $pendingEnroll->id, 'subject_id' => $waecEnglish->id, 'student_id' => $pendingStudent->id]);

    // 4. Expired WAEC student -> MUST NOT count or see assessment
    $expiredStudent = makeAssessmentStudent('ExpiredWaec');
    $expiredEnroll = CoursesEnrollment::create([
        'enrollment_code' => 'ENR-WAEC-3',
        'course_id' => $waec->id,
        'student_id' => $expiredStudent->id,
        'status' => 'active',
        'billing_cycle' => 'monthly',
        'cost' => 10000,
        'start_date' => now()->subMonths(2),
        'end_date' => now()->subDay(),
        'paid_at' => now()->subMonths(2),
    ]);
    SubjectsEnrollment::create(['course_enrollment_id' => $expiredEnroll->id, 'subject_id' => $waecEnglish->id, 'student_id' => $expiredStudent->id]);

    // 5. Failed payment active-flagged student -> MUST NOT count or see assessment
    $failedPayStudent = makeAssessmentStudent('FailedPay');
    $failedEnroll = CoursesEnrollment::create([
        'enrollment_code' => 'TMP-ENR-WAEC-4',
        'course_id' => $waec->id,
        'student_id' => $failedPayStudent->id,
        'status' => 'active',
        'billing_cycle' => 'monthly',
        'cost' => 10000,
        'start_date' => now()->subDay(),
        'end_date' => now()->addMonth(),
    ]);
    Payment::create([
        'student_id' => $failedPayStudent->id,
        'course_enrollment_id' => $failedEnroll->id,
        'amount' => 10000,
        'currency' => 'NGN',
        'payment_method' => 'card',
        'gateway' => 'paystack',
        'gateway_reference' => 'FAIL-ASSESS-4',
        'status' => 'failed',
        'billing_cycle' => 'monthly',
    ]);
    SubjectsEnrollment::create(['course_enrollment_id' => $failedEnroll->id, 'subject_id' => $waecEnglish->id, 'student_id' => $failedPayStudent->id]);

    // 6. Active paid JAMB student with English -> MUST NOT count toward O-Levels assessment or see it
    $jambStudent = makeAssessmentStudent('ActiveJamb');
    $jambEnroll = CoursesEnrollment::create([
        'enrollment_code' => 'ENR-JAMB-5',
        'course_id' => $jamb->id,
        'student_id' => $jambStudent->id,
        'status' => 'active',
        'billing_cycle' => 'monthly',
        'cost' => 10000,
        'start_date' => now()->subDay(),
        'end_date' => now()->addMonth(),
        'paid_at' => now()->subDay(),
    ]);
    SubjectsEnrollment::create(['course_enrollment_id' => $jambEnroll->id, 'subject_id' => $jambEnglish->id, 'student_id' => $jambStudent->id]);

    // Verify tutor assessment stats show ONLY the 2 active paid O-Level students
    $tutorToken = $tutor->createToken('staff-token')->plainTextToken;
    $tutorRes = $this->withHeaders(['Authorization' => "Bearer {$tutorToken}"])
        ->getJson('/api/tutor/assessments');
    $tutorRes->assertOk();
    $tutorAssessment = collect($tutorRes->json('assessments'))->firstWhere('id', $assessment->id);
    expect($tutorAssessment['stats']['total_students'])->toBe(2);

    // Active paid WAEC student sees it
    app('auth')->forgetGuards();
    $waecToken = $waecStudent->createToken('student-token')->plainTextToken;
    $waecList = $this->withHeaders(['Authorization' => "Bearer {$waecToken}"])->getJson('/api/students/assessments');
    $waecList->assertOk();
    expect(collect($waecList->json('assessments'))->pluck('id')->all())->toContain($assessment->id);

    // Active paid NECO student sees it and can open details!
    app('auth')->forgetGuards();
    $necoToken = $necoStudent->createToken('student-token')->plainTextToken;
    $necoList = $this->withHeaders(['Authorization' => "Bearer {$necoToken}"])->getJson('/api/students/assessments');
    $necoList->assertOk();
    expect(collect($necoList->json('assessments'))->pluck('id')->all())->toContain($assessment->id);
    $this->withHeaders(['Authorization' => "Bearer {$necoToken}"])
        ->getJson("/api/students/assessments/{$assessment->id}")
        ->assertOk()
        ->assertJsonPath('assessment.id', $assessment->id);

    // Unpaid, expired, failed-payment, and JAMB-only students do NOT see O-Levels English assessment
    foreach ([$pendingStudent, $expiredStudent, $failedPayStudent, $jambStudent] as $blockedStudent) {
        app('auth')->forgetGuards();
        $tok = $blockedStudent->createToken('student-token')->plainTextToken;
        $res = $this->withHeaders(['Authorization' => "Bearer {$tok}"])->getJson('/api/students/assessments');
        $res->assertOk();
        expect(collect($res->json('assessments'))->pluck('id')->all())->not->toContain($assessment->id);
    }
});
