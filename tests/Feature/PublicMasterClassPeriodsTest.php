<?php

use App\Models\Classes;
use App\Models\ClassSchedule;
use App\Models\ClassSession;
use App\Models\Staff;
use App\Models\Student;
use App\Models\Subject;
use App\Services\ZoomService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function () {
    // The server already uses these integration columns; the base repo migrations omit them.
    Schema::table('classes', function (Blueprint $table) {
        foreach (['zoom_meeting_id', 'zoom_meeting_password', 'zoom_join_url', 'zoom_start_url', 'class_link'] as $name) {
            if (!Schema::hasColumn('classes', $name)) $table->text($name)->nullable();
        }
    });
    $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-09 12:00:00', 'Africa/Lagos'));
    Http::preventStrayRequests();
    Mail::fake();
    Notification::fake();
    $staff = Staff::create([
        'staff_id' => 'TCPERIOD01', 'firstname' => 'Test', 'surname' => 'Admin',
        'email' => 'period-admin@example.test', 'tel' => '08091001333', 'password' => Hash::make('test-only-pass'),
        'gender' => 'male', 'profile_picture' => 'default.png', 'location' => 'Lagos',
        'address' => 'Test address', 'role' => 'admin',
    ]);
    $this->auth = ['Authorization' => 'Bearer '.$staff->createToken('period-test')->plainTextToken];
    $this->staffId = $staff->id;
    $subject = Subject::create(['name' => 'Use Of English','description' => 'Fixture','banner' => 'english.png','status' => 'active','departments' => ['science']]);
    $this->base = ['subject_id' => $subject->id, 'title' => 'JAMB - Use Of English', 'status' => 'active'];
});

function testPeriodDates(string $start = '2026-12-01', string $end = '2026-12-31', string $weekday = 'monday'): array
{
    return ['start_date' => $start, 'end_date' => $end,
        'schedules' => [['day_of_week' => $weekday, 'start_time' => '17:00', 'end_time' => '18:00']]];
}

function makeHistorySchedule(int $classId, string $start, string $end, string $day, string $date): array
{
    $schedule = ClassSchedule::create(['class_id' => $classId, 'day_of_week' => $day, 'start_time' => '17:00:00', 'end_time' => '18:00:00', 'start_date' => $start, 'end_date' => $end]);
    $session = ClassSession::create(['class_id' => $classId, 'class_schedule_id' => $schedule->id, 'session_date' => $date, 'starts_at' => '17:00:00', 'ends_at' => '18:00:00', 'status' => 'scheduled']);
    return [$schedule, $session];
}

it('gives two deliberate same-title creates independent IDs and only calls Zoom once per submission', function () {
    $zoom = $this->mock(ZoomService::class);
    $zoom->shouldReceive('createMeeting')->twice()->andReturn(
        ['id' => '11111111111', 'join_url' => 'https://zoom.us/j/11111111111'],
        ['id' => '22222222222', 'join_url' => 'https://zoom.us/j/22222222222']
    );
    $one = $this->base + testPeriodDates('2026-10-01', '2026-10-31', 'tuesday') + ['creation_request_id' => (string) Str::uuid()];
    $two = $this->base + testPeriodDates() + ['creation_request_id' => (string) Str::uuid()];
    $first = $this->postJson('/api/admin/classes/create', $one, $this->auth)->assertCreated();
    $second = $this->postJson('/api/admin/classes/create', $two, $this->auth)->assertCreated();
    expect($second->json('class.id'))->not->toBe($first->json('class.id'));
    $this->postJson('/api/admin/classes/create', $two, $this->auth)->assertOk()->assertJsonPath('class.id', $second->json('class.id'));
    expect(Classes::count())->toBe(2);
    expect(ClassSession::where('class_id', $second->json('class.id'))->whereDate('session_date', '2026-12-07')->count())->toBe(1);
    expect((string) Classes::find($first->json('class.id'))->zoom_meeting_id)->toBe('11111111111');
    $two['title'] = 'Changed title';
    $this->postJson('/api/admin/classes/create', $two, $this->auth)->assertConflict();
    expect(Classes::count())->toBe(2);
});

