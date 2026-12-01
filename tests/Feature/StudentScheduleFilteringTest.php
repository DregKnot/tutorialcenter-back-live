<?php

use App\Models\Classes;
use App\Models\ClassSchedule;
use App\Models\ClassSession;
use App\Models\Course;
use App\Models\CoursesEnrollment;
use App\Models\Student;
use App\Models\Subject;
use App\Models\SubjectsEnrollment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

function makeTestCourses(): array
{
    $jamb = Course::create([
        'title' => 'JAMB',
        'slug' => 'jamb',
        'banner' => 'jamb.png',
        'description' => 'JAMB',
        'price' => 10000,
        'status' => 'active',
    ]);
    $waec = Course::create([
        'title' => 'WAEC',
        'slug' => 'waec',
        'banner' => 'waec.png',
        'description' => 'WAEC',
        'price' => 10000,
        'status' => 'active',
    ]);
    $neco = Course::create([
        'title' => 'NECO',
        'slug' => 'neco',
        'banner' => 'neco.png',
        'description' => 'NECO',
        'price' => 10000,
        'status' => 'active',
    ]);
    $gce = Course::create([
        'title' => 'GCE',
        'slug' => 'gce',
        'banner' => 'gce.png',
        'description' => 'GCE',
        'price' => 10000,
        'status' => 'active',
    ]);

    return compact('jamb', 'waec', 'neco', 'gce');
}

function makeTestStudent(string $email): Student
{
    return Student::create([
        'firstname' => 'Test',
        'surname' => 'Student',
        'email' => $email,
        'tel' => '0801' . rand(1000000, 9999999),
        'password' => Hash::make('password123'),
        'gender' => 'female',
        'profile_picture' => 'default.png',
        'location' => 'Lagos',
        'address' => '123 Street',
        'department' => 'science',
    ]);
}

function makeTestSubject(string $name, array $courseIds): Subject
{
    $subject = Subject::create([
        'name' => $name,
        'description' => "{$name} subject",
        'banner' => 'default-subject.png',
        'status' => 'active',
        'departments' => ['science'],
    ]);
    $subject->courses()->attach($courseIds);

    return $subject;
}

function makeClassWithSession(Subject $subject, string $title): Classes
{
    $cls = Classes::create([
        'subject_id' => $subject->id,
        'title' => $title,
        'description' => $title,
        'status' => 'active',
        'is_private' => false,
    ]);

    $sched = ClassSchedule::create([
        'class_id' => $cls->id,
        'day_of_week' => 'monday',
        'start_time' => '16:00:00',
        'end_time' => '17:30:00',
        'class_link' => 'https://zoom.us/j/123456',
    ]);

    ClassSession::create([
        'class_id' => $cls->id,
        'class_schedule_id' => $sched->id,
        'session_date' => now()->addDay()->toDateString(),
        'starts_at' => '16:00:00',
        'ends_at' => '17:30:00',
        'class_link' => 'https://zoom.us/j/123456',
        'status' => 'scheduled',
    ]);

    return $cls;
}

