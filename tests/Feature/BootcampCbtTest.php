<?php

use App\Models\BootcampCbt;
use App\Models\BootcampCbtAttempt;
use App\Models\BootcampCbtQuestion;
use App\Models\BootcampParticipant;
use App\Models\Classes;
use App\Models\ClassSchedule;
use App\Models\ClassSession;
use App\Models\Course;
use App\Models\Staff;
use App\Models\Subject;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

function staffHeaders(Staff $staff): array
{
    $token = $staff->createToken('test-token')->plainTextToken;

    return ['Authorization' => "Bearer {$token}"];
}

function makeStaff(string $role = 'admin'): Staff
{
    static $seq = 1;
    $seq++;

    return Staff::create([
        'staff_id' => 'TC2611' . str_pad((string) $seq, 4, '0', STR_PAD_LEFT),
        'firstname' => 'Test',
        'surname' => ucfirst($role),
        'email' => "{$role}{$seq}@tutorialcenter.africa",
        'tel' => '0809000' . str_pad((string) $seq, 4, '0', STR_PAD_LEFT),
        'password' => Hash::make('password123'),
        'gender' => 'male',
        'profile_picture' => 'default.png',
        'location' => 'Lagos, Nigeria',
        'address' => '123 Tutorial Street',
        'role' => $role,
    ]);
}

function makeSubject(string $name, string $courseTitle = 'JAMB'): Subject
{
    static $subSeq = 1;
    $subSeq++;

    $course = Course::firstOrCreate(
        ['title' => $courseTitle],
        [
            'slug' => \Illuminate\Support\Str::slug($courseTitle),
            'banner' => 'default-course.png',
            'description' => "{$courseTitle} course",
            'price' => 10000,
            'status' => 'active',
        ]
    );

    $subject = Subject::create([
        'name' => $name,
        'description' => "{$name} syllabus",
        'banner' => 'default-subject.png',
        'status' => 'active',
        'departments' => ['science'],
    ]);

    $course->subjects()->attach($subject->id);

    return $subject;
}

function sampleQuestions(int $count = 4): array
{
    $list = [];
    for ($i = 1; $i <= $count; $i++) {
        $list[] = [
            'question_text' => "Question {$i}: What is {$i} + {$i}?",
            'options' => [
                ['key' => 'A', 'text' => (string) ($i * 2)],
                ['key' => 'B', 'text' => (string) ($i * 2 + 1)],
                ['key' => 'C', 'text' => (string) ($i * 2 + 2)],
                ['key' => 'D', 'text' => (string) ($i * 2 + 3)],
            ],
            'correct_option' => 'A',
            'explanation' => "{$i} + {$i} = " . ($i * 2),
        ];
    }

    return $list;
}

test('COO has read-only access on bootcamp schedules and CBTs', function () {
    $coo = makeStaff('coo');
    $physics = makeSubject('Physics', 'JAMB');
    $cls = Classes::create(['subject_id' => $physics->id, 'title' => 'JAMB Physics', 'status' => 'active']);
    $sched = ClassSchedule::create([
        'class_id' => $cls->id,
        'day_of_week' => 'friday',
        'start_time' => '16:00:00',
        'end_time' => '18:00:00',
    ]);

    $this->withHeaders(staffHeaders($coo))->getJson('/api/admin/bootcamp/schedules')->assertOk();
    $this->withHeaders(staffHeaders($coo))->postJson('/api/admin/bootcamp/schedules', [
        'class_schedule_id' => $sched->id,
    ])->assertStatus(403);

    $this->withHeaders(staffHeaders($coo))->postJson('/api/admin/bootcamp/cbts', [
        'title' => 'Day 1 - Physics',
        'subject_id' => $physics->id,
        'exam_date' => '2026-11-30',
        'questions' => sampleQuestions(2),
    ])->assertStatus(403);
});