it('rejects an uncertain retry before asking Zoom again', function () {
    $this->mock(ZoomService::class)->shouldNotReceive('createMeeting');
    $input = $this->base + testPeriodDates();
    ksort($input);
    $key = (string) Str::uuid();
    Cache::store('database')->put('tc:master-class:create:'.$this->staffId.':'.$key,
        ['hash' => hash('sha256', json_encode($input)), 'class_id' => null], now()->addDays(7));
    $this->postJson('/api/admin/classes/create', $input + ['creation_request_id' => $key], $this->auth)->assertConflict();
    expect(Classes::count())->toBe(0);
});

it('updates only the selected existing slot while keeping past attendance and retained future session IDs', function () {
    $class = Classes::create($this->base + ['is_private' => false]);
    [$oct, $octSession] = makeHistorySchedule($class->id, '2026-10-01', '2026-10-31', 'tuesday', '2026-10-06');
    [$dec, $decPast] = makeHistorySchedule($class->id, '2026-12-01', '2026-12-31', 'monday', '2026-12-07');
    [$jan, $janSession] = makeHistorySchedule($class->id, '2027-01-01', '2027-01-31', 'wednesday', '2027-01-06');
    $student = Student::create(['firstname' => 'Test', 'surname' => 'Student', 'email' => 'period-student@example.test','tel' => '08091001334','password' => Hash::make('password'),'gender' => 'male','profile_picture' => 'default.png','location' => 'Lagos','address' => 'Test address','department' => 'science']);
    DB::table('class_attendances')->insert(['class_session_id' => $decPast->id, 'student_id' => $student->id, 'status' => 'present']);
    $future = $decPast->replicate();
    $future->session_date = '2026-12-14';
    $future->save();
    $obsolete = $decPast->replicate();
    $obsolete->session_date = '2026-12-28';
    $obsolete->save();
    $data = testPeriodDates('2026-12-01','2026-12-21') + [
        'replace_schedule_ids' => [$dec->id],
        'expected_schedule_period' => ['start_date' => '2026-12-01','end_date' => '2026-12-31'],
    ];
    $saved = $this->putJson("/api/admin/classes/update/{$class->id}", $data, $this->auth)->assertOk()->assertJsonPath('class.id', $class->id);
    expect(collect($saved->json('class.schedules'))->pluck('id')->all())->toContain($oct->id, $dec->id, $jan->id);
    expect(ClassSchedule::find($dec->id)->getRawOriginal('end_date'))->toStartWith('2026-12-21');
    expect(ClassSchedule::withTrashed()->where('class_id', $class->id)->count())->toBe(3);
    expect(ClassSession::find($future->id))->not->toBeNull();
    expect(ClassSession::find($obsolete->id))->toBeNull();
    expect(ClassSession::find($octSession->id))->not->toBeNull();
    expect(ClassSession::find($janSession->id))->not->toBeNull();
    expect(ClassSession::find($decPast->id)->attendances()->count())->toBe(1);
    $this->putJson("/api/admin/classes/update/{$class->id}", $data, $this->auth)->assertUnprocessable();
    $registry = $this->getJson('/api/admin/classes/all?view=registry', $this->auth)->assertOk();
    $row = collect($registry->json('classes'))->firstWhere('id', $class->id);
    expect($row)->not->toHaveKey('archived_schedules');
});

it('rejects an old unscoped edit or a range that would overlap a sibling session', function () {
    $class = Classes::create($this->base + ['is_private' => false]);
    [$dec, $decSession] = makeHistorySchedule($class->id,'2026-12-01','2026-12-31','monday','2026-12-14');
    [$jan, $janSession] = makeHistorySchedule($class->id,'2027-01-01','2027-01-31','tuesday','2027-01-05');
    $this->putJson("/api/admin/classes/update/{$class->id}", testPeriodDates(), $this->auth)->assertUnprocessable();
    $this->putJson("/api/admin/classes/update/{$class->id}", testPeriodDates('2027-01-01','2027-01-31','tuesday') + [
        'replace_schedule_ids'=>[$dec->id],
        'expected_schedule_period'=>['start_date'=>'2026-12-01','end_date'=>'2026-12-31'],
    ], $this->auth)->assertUnprocessable();
    expect($class->schedules()->count())->toBe(2);
    expect(ClassSession::find($decSession->id))->not->toBeNull();
    expect(ClassSession::find($janSession->id))->not->toBeNull();
});
