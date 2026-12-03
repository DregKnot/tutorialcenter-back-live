<?php

use App\Models\Student;
use App\Models\StudentAchievementProgress;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

function makeAchievementStudent(string $email): Student
{
    return Student::create([
        'firstname' => 'Ada',
        'surname' => 'Okafor',
        'email' => $email,
        'tel' => '0802' . rand(1000000, 9999999),
        'password' => Hash::make('password123'),
        'gender' => 'female',
        'profile_picture' => 'default.png',
        'location' => 'Lagos',
        'address' => '123 Street',
        'department' => 'science',
    ]);
}

it('returns saved achievement counters from integer_value, duration_seconds, and streak metadata', function () {
    $student = makeAchievementStudent('achieve-active@example.com');
    $todayLagos = now('Africa/Lagos')->toDateString();

    StudentAchievementProgress::create([
        'student_id' => $student->id,
        'progress_key' => 'eligible_exam_answers',
        'subject_id' => null,
        'integer_value' => 42,
    ]);

    StudentAchievementProgress::create([
        'student_id' => $student->id,
        'progress_key' => 'lifetime_active_exam_seconds',
        'subject_id' => null,
        'duration_seconds' => 5400,
    ]);

    StudentAchievementProgress::create([
        'student_id' => $student->id,
        'progress_key' => 'learning_streak',
        'subject_id' => null,
        'integer_value' => 5,
        'metadata' => [
            'last_activity_date' => $todayLagos,
            'timezone' => 'Africa/Lagos',
            'maximum_streak' => 9,
        ],
    ]);

    $token = $student->createToken('test-token')->plainTextToken;
    $res = $this->withHeaders(['Authorization' => "Bearer {$token}"])
        ->getJson('/api/students/achievements/progress');

    $res->assertOk()
        ->assertJsonPath('data.practice.eligible_answers', 42)
        ->assertJsonPath('data.streak.current_streak_days', 5)
        ->assertJsonPath('data.streak.best_streak_days', 9)
        ->assertJsonPath('data.streak.last_practice_date', $todayLagos)
        ->assertJsonPath('data.time_investment.active_seconds', 5400)
        ->assertJsonPath('data.time_investment.active_hours', 1.5);
});

it('resets current_streak_days to 0 when last_activity_date is older than yesterday while keeping best_streak_days', function () {
    $student = makeAchievementStudent('achieve-expired@example.com');
    $staleDate = now('Africa/Lagos')->subDays(3)->toDateString();

    StudentAchievementProgress::create([
        'student_id' => $student->id,
        'progress_key' => 'learning_streak',
        'subject_id' => null,
        'integer_value' => 4,
        'metadata' => [
            'last_activity_date' => $staleDate,
            'timezone' => 'Africa/Lagos',
            'maximum_streak' => 11,
        ],
    ]);

    $token = $student->createToken('test-token')->plainTextToken;
    $res = $this->withHeaders(['Authorization' => "Bearer {$token}"])
        ->getJson('/api/students/achievements/progress');

    $res->assertOk()
        ->assertJsonPath('data.streak.current_streak_days', 0)
        ->assertJsonPath('data.streak.best_streak_days', 11)
        ->assertJsonPath('data.streak.last_practice_date', $staleDate);
});

it('returns zeroed counters when a student has no progress rows yet', function () {
    $student = makeAchievementStudent('achieve-empty@example.com');
    $token = $student->createToken('test-token')->plainTextToken;

    $res = $this->withHeaders(['Authorization' => "Bearer {$token}"])
        ->getJson('/api/students/achievements/progress');

    $res->assertOk()
        ->assertJsonPath('data.practice.eligible_answers', 0)
        ->assertJsonPath('data.streak.current_streak_days', 0)
        ->assertJsonPath('data.streak.best_streak_days', 0)
        ->assertJsonPath('data.time_investment.active_seconds', 0)
        ->assertJsonPath('data.time_investment.active_hours', 0);
});