test('admin can mirror and remove Master Class schedules in bootcamp cleanly', function () {
    $admin = makeStaff('admin');
    $physics = makeSubject('Physics', 'JAMB');
    $chemistry = makeSubject('Chemistry', "O'Levels");

    $physCls = Classes::create(['subject_id' => $physics->id, 'title' => 'JAMB Physics', 'status' => 'active']);
    $physSched = ClassSchedule::create([
        'class_id' => $physCls->id,
        'day_of_week' => 'friday',
        'start_time' => '16:00:00',
        'end_time' => '18:00:00',
    ]);

    $chemCls = Classes::create(['subject_id' => $chemistry->id, 'title' => "O'Level Chemistry", 'status' => 'active']);
    $chemSched = ClassSchedule::create([
        'class_id' => $chemCls->id,
        'day_of_week' => 'saturday',
        'start_time' => '10:00:00',
        'end_time' => '12:00:00',
    ]);

    $privCls = Classes::create([
        'subject_id' => $physics->id,
        'title' => '1-on-1 Physics',
        'status' => 'active',
        'is_private' => true,
    ]);
    $privSched = ClassSchedule::create([
        'class_id' => $privCls->id,
        'day_of_week' => 'sunday',
        'start_time' => '12:00:00',
        'end_time' => '13:00:00',
    ]);

    // Admin mirrors Physics & Chemistry schedules
    $addPhys = $this->withHeaders(staffHeaders($admin))->postJson('/api/admin/bootcamp/schedules', [
        'class_schedule_id' => $physSched->id,
    ])->assertCreated()
        ->assertJsonPath('data.class_schedule_id', $physSched->id)
        ->assertJsonPath('data.subject_id', $physics->id)
        ->assertJsonPath('data.label', 'JAMB — Physics');

    $this->withHeaders(staffHeaders($admin))->postJson('/api/admin/bootcamp/schedules', [
        'class_schedule_id' => $chemSched->id,
    ])->assertCreated();

    // Private 1-on-1 schedules & duplicates are blocked
    $this->withHeaders(staffHeaders($admin))->postJson('/api/admin/bootcamp/schedules', [
        'class_schedule_id' => $privSched->id,
    ])->assertStatus(422);

    $this->withHeaders(staffHeaders($admin))->postJson('/api/admin/bootcamp/schedules', [
        'class_schedule_id' => $physSched->id,
    ])->assertStatus(422);

    $this->withHeaders(staffHeaders($admin))->getJson('/api/admin/bootcamp/schedules')
        ->assertOk()
        ->assertJsonCount(2, 'data');

    // Remove mirrored schedule without deleting Master Class
    $this->withHeaders(staffHeaders($admin))
        ->deleteJson('/api/admin/bootcamp/schedules/' . $addPhys->json('data.id'))
        ->assertOk();

    expect(ClassSchedule::find($physSched->id))->not->toBeNull();
    $this->withHeaders(staffHeaders($admin))->getJson('/api/admin/bootcamp/schedules')
        ->assertOk()
        ->assertJsonCount(1, 'data');

    // Available schedules lists only active group schedules not yet mirrored (excludes Chemistry & 1-on-1 private)
    $avail = $this->withHeaders(staffHeaders($admin))->getJson('/api/admin/bootcamp/available-schedules')
        ->assertOk();
    $availIds = collect($avail->json('data'))->pluck('class_schedule_id')->all();
    expect($availIds)->toContain($physSched->id);
    expect($availIds)->not->toContain($chemSched->id);
    expect($availIds)->not->toContain($privSched->id);
});

