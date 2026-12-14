<?php

use App\Models\Course;
use App\Models\CoursesEnrollment;
use App\Models\Payment;
use App\Models\Staff;
use App\Models\Student;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

function makePaymentStaff(string $role = 'admin'): Staff
{
    static $seq = 200;
    $seq++;

    return Staff::create([
        'staff_id' => 'TC2612' . str_pad((string) $seq, 4, '0', STR_PAD_LEFT),
        'firstname' => 'Finance',
        'surname' => ucfirst($role),
        'email' => "finance-{$role}-{$seq}@tutorialcenter.africa",
        'tel' => '0809300' . str_pad((string) $seq, 4, '0', STR_PAD_LEFT),
        'password' => Hash::make('password123'),
        'gender' => 'male',
        'profile_picture' => 'default.png',
        'location' => 'Lagos',
        'address' => '123 Tutorial Street',
        'role' => $role,
    ]);
}

function makePayingStudent(): Student
{
    return Student::create([
        'firstname' => 'Tengen',
        'surname' => 'Izui',
        'email' => 'tengen-test@example.test',
        'tel' => '+2349124344889',
        'password' => Hash::make('password123'),
        'gender' => 'male',
        'profile_picture' => 'default.png',
        'location' => 'Lagos',
        'address' => '12 Bentley Ave',
        'department' => 'science',
    ]);
}

it('supersedes stale unclaimed transfers > 48h old instead of reusing old created_at rows', function () {
    $student = makePayingStudent();
    $jamb = Course::create([
        'title' => 'JAMB',
        'slug' => 'jamb',
        'banner' => 'jamb.png',
        'description' => 'JAMB',
        'price' => 8000,
        'status' => 'active',
    ]);

    $enrollment = CoursesEnrollment::create([
        'enrollment_code' => 'ENR-2026-00001',
        'student_id' => $student->id,
        'course_id' => $jamb->id,
        'status' => 'active',
        'billing_cycle' => 'monthly',
        'cost' => 8000,
        'start_date' => now()->subDays(40),
        'end_date' => now()->subDays(10),
    ]);

    $stalePayment = Payment::create([
        'student_id' => $student->id,
        'course_enrollment_id' => $enrollment->id,
        'amount' => 8000,
        'currency' => 'NGN',
        'payment_method' => 'bank_transfer',
        'gateway' => 'bank',
        'gateway_reference' => 'TC-STALE1',
        'status' => 'pending',
        'billing_cycle' => 'monthly',
        'meta' => ['bank_transfer' => ['initiated_at' => now()->subDays(50)->toIso8601String()]],
    ]);
    $stalePayment->forceFill(['created_at' => now()->subDays(50)])->saveQuietly();

    $response = $this->postJson('/api/payments/bank-transfer', [
        'student_id' => $student->id,
        'course_enrollment_id' => $enrollment->id,
        'billing_cycle' => 'monthly',
        'is_renewal' => true,
    ]);

    $response->assertStatus(201);
    expect($response->json('reference'))->not->toBe('TC-STALE1');

    expect($stalePayment->fresh()->status)->toBe('cancelled');
    expect($stalePayment->fresh()->meta['review']['action'] ?? null)->toBe('superseded');
});

it('lists both courses paid today in admin payments even if a payment has an older created_at, and snapshots previous_end_date', function () {
    $admin = makePaymentStaff('admin');
    $student = makePayingStudent();

    $jamb = Course::create([
        'title' => 'JAMB',
        'slug' => 'jamb',
        'banner' => 'jamb.png',
        'description' => 'JAMB',
        'price' => 8000,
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

    $jambEnr = CoursesEnrollment::create([
        'enrollment_code' => 'ENR-2026-00001',
        'student_id' => $student->id,
        'course_id' => $jamb->id,
        'status' => 'active',
        'billing_cycle' => 'monthly',
        'cost' => 8000,
        'start_date' => now()->subDays(40),
        'end_date' => now()->subDays(10),
    ]);
    $waecEnr = CoursesEnrollment::create([
        'enrollment_code' => 'ENR-2026-00002',
        'student_id' => $student->id,
        'course_id' => $waec->id,
        'status' => 'active',
        'billing_cycle' => 'monthly',
        'cost' => 10000,
        'start_date' => now()->subDays(36),
        'end_date' => now()->subDays(6),
    ]);

    // Legacy JAMB row created months ago, claimed and approved today
    $jambPayment = Payment::create([
        'student_id' => $student->id,
        'course_enrollment_id' => $jambEnr->id,
        'amount' => 8000,
        'currency' => 'NGN',
        'payment_method' => 'bank_transfer',
        'gateway' => 'bank',
        'gateway_reference' => 'TC-KSMBKT',
        'status' => 'pending',
        'billing_cycle' => 'monthly',
        'meta' => [
            'bank_transfer' => [
                'is_renewal' => true,
                'claimed_paid_at' => now()->toIso8601String(),
            ],
        ],
    ]);
    $jambPayment->forceFill(['created_at' => now()->subDays(57)])->saveQuietly();

    $waecPayment = Payment::create([
        'student_id' => $student->id,
        'course_enrollment_id' => $waecEnr->id,
        'amount' => 10000,
        'currency' => 'NGN',
        'payment_method' => 'bank_transfer',
        'gateway' => 'bank',
        'gateway_reference' => 'TC-7T5YDB',
        'status' => 'pending',
        'billing_cycle' => 'monthly',
        'meta' => [
            'bank_transfer' => [
                'is_renewal' => true,
                'claimed_paid_at' => now()->subMinutes(5)->toIso8601String(),
            ],
        ],
    ]);

    $adminToken = $admin->createToken('staff-token')->plainTextToken;

    $approveWaec = $this->withHeaders(['Authorization' => "Bearer {$adminToken}"])
        ->postJson("/api/admin/payments/{$waecPayment->id}/bank-transfer/approve", [
            'confirmed_amount' => 10000,
        ]);
    $approveWaec->assertStatus(200);
    expect($approveWaec->json('payment.meta.previous_end_date'))->not->toBeNull();

    $approveJamb = $this->withHeaders(['Authorization' => "Bearer {$adminToken}"])
        ->postJson("/api/admin/payments/{$jambPayment->id}/bank-transfer/approve", [
            'confirmed_amount' => 8000,
        ]);
    $approveJamb->assertStatus(200);
    expect($approveJamb->json('payment.meta.previous_end_date'))->not->toBeNull();

    $listRes = $this->withHeaders(['Authorization' => "Bearer {$adminToken}"])
        ->getJson('/api/admin/payments/all?all=true&timeframe=today');

    $listRes->assertStatus(200);
    $refs = collect($listRes->json('payments'))->pluck('gateway_reference')->all();
    expect($refs)->toContain('TC-7T5YDB');
    expect($refs)->toContain('TC-KSMBKT');
    expect($refs[0])->toBe('TC-KSMBKT');
    expect($refs[1])->toBe('TC-7T5YDB');
});
