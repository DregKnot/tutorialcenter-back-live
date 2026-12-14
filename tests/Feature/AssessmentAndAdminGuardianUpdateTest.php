<?php

use App\Models\Assessment;
use App\Models\AssessmentQuestion;
use App\Models\AssessmentSubmission;
use App\Models\Classes;
use App\Models\Course;
use App\Models\Guardian;
use App\Models\Staff;
use App\Models\Student;
use App\Models\Subject;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

function makeTestStaff(string $role = 'admin'): Staff
{
    static $seq = 100;
    $seq++;

    return Staff::create([
        'staff_id' => 'TC2612' . str_pad((string) $seq, 4, '0', STR_PAD_LEFT),
        'firstname' => 'Test',
        'surname' => ucfirst($role),
        'email' => "staff-{$role}-{$seq}@tutorialcenter.africa",
        'tel' => '0809200' . str_pad((string) $seq, 4, '0', STR_PAD_LEFT),
        'password' => Hash::make('password123'),
        'gender' => 'male',
        'profile_picture' => 'default.png',
        'location' => 'Lagos',
        'address' => '123 Tutorial Street',
        'role' => $role,
    ]);
}

function makeTestStudent(string $email = 'theory-student@example.test'): Student
{
    static $seq = 100;
    $seq++;

    return Student::create([
        'firstname' => 'Ada',
        'surname' => 'Learner',
        'email' => $email,
        'tel' => '0805' . str_pad((string) $seq, 7, '0', STR_PAD_LEFT),
        'password' => Hash::make('password123'),
        'gender' => 'female',
        'profile_picture' => 'default.png',
        'location' => 'Lagos',
        'address' => '123 Street',
        'department' => 'science',
    ]);
}

function makePublishedPrivateAssessment(Staff $tutor, Student $student): Assessment
{
    $course = Course::create([
        'title' => 'WAEC',
        'slug' => 'waec-' . $student->id,
        'banner' => 'waec.png',
        'description' => 'WAEC Prep',
        'price' => 10000,
        'status' => 'active',
    ]);

    $subject = Subject::create([
        'name' => 'Physics',
        'description' => 'Physics',
        'banner' => 'physics.png',
        'status' => 'active',
        'departments' => ['science'],
    ]);
    $subject->courses()->attach([$course->id]);

    $class = Classes::create([
        'subject_id' => $subject->id,
        'title' => 'Private Physics Class',
        'description' => 'Private',
        'status' => 'active',
        'is_private' => true,
        'private_student_id' => $student->id,
        'staff_id' => $tutor->id,
    ]);

    return Assessment::create([
        'class_id' => $class->id,
        'subject_id' => $subject->id,
        'created_by' => $tutor->id,
        'title' => 'Theory Physics Check',
        'status' => Assessment::PUBLISHED,
        'opens_at' => now()->subHour(),
        'due_at' => now()->addHour(),
        'total_marks' => 10,
        'pass_mark' => 50,
    ]);
}

it('submits typed essay and legacy theory answers even if creator notification fails', function () {
    $tutor = makeTestStaff('tutor');
    $student = makeTestStudent('ada.theory@example.test');
    $assessment = makePublishedPrivateAssessment($tutor, $student);

    $essayQ = AssessmentQuestion::create([
        'assessment_id' => $assessment->id,
        'type' => 'essay',
        'question' => 'Explain Newton second law.',
        'marks' => 5,
        'order' => 0,
    ]);

    $theoryQ = AssessmentQuestion::create([
        'assessment_id' => $assessment->id,
        'type' => 'theory',
        'question' => 'State Hooke law.',
        'marks' => 5,
        'order' => 1,
    ]);

    Notification::shouldReceive('send')
        ->once()
        ->andThrow(new RuntimeException('Simulated mail failure'));

    $token = $student->createToken('student-token')->plainTextToken;

    $response = $this->withHeaders(['Authorization' => "Bearer {$token}"])
        ->postJson("/api/students/assessments/{$assessment->id}/submit", [
            'answers' => [
                $essayQ->id => ['answer' => "Force equals mass times acceleration.\nF = ma."],
                $theoryQ->id => ['answer' => 'Extension is proportional to load within elastic limit.'],
            ],
        ]);

    $response->assertStatus(201)
        ->assertJsonPath('submission.status', AssessmentSubmission::SUBMITTED);

    $this->assertDatabaseHas('assessment_submissions', [
        'assessment_id' => $assessment->id,
        'student_id' => $student->id,
        'status' => AssessmentSubmission::SUBMITTED,
    ]);

    $this->assertDatabaseHas('assessment_answers', [
        'question_id' => $essayQ->id,
        'answer' => "Force equals mass times acceleration.\nF = ma.",
    ]);

    $this->assertDatabaseHas('assessment_answers', [
        'question_id' => $theoryQ->id,
        'answer' => 'Extension is proportional to load within elastic limit.',
    ]);
});