test('admin can create, update, toggle, validate options, and delete bootcamp CBTs', function () {
    $admin = makeStaff('admin');
    $adminHeaders = staffHeaders($admin);
    $english = makeSubject('Use of English', 'JAMB');

    // Reject question whose correct_option doesn't exist in filled options
    $this->withHeaders($adminHeaders)->postJson('/api/admin/bootcamp/cbts', [
        'title' => 'Invalid Answer Key CBT',
        'subject_id' => $english->id,
        'exam_date' => '2026-11-30',
        'questions' => [
            [
                'question_text' => 'Broken question?',
                'options' => [
                    ['key' => 'B', 'text' => 'Choice B'],
                    ['key' => 'C', 'text' => 'Choice C'],
                ],
                'correct_option' => 'A',
            ],
        ],
    ])->assertStatus(422);

    $createRes = $this->withHeaders($adminHeaders)->postJson('/api/admin/bootcamp/cbts', [
        'title' => 'Day 1 - JAMB Use of English',
        'subject_id' => $english->id,
        'exam_date' => '2026-11-30',
        'duration_minutes' => 25,
        'questions' => sampleQuestions(3),
    ]);

    $createRes->assertCreated()
        ->assertJsonPath('data.title', 'Day 1 - JAMB Use of English')
        ->assertJsonPath('data.subject_id', $english->id)
        ->assertJsonPath('data.exam_date', '2026-11-30')
        ->assertJsonCount(3, 'data.questions');

    $cbtId = $createRes->json('data.id');

    $this->withHeaders($adminHeaders)->getJson('/api/admin/bootcamp/cbts')
        ->assertOk()
        ->assertJsonPath('data.0.questions_count', 3)
        ->assertJsonPath('data.0.exam_date', '2026-11-30');

    $this->withHeaders($adminHeaders)->getJson("/api/admin/bootcamp/cbts/{$cbtId}")
        ->assertOk()
        ->assertJsonPath('data.questions.0.correct_option', 'A');

    $existingQuestions = $createRes->json('data.questions');
    $firstQuestionId = $existingQuestions[0]['id'];

    // Update CBT preserving existing question ID
    $updateRes = $this->withHeaders($adminHeaders)->putJson("/api/admin/bootcamp/cbts/{$cbtId}", [
        'title' => 'Day 1 - JAMB Use of English (Updated)',
        'questions' => [
            [
                'id' => $firstQuestionId,
                'question_text' => 'Updated Question 1',
                'options' => [
                    ['key' => 'A', 'text' => 'Choice A'],
                    ['key' => 'B', 'text' => 'Choice B'],
                ],
                'correct_option' => 'B',
            ],
        ],
    ])->assertOk();

    expect($updateRes->json('data.questions.0.id'))->toBe($firstQuestionId);
    expect($updateRes->json('data.questions'))->toHaveCount(1);

    // Toggle active (pause) and confirm public start rejects paused CBT
    $token = $createRes->json('data.access_token');
    $this->withHeaders($adminHeaders)->patchJson("/api/admin/bootcamp/cbts/{$cbtId}/toggle-active")
        ->assertOk()
        ->assertJsonPath('data.is_active', false);

    $this->getJson("/api/public/bootcamp/cbt/{$token}")
        ->assertOk()
        ->assertJsonPath('data.is_open', false)
        ->assertJsonPath('data.closed_reason', 'inactive');

    // Regenerate token invalidates old link
    $regenRes = $this->withHeaders($adminHeaders)->postJson("/api/admin/bootcamp/cbts/{$cbtId}/regenerate-token")
        ->assertOk();
    $newToken = $regenRes->json('data.access_token');
    expect($newToken)->not->toBe($token);

    $this->getJson("/api/public/bootcamp/cbt/{$token}")->assertStatus(404);
    $this->getJson("/api/public/bootcamp/cbt/{$newToken}")->assertOk();

    // Delete CBT
    $this->withHeaders($adminHeaders)->deleteJson("/api/admin/bootcamp/cbts/{$cbtId}")->assertOk();
    $this->getJson("/api/public/bootcamp/cbt/{$newToken}")->assertStatus(404);
});

