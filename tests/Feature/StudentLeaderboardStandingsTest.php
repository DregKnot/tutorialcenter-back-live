<?php

use App\Models\Course;
use App\Models\ExamAttempt;
use App\Models\ExamBody;
use App\Models\ExamYear;
use App\Models\Staff;
use App\Models\Student;
use App\Models\Subject;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

function makeLeaderboardStudent(string $firstname, string $surname, string $email): Student
{
    static $seq = 1;
    $seq++;

    return Student::create([
        'firstname' => $firstname,
        'surname' => $surname,
        'email' => $email,
        'tel' => '0803' . str_pad((string) $seq, 7, '0', STR_PAD_LEFT),
        'password' => Hash::make('password123'),
        'gender' => 'female',
        'profile_picture' => 'default.png',
        'location' => 'Lagos',
        'address' => '123 Street',
        'department' => 'science',
    ]);
}

function makeLeaderboardStaff(): Staff
{
    return Staff::create([
        'staff_id' => 'TC26120099',
        'firstname' => 'Admin',
        'surname' => 'User',
        'email' => 'leaderboard-staff@tutorialcenter.africa',
        'tel' => '08090009999',
        'password' => Hash::make('password123'),
        'gender' => 'male',
        'profile_picture' => 'default.png',
        'location' => 'Lagos',
        'address' => '123 Tutorial Street',
        'role' => 'admin',
    ]);
}

function makeLeaderboardExamYear(): ExamYear
{
    $course = Course::create([
        'title' => 'JAMB Leaderboard Fixture',
        'slug' => 'jamb-leaderboard-fixture',
        'banner' => 'default-course.png',
        'description' => 'JAMB test course',
        'price' => 10000,
        'status' => 'active',
    ]);

    $subject = Subject::create([
        'name' => 'Mathematics Fixture',
        'description' => 'Mathematics',
        'banner' => 'default-subject.png',
        'status' => 'active',
        'departments' => ['science'],
    ]);

    $examBody = ExamBody::create([
        'name' => 'JAMB',
        'slug' => 'jamb-leaderboard-body',
        'course_id' => $course->id,
        'status' => 'active',
    ]);

    return ExamYear::create([
        'exam_body_id' => $examBody->id,
        'subject_id' => $subject->id,
        'year' => 2025,
        'status' => 'active',
    ]);
}

it('requires an authenticated student for leaderboard standings', function () {
    $this->getJson('/api/students/leaderboard/standings')
        ->assertUnauthorized();

    $staff = makeLeaderboardStaff();
    $staffToken = $staff->createToken('staff-token')->plainTextToken;

    $this->withHeaders(['Authorization' => "Bearer {$staffToken}"])
        ->getJson('/api/students/leaderboard/standings')
        ->assertUnauthorized();
});