it('accepts an empty answers object on timer expiry auto-submit', function () {
    $tutor = makeTestStaff('tutor');
    $student = makeTestStudent('empty.timer@example.test');
    $assessment = makePublishedPrivateAssessment($tutor, $student);

    AssessmentQuestion::create([
        'assessment_id' => $assessment->id,
        'type' => 'essay',
        'question' => 'Define momentum.',
        'marks' => 5,
        'order' => 0,
    ]);

    Notification::fake();
    $token = $student->createToken('student-token')->plainTextToken;

    $response = $this->withHeaders(['Authorization' => "Bearer {$token}"])
        ->postJson("/api/students/assessments/{$assessment->id}/submit", [
            'answers' => [],
        ]);

    $response->assertStatus(201)
        ->assertJsonPath('submission.status', AssessmentSubmission::SUBMITTED);
});

it('blocks read-only coo from updating guardian details', function () {
    $coo = makeTestStaff('coo');
    $guardian = Guardian::create([
        'firstname' => 'Ngozi',
        'surname' => 'Adeyemi',
        'email' => 'ngozi.coo@example.test',
        'tel' => '+2348012345671',
        'password' => Hash::make('password123'),
    ]);

    $cooToken = $coo->createToken('staff-token')->plainTextToken;
    $this->withHeaders(['Authorization' => "Bearer {$cooToken}"])
        ->putJson("/api/admin/guardians/{$guardian->id}", [
            'firstname' => 'Attempt',
        ])->assertStatus(403);
});

it('blocks moderator from updating guardian details', function () {
    $moderator = makeTestStaff('moderator');
    $guardian = Guardian::create([
        'firstname' => 'Ngozi',
        'surname' => 'Adeyemi',
        'email' => 'ngozi.mod@example.test',
        'tel' => '+2348012345672',
        'password' => Hash::make('password123'),
    ]);

    $moderatorToken = $moderator->createToken('staff-token')->plainTextToken;
    $this->withHeaders(['Authorization' => "Bearer {$moderatorToken}"])
        ->putJson("/api/admin/guardians/{$guardian->id}", [
            'firstname' => 'Attempt',
        ])->assertStatus(403);
});

it('allows admin to update guardian details and rejects duplicate email', function () {
    $admin = makeTestStaff('admin');

    $guardian = Guardian::create([
        'firstname' => 'Ngozi',
        'surname' => 'Adeyemi',
        'email' => 'ngozi.guardian@example.test',
        'tel' => '+2348012345678',
        'password' => Hash::make('password123'),
        'gender' => 'female',
        'location' => 'Lagos',
        'address' => '12 Marina Way',
    ]);

    $otherGuardian = Guardian::create([
        'firstname' => 'Bola',
        'surname' => 'Ojo',
        'email' => 'bola.guardian@example.test',
        'tel' => '+2348099998888',
        'password' => Hash::make('password123'),
    ]);

    $adminToken = $admin->createToken('staff-token')->plainTextToken;

    $this->withHeaders(['Authorization' => "Bearer {$adminToken}"])
        ->putJson("/api/admin/guardians/{$guardian->id}", [
            'email' => $otherGuardian->email,
        ])->assertStatus(422)
        ->assertJsonValidationErrors(['email']);

    $response = $this->withHeaders(['Authorization' => "Bearer {$adminToken}"])
        ->putJson("/api/admin/guardians/{$guardian->id}", [
            'firstname' => 'Chioma',
            'surname' => 'Okafor',
            'email' => 'chioma.okafor@example.test',
            'tel' => '+447911123456',
            'gender' => 'female',
            'date_of_birth' => '1985-05-14',
            'location' => 'London',
            'address' => '221B Baker Street',
        ]);

    $response->assertStatus(200)
        ->assertJsonPath('guardian.firstname', 'Chioma')
        ->assertJsonPath('guardian.surname', 'Okafor')
        ->assertJsonPath('guardian.email', 'chioma.okafor@example.test')
        ->assertJsonPath('guardian.tel', '+447911123456')
        ->assertJsonPath('guardian.location', 'London');

    $this->assertDatabaseHas('guardians', [
        'id' => $guardian->id,
        'firstname' => 'Chioma',
        'surname' => 'Okafor',
        'email' => 'chioma.okafor@example.test',
        'tel' => '+447911123456',
    ]);
});