test('public CBT registers, prevents retakes, scopes record by subject_id, and supports PIN reset', function () {
    $maths = makeSubject('Mathematics', 'JAMB');

    $olderCbt = BootcampCbt::create([
        'title' => 'Older - JAMB Maths',
        'subject_id' => $maths->id,
        'exam_date' => '2026-11-10',
        'access_token' => 'older-token-123456',
        'duration_minutes' => 20,
        'is_active' => true,
    ]);

    $previousCbt = BootcampCbt::create([
        'title' => 'Previous - JAMB Maths',
        'subject_id' => $maths->id,
        'exam_date' => '2026-11-21',
        'access_token' => 'previous-token-123',
        'duration_minutes' => 20,
        'is_active' => true,
    ]);

    $currentCbt = BootcampCbt::create([
        'title' => 'Today - JAMB Maths',
        'subject_id' => $maths->id,
        'exam_date' => '2026-11-30',
        'access_token' => 'current-token-123',
        'duration_minutes' => 20,
        'is_active' => true,
    ]);

    foreach (sampleQuestions(5) as $idx => $q) {
        BootcampCbtQuestion::create(array_merge($q, [
            'bootcamp_cbt_id' => $currentCbt->id,
            'order_index' => $idx + 1,
        ]));
    }

    $regRes = $this->postJson('/api/public/bootcamp/cbt/current-token-123/register', [
        'full_name' => 'Chinedu Okafor',
        'phone' => '08012345678',
    ])->assertCreated();

    $pin = $regRes->json('data.secret_pin');
    expect($pin)->toHaveLength(4);

    // Duplicate registration with +234 format blocked
    $this->postJson('/api/public/bootcamp/cbt/current-token-123/register', [
        'full_name' => 'Another Name',
        'phone' => '+2348012345678',
    ])->assertStatus(409);

    $participant = BootcampParticipant::firstOrFail();

    BootcampCbtAttempt::create([
        'bootcamp_cbt_id' => $olderCbt->id,
        'participant_id' => $participant->id,
        'score' => 5,
        'total_questions' => 20,
        'time_taken_seconds' => 300,
        'started_at' => now()->subDays(20),
        'submitted_at' => now()->subDays(20),
    ]);

    BootcampCbtAttempt::create([
        'bootcamp_cbt_id' => $previousCbt->id,
        'participant_id' => $participant->id,
        'score' => 14,
        'total_questions' => 20,
        'time_taken_seconds' => 420,
        'started_at' => now()->subDays(9),
        'submitted_at' => now()->subDays(9),
    ]);

    for ($i = 1; $i <= 3; $i++) {
        $other = BootcampParticipant::create([
            'phone_normalized' => '234809999000' . $i,
            'phone_raw' => '0809999000' . $i,
            'full_name' => "Top Student {$i}",
            'pin_hash' => Hash::make('1234'),
        ]);
        BootcampCbtAttempt::create([
            'bootcamp_cbt_id' => $currentCbt->id,
            'participant_id' => $other->id,
            'score' => 4,
            'total_questions' => 5,
            'time_taken_seconds' => 20 + $i * 10,
            'started_at' => now()->subMinutes(5),
            'submitted_at' => now()->subMinutes(4),
        ]);
    }

    // Wrong PIN fails
    $this->postJson('/api/public/bootcamp/cbt/current-token-123/login', [
        'phone' => '+2348012345678',
        'pin' => '0000',
    ])->assertStatus(422);

    // Start twice is idempotent and never exposes correct_option
    $startRes = $this->postJson('/api/public/bootcamp/cbt/current-token-123/start', [
        'phone' => '08012345678',
        'pin' => $pin,
    ])->assertOk();

    $this->postJson('/api/public/bootcamp/cbt/current-token-123/start', [
        'phone' => '08012345678',
        'pin' => $pin,
    ])->assertOk();

    $questions = $startRes->json('data.questions');
    expect($questions)->toHaveCount(5);
    expect($questions[0])->not->toHaveKey('correct_option');

    $answers = [
        (string) $questions[0]['id'] => 'A',
        (string) $questions[1]['id'] => 'A',
        (string) $questions[2]['id'] => 'A',
        (string) $questions[3]['id'] => 'B',
    ];

    $submitRes = $this->postJson('/api/public/bootcamp/cbt/current-token-123/submit', [
        'phone' => '08012345678',
        'pin' => $pin,
        'answers' => $answers,
    ])->assertOk();

    $submitRes->assertJsonPath('data.attempt.score', 3)
        ->assertJsonPath('data.attempt.total_questions', 5)
        ->assertJsonPath('data.attempt.answer_breakdown.correct', 3)
        ->assertJsonPath('data.attempt.answer_breakdown.wrong', 1)
        ->assertJsonPath('data.attempt.answer_breakdown.skipped', 1)
        ->assertJsonMissingPath('data.leaderboard.top_three.0.answer_breakdown')
        ->assertJsonPath('data.record.this_week.score', 3)
        ->assertJsonPath('data.record.last_week.score', 14)
        ->assertJsonCount(3, 'data.leaderboard.top_three')
        ->assertJsonCount(4, 'data.leaderboard.entries')
        ->assertJsonPath('data.leaderboard.my_entry.rank', 4)
        ->assertJsonPath('data.leaderboard.my_entry.full_name', 'Chinedu Okafor');

    // Second start rejected with 409
    $this->postJson('/api/public/bootcamp/cbt/current-token-123/start', [
        'phone' => '08012345678',
        'pin' => $pin,
    ])->assertStatus(409);

    $admin = makeStaff('admin');
    $adminHeaders = staffHeaders($admin);

    $this->withHeaders($adminHeaders)
        ->getJson("/api/admin/bootcamp/cbts/{$currentCbt->id}")
        ->assertOk()
        ->assertJsonPath('data.attempts.0.answer_breakdown', null)
        ->assertJsonPath('data.attempts.3.answer_breakdown.correct', 3)
        ->assertJsonPath('data.attempts.3.answer_breakdown.wrong', 1)
        ->assertJsonPath('data.attempts.3.answer_breakdown.skipped', 1)
        ->assertJsonMissingPath('data.attempts.3.answers');

    $this->withHeaders($adminHeaders)
        ->getJson('/api/admin/bootcamp/participants?search=Chinedu')
        ->assertOk()
        ->assertJsonPath('data.0.full_name', 'Chinedu Okafor')
        ->assertJsonPath('data.0.completed_cbts_count', 3);

    $resetRes = $this->withHeaders($adminHeaders)
        ->postJson("/api/admin/bootcamp/participants/{$participant->id}/reset-pin")
        ->assertOk();
    $newPin = $resetRes->json('data.new_pin');
    expect($newPin)->toHaveLength(4);

    $this->postJson('/api/public/bootcamp/cbt/current-token-123/login', [
        'phone' => '08012345678',
        'pin' => $newPin,
    ])->assertOk()
        ->assertJsonPath('data.record.last_week.score', 14);
});

