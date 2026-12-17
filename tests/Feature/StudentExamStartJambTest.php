<?php

use App\Models\Course;
use App\Models\CoursesEnrollment;
use App\Models\ExamBody;
use App\Models\ExamYear;
use App\Models\Payment;
use App\Models\Student;
use App\Models\Subject;
use App\Models\SubjectsEnrollment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

function setupJambExamStudent(array $subjectNames): array
{
    static $seq = 1;
    $seq++;

    $student = Student::create([
        'firstname' => 'Chidi',
        'surname' => 'Okafor',
        'email' => "jamb-student-{$seq}@example.test",
        'tel' => '0803100' . str_pad((string) $seq, 4, '0', STR_PAD_LEFT),
        'password' => Hash::make('password123'),
        'gender' => 'male',
        'profile_picture' => 'default.png',
        'location' => 'Lagos',
        'address' => '10 Exam Road',
        'department' => 'science',
    ]);

    $course = Course::create([
        'title' => 'JAMB',
        'slug' => "jamb-{$seq}",
        'banner' => 'jamb.png',
        'description' => 'JAMB UTME',
        'price' => 5000,
        'status' => 'active',
    ]);

    $enrollment = CoursesEnrollment::create([
        'enrollment_code' => 'ENR-JAMB-' . str_pad((string) $seq, 4, '0', STR_PAD_LEFT),
        'student_id' => $student->id,
        'course_id' => $course->id,
        'status' => 'active',
        'billing_cycle' => 'monthly',
        'cost' => 5000,
        'start_date' => now()->subDays(5),
        'end_date' => now()->addDays(25),
    ]);

    Payment::create([
        'student_id' => $student->id,
        'course_enrollment_id' => $enrollment->id,
        'amount' => 5000,
        'currency' => 'NGN',
        'payment_method' => 'card',
        'gateway' => 'paystack',
        'gateway_reference' => 'TC-JAMB-' . $seq,
        'status' => 'successful',
        'billing_cycle' => 'monthly',
        'paid_at' => now()->subDays(5),
    ]);

    $examBody = ExamBody::create([
        'name' => "JAMB {$seq}",
        'slug' => "jamb-body-{$seq}",
        'course_id' => $course->id,
        'status' => 'active',
    ]);

    $examYearIds = [];
    foreach ($subjectNames as $name) {
        $subject = Subject::create([
            'name' => $name,
            'description' => $name,
            'banner' => 'subject.png',
            'status' => 'active',
            'departments' => ['science'],
        ]);

        SubjectsEnrollment::create([
            'course_enrollment_id' => $enrollment->id,
            'subject_id' => $subject->id,
            'student_id' => $student->id,
            'progress' => 0,
        ]);

        $examYear = ExamYear::create([
            'exam_body_id' => $examBody->id,
            'subject_id' => $subject->id,
            'year' => 2024,
            'status' => 'active',
        ]);

        $examYearIds[] = $examYear->id;
    }

    return [$student, $examYearIds];
}

it('starts JAMB practice for 4 registered subjects even without Use of English', function () {
    [$student, $examYearIds] = setupJambExamStudent([
        'Mathematics',
        'Biology',
        'Chemistry',
        'Agricultural Science',
    ]);

    $token = $student->createToken('test-token')->plainTextToken;

    $response = $this->withHeaders(['Authorization' => "Bearer {$token}"])
        ->postJson('/api/students/exams/start-jamb', [
            'exam_year_ids' => $examYearIds,
            'timer' => 120,
        ]);

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('attempt.is_jamb', true)
        ->assertJsonCount(4, 'attempt.exam_year_ids');
});

it('allows starting JAMB practice with 2 or 3 registered subjects and rejects empty or >4', function () {
    [$student, $examYearIds] = setupJambExamStudent(['Physics', 'Chemistry']);
    $token = $student->createToken('test-token')->plainTextToken;

    $twoResponse = $this->withHeaders(['Authorization' => "Bearer {$token}"])
        ->postJson('/api/students/exams/start-jamb', [
            'exam_year_ids' => $examYearIds,
            'timer' => 90,
        ]);

    $twoResponse->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonCount(2, 'attempt.exam_year_ids');

    $emptyResponse = $this->withHeaders(['Authorization' => "Bearer {$token}"])
        ->postJson('/api/students/exams/start-jamb', [
            'exam_year_ids' => [],
            'timer' => 90,
        ]);

    $emptyResponse->assertStatus(422);

    $tooManyResponse = $this->withHeaders(['Authorization' => "Bearer {$token}"])
        ->postJson('/api/students/exams/start-jamb', [
            'exam_year_ids' => array_merge($examYearIds, [$examYearIds[0], $examYearIds[1], $examYearIds[0]]),
            'timer' => 90,
        ]);

    $tooManyResponse->assertStatus(422);
});

it('returns available exams for duplicate same-name JAMB subject within active course enrollment while blocking unregistered subjects', function () {
    [$student, $examYearIds] = setupJambExamStudent(['Use Of English', 'Physics']);

    $course = Course::first();
    $examBody = ExamBody::first();

    $dupChemistryRegistered = Subject::create([
        'name' => 'Chemistry',
        'description' => 'JAMB Chemistry',
        'banner' => 'chem.png',
        'status' => 'active',
        'departments' => ['science'],
    ]);
    $activeEnrollment = CoursesEnrollment::where('student_id', $student->id)
        ->where('course_id', $course->id)
        ->first();
    SubjectsEnrollment::create([
        'course_enrollment_id' => $activeEnrollment->id,
        'subject_id' => $dupChemistryRegistered->id,
        'student_id' => $student->id,
        'progress' => 0,
    ]);

    $dupChemistryExamSubject = Subject::create([
        'name' => 'Chemistry',
        'description' => 'Duplicate Chemistry Subject Row',
        'banner' => 'chem2.png',
        'status' => 'active',
        'departments' => ['science'],
    ]);
    $dupChemistryYear = ExamYear::create([
        'exam_body_id' => $examBody->id,
        'subject_id' => $dupChemistryExamSubject->id,
        'year' => 2024,
        'status' => 'active',
    ]);

    $unregisteredMath = Subject::create([
        'name' => 'Mathematics',
        'description' => 'Not registered',
        'banner' => 'math.png',
        'status' => 'active',
        'departments' => ['science'],
    ]);
    $unregisteredMathYear = ExamYear::create([
        'exam_body_id' => $examBody->id,
        'subject_id' => $unregisteredMath->id,
        'year' => 2024,
        'status' => 'active',
    ]);

    $token = $student->createToken('test-token')->plainTextToken;
    $res = $this->withHeaders(['Authorization' => "Bearer {$token}"])
        ->getJson('/api/students/exams/available');

    $res->assertOk();
    $returnedIds = collect($res->json('data'))->pluck('id')->all();

    expect($returnedIds)->toContain(...$examYearIds);
    expect($returnedIds)->toContain($dupChemistryYear->id);
    expect($returnedIds)->not->toContain($unregisteredMathYear->id);
});
