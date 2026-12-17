<?php

use App\Models\EmailVerification;
use App\Models\Guardian;
use App\Notifications\ContactChangeOtpNotification;
use App\Notifications\StudentPasswordReset;
use App\Services\BulkSMSService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

function makeVerifiedGuardian(array $overrides = []): Guardian
{
    static $seq = 1;
    $seq++;

    return Guardian::create(array_merge([
        'firstname' => 'Bola',
        'surname' => 'Ojo',
        'email' => "guardian-auth-{$seq}@example.test",
        'tel' => '+234803500' . str_pad((string) $seq, 4, '0', STR_PAD_LEFT),
        'password' => Hash::make('OldPassword1!'),
        'gender' => 'female',
        'email_verified_at' => now(),
        'tel_verified_at' => now(),
    ], $overrides));
}

it('allows guardian password reset from login via email OTP', function () {
    Notification::fake();
    $this->mock(BulkSMSService::class, function ($mock) {
        $mock->shouldReceive('sendSMS')->andReturn(['status' => 'success']);
    });

    $guardian = makeVerifiedGuardian();

    $forgotRes = $this->postJson('/api/guardians/forget-password', [
        'email' => $guardian->email,
    ]);
    $forgotRes->assertOk();

    Notification::assertSentTo($guardian, StudentPasswordReset::class);

    $verification = EmailVerification::where('verifiable_type', Guardian::class)
        ->where('verifiable_id', $guardian->id)
        ->firstOrFail();

    $badRes = $this->postJson('/api/guardians/change-password', [
        'email' => $guardian->email,
        'otp' => '000000',
        'password' => 'NewPassword1!',
        'confirmPassword' => 'NewPassword1!',
    ]);
    $badRes->assertStatus(400);

    $changeRes = $this->postJson('/api/guardians/change-password', [
        'email' => $guardian->email,
        'otp' => $verification->token,
        'password' => 'NewPassword1!',
        'confirmPassword' => 'NewPassword1!',
    ]);
    $changeRes->assertOk();

    expect(Hash::check('NewPassword1!', $guardian->fresh()->password))->toBeTrue();
});

it('allows authenticated guardians to update email and phone via OTP confirmation', function () {
    Notification::fake();
    $this->mock(BulkSMSService::class, function ($mock) {
        $mock->shouldReceive('sendSMS')->andReturn(['status' => 'success']);
    });

    $guardian = makeVerifiedGuardian();
    $token = $guardian->createToken('guardian-token')->plainTextToken;

    // 1. Change email
    $reqEmail = $this->withHeaders(['Authorization' => "Bearer {$token}"])
        ->postJson('/api/guardians/contact/change/request', [
            'type' => 'email',
            'value' => 'updated.guardian@example.test',
        ]);
    $reqEmail->assertOk();

    Notification::assertSentOnDemand(ContactChangeOtpNotification::class);

    $emailReq = DB::table('contact_change_requests')
        ->where('requestable_type', Guardian::class)
        ->where('requestable_id', $guardian->id)
        ->where('change_type', 'email')
        ->first();

    $confirmEmail = $this->withHeaders(['Authorization' => "Bearer {$token}"])
        ->postJson('/api/guardians/contact/change/confirm', [
            'type' => 'email',
            'value' => 'updated.guardian@example.test',
            'otp' => $emailReq->otp_code,
        ]);
    $confirmEmail->assertOk()
        ->assertJsonPath('guardian.email', 'updated.guardian@example.test');

    expect($guardian->fresh()->email)->toBe('updated.guardian@example.test');

    // 2. Change phone
    $reqPhone = $this->withHeaders(['Authorization' => "Bearer {$token}"])
        ->postJson('/api/guardians/contact/change/request', [
            'type' => 'phone',
            'value' => '08091234567',
        ]);
    $reqPhone->assertOk()
        ->assertJsonPath('value', '08091234567');

    $phoneReq = DB::table('contact_change_requests')
        ->where('requestable_type', Guardian::class)
        ->where('requestable_id', $guardian->id)
        ->where('change_type', 'phone')
        ->first();

    $confirmPhone = $this->withHeaders(['Authorization' => "Bearer {$token}"])
        ->postJson('/api/guardians/contact/change/confirm', [
            'type' => 'phone',
            'value' => '08091234567',
            'otp' => $phoneReq->otp_code,
        ]);
    $confirmPhone->assertOk()
        ->assertJsonPath('guardian.tel', '08091234567');

    expect($guardian->fresh()->tel)->toBe('08091234567');
});