test('converts UTC ISO timestamps to Africa/Lagos and enforces expiry on submit with grace window', function () {
    $admin = makeStaff('admin');
    $adminHeaders = staffHeaders($admin);
    $biology = makeSubject('Biology', 'WAEC');

    $res = $this->withHeaders($adminHeaders)->postJson('/api/admin/bootcamp/cbts', [
        'title' => 'Timezone & Grace Test',
        'subject_id' => $biology->id,
        'exam_date' => '2026-11-30',
        'starts_at' => '2026-11-30T13:31:00.000Z',
        'expires_at' => '2026-11-30T14:00:00.000Z',
        'questions' => sampleQuestions(1),
    ])->assertCreated();

    $created = BootcampCbt::findOrFail($res->json('data.id'));
    expect($created->getRawOriginal('starts_at'))->toBe('2026-11-30 14:31:00');
    expect($created->getRawOriginal('expires_at'))->toBe('2026-11-30 15:00:00');

    // Test submit blocked when past 120s expiry grace window
    $expiredCbt = BootcampCbt::create([
        'title' => 'Expired Bio',
        'subject_id' => $biology->id,
        'exam_date' => '2026-11-30',
        'access_token' => 'expired-bio-123',
        'duration_minutes' => 20,
        'starts_at' => now()->subHours(2),
        'expires_at' => now()->subMinutes(5),
        'is_active' => true,
    ]);
    BootcampCbtQuestion::create(array_merge(sampleQuestions(1)[0], [
        'bootcamp_cbt_id' => $expiredCbt->id,
        'order_index' => 1,
    ]));

    BootcampParticipant::create([
        'phone_normalized' => '2348077778888',
        'phone_raw' => '08077778888',
        'full_name' => 'Late Student',
        'pin_hash' => Hash::make('1234'),
    ]);

    $this->postJson('/api/public/bootcamp/cbt/expired-bio-123/submit', [
        'phone' => '08077778888',
        'pin' => '1234',
        'answers' => [],
    ])->assertStatus(403)
        ->assertJsonPath('code', 'CBT_CLOSED');
});