it('ranks completed attempts by correct answers with weighted accuracy, exam performance, and tie-breakers', function () {
    $examYear = makeLeaderboardExamYear();

    $studentA = makeLeaderboardStudent('Ada', 'Okafor', 'ada-lb@example.com');
    $studentB = makeLeaderboardStudent('Bola', 'Ade', 'bola-lb@example.com');
    $studentC = makeLeaderboardStudent('Chidi', 'Eze', 'chidi-lb@example.com');
    $studentD = makeLeaderboardStudent('Dami', 'Ojo', 'dami-lb@example.com');
    $studentE = makeLeaderboardStudent('Efe', 'Udo', 'efe-lb@example.com');

    // Student A: 30/40 answered (75.0%), 30/60 questions (50.0%), plus 9/10 -> 39 pts, 50 answered (78.0%), 70 total (55.7%)
    ExamAttempt::create([
        'student_id' => $studentA->id,
        'exam_year_id' => $examYear->id,
        'score' => 230,
        'total_questions' => 60,
        'correct_answers' => 30,
        'wrong_answers' => 10,
        'unanswered' => 20,
        'percentage' => 50,
        'status' => ExamAttempt::COMPLETED,
    ]);
    ExamAttempt::create([
        'student_id' => $studentA->id,
        'exam_year_id' => $examYear->id,
        'score' => 26,
        'total_questions' => 10,
        'correct_answers' => 9,
        'wrong_answers' => 1,
        'unanswered' => 0,
        'percentage' => 90,
        'status' => ExamAttempt::COMPLETED,
    ]);

    // Student B: 38 correct in 1 attempt, higher raw percentage (95%) & higher score (395) than A, fewer correct answers
    ExamAttempt::create([
        'student_id' => $studentB->id,
        'exam_year_id' => $examYear->id,
        'score' => 395,
        'total_questions' => 40,
        'correct_answers' => 38,
        'wrong_answers' => 2,
        'unanswered' => 0,
        'percentage' => 95,
        'status' => ExamAttempt::COMPLETED,
    ]);

    // Student C: only abandoned attempt -> excluded completely
    ExamAttempt::create([
        'student_id' => $studentC->id,
        'exam_year_id' => $examYear->id,
        'score' => 399,
        'total_questions' => 100,
        'correct_answers' => 99,
        'wrong_answers' => 1,
        'unanswered' => 0,
        'percentage' => 99,
        'status' => ExamAttempt::ABANDONED,
    ]);

    // Student D: all skipped -> accuracy null, exam performance 0.0
    ExamAttempt::create([
        'student_id' => $studentD->id,
        'exam_year_id' => $examYear->id,
        'score' => 0,
        'total_questions' => 40,
        'correct_answers' => 0,
        'wrong_answers' => 0,
        'unanswered' => 40,
        'percentage' => 0,
        'status' => ExamAttempt::COMPLETED,
    ]);

    // Student E: corrupted metrics (correct + wrong > total_questions) -> both percentages null
    ExamAttempt::create([
        'student_id' => $studentE->id,
        'exam_year_id' => $examYear->id,
        'score' => 2,
        'total_questions' => 10,
        'correct_answers' => 2,
        'wrong_answers' => 9,
        'unanswered' => 0,
        'percentage' => 20,
        'status' => ExamAttempt::COMPLETED,
    ]);

    $token = $studentA->createToken('test-token')->plainTextToken;
    $res = $this->withHeaders(['Authorization' => "Bearer {$token}"])
        ->getJson('/api/students/leaderboard/standings');

    $res->assertOk()
        ->assertJsonPath('viewer_status', 'ranked')
        ->assertJsonCount(4, 'data')
        ->assertJsonPath('data.0.student_id', $studentA->id)
        ->assertJsonPath('data.0.rank', 1)
        ->assertJsonPath('data.0.total_correct_answers', 39)
        ->assertJsonPath('data.0.total_attempts', 2)
        ->assertJsonPath('data.0.answer_accuracy', 78)
        ->assertJsonPath('data.0.exam_performance', 55.7)
        ->assertJsonPath('data.1.student_id', $studentB->id)
        ->assertJsonPath('data.1.rank', 2)
        ->assertJsonPath('data.2.student_id', $studentE->id)
        ->assertJsonPath('data.2.answer_accuracy', null)
        ->assertJsonPath('data.2.exam_performance', null)
        ->assertJsonPath('data.3.student_id', $studentD->id)
        ->assertJsonPath('data.3.answer_accuracy', null)
        ->assertJsonPath('data.3.exam_performance', 0);
});

it('returns no_attempts when the viewer only has abandoned or no completed attempts', function () {
    $examYear = makeLeaderboardExamYear();
    $viewer = makeLeaderboardStudent('Chidi', 'Eze', 'chidi-noattempts@example.com');

    ExamAttempt::create([
        'student_id' => $viewer->id,
        'exam_year_id' => $examYear->id,
        'score' => 399,
        'total_questions' => 100,
        'correct_answers' => 99,
        'wrong_answers' => 1,
        'unanswered' => 0,
        'percentage' => 99,
        'status' => ExamAttempt::ABANDONED,
    ]);

    $token = $viewer->createToken('test-token')->plainTextToken;
    $this->withHeaders(['Authorization' => "Bearer {$token}"])
        ->getJson('/api/students/leaderboard/standings')
        ->assertOk()
        ->assertJsonCount(0, 'data')
        ->assertJsonPath('viewer_status', 'no_attempts');
});

it('returns outside_top_20 when viewer has completed attempts below top 20 and exact single attempt fixture values', function () {
    $examYear = makeLeaderboardExamYear();

    // 20 higher-scoring students
    for ($i = 1; $i <= 20; $i++) {
        $leader = makeLeaderboardStudent('Leader', "Num{$i}", "leader{$i}@example.com");
        ExamAttempt::create([
            'student_id' => $leader->id,
            'exam_year_id' => $examYear->id,
            'score' => 50,
            'total_questions' => 60,
            'correct_answers' => 30 + $i,
            'wrong_answers' => 5,
            'unanswered' => 25 - $i,
            'percentage' => 70,
            'status' => ExamAttempt::COMPLETED,
        ]);
    }

    // 21st student: 30 correct, 10 wrong, 20 skipped out of 60
    $viewer = makeLeaderboardStudent('Outside', 'Viewer', 'outside-viewer@example.com');
    ExamAttempt::create([
        'student_id' => $viewer->id,
        'exam_year_id' => $examYear->id,
        'score' => 50,
        'total_questions' => 60,
        'correct_answers' => 30,
        'wrong_answers' => 10,
        'unanswered' => 20,
        'percentage' => 50,
        'status' => ExamAttempt::COMPLETED,
    ]);

    $token = $viewer->createToken('test-token')->plainTextToken;
    $this->withHeaders(['Authorization' => "Bearer {$token}"])
        ->getJson('/api/students/leaderboard/standings')
        ->assertOk()
        ->assertJsonCount(20, 'data')
        ->assertJsonPath('viewer_status', 'outside_top_20');
});