it('shows only active enrolled JAMB subjects to a JAMB-only student and excludes O-Level and unactivated enrollments', function () {
    $courses = makeTestCourses();

    $jambEng = makeTestSubject('Use Of English', [$courses['jamb']->id]);
    $jambBio = makeTestSubject('Biology', [$courses['jamb']->id]);

    // Shared subject across JAMB & O-Level (reproduces cross-course leak)
    $sharedChem = makeTestSubject('Chemistry', [$courses['jamb']->id, $courses['waec']->id, $courses['neco']->id, $courses['gce']->id]);
    $oLevelEng = makeTestSubject('English Language', [$courses['waec']->id, $courses['neco']->id, $courses['gce']->id]);
    $oLevelCivic = makeTestSubject('Civic Education', [$courses['waec']->id, $courses['neco']->id, $courses['gce']->id]);

    makeClassWithSession($jambEng, 'JAMB - Use Of English');
    makeClassWithSession($jambBio, 'JAMB - Biology'); // JAMB subject student did NOT register for
    makeClassWithSession($sharedChem, 'JAMB - Chemistry');
    makeClassWithSession($sharedChem, 'O-Levels - Chemistry');
    makeClassWithSession($oLevelEng, 'O-Levels - English Language');
    makeClassWithSession($oLevelCivic, 'O-Levels - Civic Education');

    $student = makeTestStudent('jamb-only@example.com');

    // Active JAMB enrollment with Use Of English + Chemistry ONLY
    $activeJamb = CoursesEnrollment::create([
        'enrollment_code' => 'ENR-2026-00001',
        'course_id' => $courses['jamb']->id,
        'student_id' => $student->id,
        'status' => 'active',
        'billing_cycle' => 'monthly',
        'cost' => 10000,
        'start_date' => now()->subDay(),
        'end_date' => now()->addMonth(),
    ]);
    SubjectsEnrollment::create([
        'course_enrollment_id' => $activeJamb->id,
        'subject_id' => $jambEng->id,
        'student_id' => $student->id,
    ]);
    SubjectsEnrollment::create([
        'course_enrollment_id' => $activeJamb->id,
        'subject_id' => $sharedChem->id,
        'student_id' => $student->id,
    ]);

    // Pending / unactivated WAEC enrollment with Civic Education + English Language
    $pendingWaec = CoursesEnrollment::create([
        'enrollment_code' => 'TMP-ENR-2026-00002',
        'course_id' => $courses['waec']->id,
        'student_id' => $student->id,
        'status' => 'pending',
        'billing_cycle' => 'monthly',
        'cost' => 10000,
        'start_date' => now(),
    ]);
    SubjectsEnrollment::create([
        'course_enrollment_id' => $pendingWaec->id,
        'subject_id' => $oLevelCivic->id,
        'student_id' => $student->id,
    ]);
    SubjectsEnrollment::create([
        'course_enrollment_id' => $pendingWaec->id,
        'subject_id' => $oLevelEng->id,
        'student_id' => $student->id,
    ]);

    $token = $student->createToken('student-test')->plainTextToken;
    $res = $this->withHeaders(['Authorization' => "Bearer {$token}"])
        ->getJson('/api/students/class/schedule?all=true');

    $res->assertOk();

    $sessionTitles = collect($res->json('sessions'))->pluck('title')->sort()->values()->all();
    $classTitles = collect($res->json('classes'))->pluck('title')->sort()->values()->all();

    expect($sessionTitles)->toBe(['JAMB - Chemistry', 'JAMB - Use Of English']);
    expect($classTitles)->toBe(['JAMB - Chemistry', 'JAMB - Use Of English']);
});

it('shows only enrolled O-Level subjects to an O-Level-only student and excludes JAMB and unregistered O-Level classes', function () {
    $courses = makeTestCourses();

    $jambEng = makeTestSubject('Use Of English', [$courses['jamb']->id]);
    $waecEng = makeTestSubject('English Language', [$courses['waec']->id, $courses['neco']->id, $courses['gce']->id]);
    $gceEng = makeTestSubject('English', [$courses['gce']->id]);
    $oLevelCivic = makeTestSubject('Civic Education', [$courses['waec']->id, $courses['neco']->id, $courses['gce']->id]);

    makeClassWithSession($jambEng, 'JAMB - Use Of English');
    makeClassWithSession($waecEng, 'O-Levels - English Language');
    makeClassWithSession($oLevelCivic, 'O-Levels - Civic Education');

    $student = makeTestStudent('gce-only@example.com');

    $activeGce = CoursesEnrollment::create([
        'enrollment_code' => 'ENR-2026-00003',
        'course_id' => $courses['gce']->id,
        'student_id' => $student->id,
        'status' => 'active',
        'billing_cycle' => 'monthly',
        'cost' => 10000,
        'start_date' => now()->subDay(),
        'end_date' => now()->addMonth(),
    ]);
    SubjectsEnrollment::create([
        'course_enrollment_id' => $activeGce->id,
        'subject_id' => $gceEng->id,
        'student_id' => $student->id,
    ]);

    $token = $student->createToken('student-test')->plainTextToken;
    $res = $this->withHeaders(['Authorization' => "Bearer {$token}"])
        ->getJson('/api/students/class/schedule?all=true');

    $res->assertOk();

    $sessionTitles = collect($res->json('sessions'))->pluck('title')->values()->all();
    $classTitles = collect($res->json('classes'))->pluck('title')->values()->all();

    expect($sessionTitles)->toBe(['O-Levels - English Language']);
    expect($classTitles)->toBe(['O-Levels - English Language']);
});