test('allows Mathematics and Use of English on the same day but rejects a repeat submission for either CBT', function () {
    $admin = makeStaff('admin');
    $adminHeaders = staffHeaders($admin);
    $today = now(config('app.timezone'))->format('Y-m-d');
    $eng = makeSubject('Mathematics', 'JAMB');
    $lit = makeSubject('Use of English', 'JAMB');

    $cbt1 = $this->withHeaders($adminHeaders)->postJson('/api/admin/bootcamp/cbts', [
        'title' => 'JAMB Mathematics',
        'subject_id' => $eng->id,
        'exam_date' => $today,
        'questions' => sampleQuestions(2),
    ])->assertCreated();

    $cbt2 = $this->withHeaders($adminHeaders)->postJson('/api/admin/bootcamp/cbts', [
        'title' => 'JAMB Use of English',
        'subject_id' => $lit->id,
        'exam_date' => $today,
        'questions' => sampleQuestions(2),
    ])->assertCreated();

    $token1 = $cbt1->json('data.access_token');
    $token2 = $cbt2->json('data.access_token');

    $reg = $this->postJson("/api/public/bootcamp/cbt/{$token1}/register", [
        'full_name' => 'Tolu Ade',
        'phone' => '08022223333',
    ])->assertCreated();
    $pin = $reg->json('data.secret_pin');

    $q1 = $this->postJson("/api/public/bootcamp/cbt/{$token1}/start", [
        'phone' => '08022223333',
        'pin' => $pin,
    ])->assertOk()->json('data.questions');

    $this->postJson("/api/public/bootcamp/cbt/{$token1}/submit", [
        'phone' => '08022223333',
        'pin' => $pin,
        'answers' => [(string) $q1[0]['id'] => 'A'],
    ])->assertOk()
        ->assertJsonPath('data.already_taken_today', true);

    $this->postJson("/api/public/bootcamp/cbt/{$token2}/register", [
        'full_name' => 'Tolu Ade',
        'phone' => '+2348022223333',
    ])->assertStatus(409)
        ->assertJsonPath('code', 'ALREADY_REGISTERED');

    $credentials = ['phone' => '08022223333', 'pin' => $pin];
    $this->postJson("/api/public/bootcamp/cbt/{$token2}/login", $credentials)
        ->assertOk()
        ->assertJsonPath('data.attempt', null)
        ->assertJsonPath('data.already_taken_today', false)
        ->assertJsonPath('data.today_attempt', null);

    $q2 = $this->postJson("/api/public/bootcamp/cbt/{$token2}/start", $credentials)
        ->assertOk()->json('data.questions');

    $this->postJson("/api/public/bootcamp/cbt/{$token2}/submit", $credentials + [
        'answers' => [(string) $q2[0]['id'] => 'A'],
    ])->assertOk()->assertJsonPath('data.today_attempt.title', 'JAMB Use of English');

    foreach ([$token1 => 'JAMB Mathematics', $token2 => 'JAMB Use of English'] as $token => $title) {
        $this->postJson("/api/public/bootcamp/cbt/{$token}/login", $credentials)
            ->assertOk()
            ->assertJsonPath('data.attempt.is_completed', true)
            ->assertJsonPath('data.attempt.score', 1)
            ->assertJsonPath('data.today_attempt.title', $title);
        $this->postJson("/api/public/bootcamp/cbt/{$token}/start", $credentials)
            ->assertStatus(409)->assertJsonPath('code', 'ALREADY_COMPLETED');
        $this->postJson("/api/public/bootcamp/cbt/{$token}/submit", $credentials + ['answers' => []])
            ->assertStatus(409)->assertJsonPath('code', 'ALREADY_COMPLETED');
    }
});

test('tracks bootcamp class link joins vs rejoins accurately across phone and visitor identities', function () {
    $admin = makeStaff('admin');
    $tutor = makeStaff('tutor');
    $coo = makeStaff('coo');
    $math = makeSubject('Physics', 'JAMB');

    $cls = Classes::create([
        'subject_id' => $math->id,
        'title' => 'JAMB Physics Live Cohort',
        'status' => 'active',
    ]);
    $cls->staffs()->attach($tutor->id, ['role' => 'lead']);
    $sched = ClassSchedule::create([
        'class_id' => $cls->id,
        'day_of_week' => 'friday',
        'start_time' => '16:00:00',
        'end_time' => '18:00:00',
    ]);
    ClassSession::create([
        'class_id' => $cls->id,
        'class_schedule_id' => $sched->id,
        'session_date' => now('Africa/Lagos')->toDateString(),
        'starts_at' => '16:00:00',
        'ends_at' => '18:00:00',
        'class_link' => 'https://zoom.us/j/9988776655',
        'status' => 'scheduled',
    ]);

    $subRes = $this->withHeaders(staffHeaders($admin))
        ->postJson('/api/admin/bootcamp/schedules', [
            'class_schedule_id' => $sched->id,
        ])
        ->assertCreated();

    $bcScheduleId = $subRes->json('data.id');
    $joinToken = $subRes->json('data.join_token');
    expect($joinToken)->not->toBeEmpty();

    // Public class gate exposes schedule metadata without exposing raw link before join
    $metaRes = $this->getJson("/api/public/bootcamp/class/{$joinToken}")->assertOk();
    expect($metaRes->json('data.class_title'))->toBe('JAMB Physics Live Cohort');
    expect($metaRes->json('data.has_join_link'))->toBeTrue();
    expect($metaRes->json('data.join_url'))->toBeNull();

    // First join by Student 1
    $j1 = $this->postJson("/api/public/bootcamp/class/{$joinToken}/join", [
        'full_name' => 'Ayo Balogun',
        'phone' => '08055551111',
        'visitor_id' => 'browser-uuid-1',
    ])->assertOk();
    expect($j1->json('data.join_url'))->toBe('https://zoom.us/j/9988776655');
    expect($j1->json('data.is_rejoin'))->toBeFalse();
    expect($j1->json('data.click_count'))->toBe(1);
    expect($j1->json('data.join_stats.unique_students'))->toBe(1);
    expect($j1->json('data.join_stats.rejoins'))->toBe(0);

    // Network drops -> Student 1 rejoins twice (even using international phone format & new browser)
    $this->postJson("/api/public/bootcamp/class/{$joinToken}/join", [
        'phone' => '+234 805 555 1111',
        'visitor_id' => 'browser-uuid-other',
    ])->assertOk()
        ->assertJsonPath('data.is_rejoin', true)
        ->assertJsonPath('data.rejoin_count', 1)
        ->assertJsonPath('data.join_stats.unique_students', 1)
        ->assertJsonPath('data.join_stats.total_clicks', 2)
        ->assertJsonPath('data.join_stats.rejoins', 1);

    $this->postJson("/api/public/bootcamp/class/{$joinToken}/join", [
        'phone' => '08055551111',
    ])->assertOk()
        ->assertJsonPath('data.is_rejoin', true)
        ->assertJsonPath('data.click_count', 3)
        ->assertJsonPath('data.rejoin_count', 2)
        ->assertJsonPath('data.join_stats.unique_students', 1)
        ->assertJsonPath('data.join_stats.rejoins', 2);

    // Second student clicks anonymously first, then joins with phone on same browser -> merged as rejoin
    $this->postJson("/api/public/bootcamp/class/{$joinToken}/join", [
        'visitor_id' => 'browser-uuid-2',
    ])->assertOk()
        ->assertJsonPath('data.is_rejoin', false)
        ->assertJsonPath('data.join_stats.unique_students', 2);

    $this->postJson("/api/public/bootcamp/class/{$joinToken}/join", [
        'full_name' => 'Zainab Lawal',
        'phone' => '08066662222',
        'visitor_id' => 'browser-uuid-2',
    ])->assertOk()
        ->assertJsonPath('data.is_rejoin', true)
        ->assertJsonPath('data.join_stats.unique_students', 2)
        ->assertJsonPath('data.join_stats.total_clicks', 5)
        ->assertJsonPath('data.join_stats.rejoins', 3)
        ->assertJsonPath('data.join_stats.rejoining_students', 2);

    // COO can inspect joins read-only, but cannot regenerate the class token
    app('auth')->forgetGuards();
    $this->withHeaders(staffHeaders($coo))
        ->getJson("/api/admin/bootcamp/schedules/{$bcScheduleId}/joins")
        ->assertOk()
        ->assertJsonPath('data.summary.unique_students', 2)
        ->assertJsonPath('data.summary.rejoins', 3)
        ->assertJsonPath('data.summary.total_clicks', 5);

    $this->withHeaders(staffHeaders($coo))
        ->postJson("/api/admin/bootcamp/schedules/{$bcScheduleId}/regenerate-token")
        ->assertForbidden();

    // Admin can regenerate tracked class token, invalidating the old token
    app('auth')->forgetGuards();
    $regen = $this->withHeaders(staffHeaders($admin))
        ->postJson("/api/admin/bootcamp/schedules/{$bcScheduleId}/regenerate-token")
        ->assertOk();
    expect($regen->json('data.join_token'))->not->toBe($joinToken);

    $this->getJson("/api/public/bootcamp/class/{$joinToken}")->assertNotFound();
    $this->getJson('/api/public/bootcamp/class/' . $regen->json('data.join_token'))->assertOk();
});

test('reports submitted results by subject to admin and COO but not support', function () {
    $maths = makeSubject('Mathematics', 'JAMB');
    $english = makeSubject('Use of English', 'JAMB');
    $student = BootcampParticipant::create([
        'full_name' => 'Fixture Student',
        'phone_normalized' => '2348000000010',
        'phone_raw' => '08000000010',
        'pin_hash' => Hash::make('1234'),
    ]);
    $other = BootcampParticipant::create([
        'full_name' => 'Other Fixture Student',
        'phone_normalized' => '2348000000020',
        'phone_raw' => '08000000020',
        'pin_hash' => Hash::make('1234'),
    ]);
    foreach ([
        [$maths->id, $student->id, 8, 9, 10, 240, true],
        [$maths->id, $student->id, 1, 1, 2, 210, true],
        [$english->id, $student->id, 16, 25, 30, 540, true],
        [$english->id, $student->id, 10, 10, 10, 500, false],
        [$english->id, $other->id, 10, 10, 10, 500, true],
    ] as $i => [$subjectId, $studentId, $score, $answered, $total, $seconds, $submitted]) {
        $cbt = BootcampCbt::create([
            'title' => "Synthetic CBT {$i}",
            'subject_id' => $subjectId,
            'exam_date' => '2026-12-01',
            'access_token' => "subject-perf-test-{$i}",
            'duration_minutes' => 20,
            'is_active' => true,
        ]);
        BootcampCbtAttempt::create([
            'bootcamp_cbt_id' => $cbt->id,
            'participant_id' => $studentId,
            'answers' => array_fill(0, $answered, 'A'),
            'score' => $score,
            'total_questions' => $total,
            'time_taken_seconds' => $seconds,
            'started_at' => now(),
            'submitted_at' => $submitted ? now() : null,
        ]);
    }

    $url = "/api/admin/bootcamp/participants/{$student->id}/subject-performance";
    $this->withHeaders(staffHeaders(makeStaff('csa')))->getJson($url)->assertForbidden();
    foreach (['admin', 'coo'] as $role) {
        app('auth')->forgetGuards();
        $this->withHeaders(staffHeaders(makeStaff($role)))->getJson($url)->assertOk()
            ->assertJsonCount(2, 'data.subjects')
            ->assertJsonPath('data.subjects.0.key', "subject:{$maths->id}")
            ->assertJsonPath('data.subjects.0.highest_score', true)
            ->assertJsonPath('data.subjects.0.correct', 9)
            ->assertJsonPath('data.subjects.0.time_taken_seconds', 450)
            ->assertJsonPath('data.totals.correct', 25)
            ->assertJsonPath('data.totals.wrong', 10)
            ->assertJsonPath('data.totals.skipped', 7)
            ->assertJsonPath('data.totals.time_taken_seconds', 990)
            ->assertJsonMissingPath('data.subjects.0.answers')
            ->assertJsonMissingPath('data.participant');
    }
});
