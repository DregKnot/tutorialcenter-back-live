<?php

use App\Models\BootcampParticipant;
use App\Support\PhoneNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;

uses(RefreshDatabase::class);

it('accepts valid international phone numbers worldwide and rejects malformed inputs', function () {
    $validSamples = [
        '+2348012345678',
        '08012345678',
        '+44 7911 123456',
        '+1 (555) 123-4567',
        '+91 98765 43210',
        '+33 6 12 34 56 78',
        '+49 151-12345678',
        '+81 90 1234 5678',
        '+971 50 123 4567',
        '+683 4000', // 7-digit E.164 (Niue)
        '00447911123456',
    ];

    foreach ($validSamples as $raw) {
        $sanitized = PhoneNumber::sanitize($raw);
        $validator = Validator::make(['tel' => $sanitized], ['tel' => ['required', PhoneNumber::validationRule()]]);
        expect($validator->fails())->toBeFalse("Expected {$raw} -> {$sanitized} to pass");
    }

    $invalidSamples = ['123', 'abc', '+01234567', '1234567890123456'];
    foreach ($invalidSamples as $raw) {
        $sanitized = PhoneNumber::sanitize($raw);
        $validator = Validator::make(['tel' => $sanitized], ['tel' => ['required', PhoneNumber::validationRule()]]);
        expect($validator->fails())->toBeTrue("Expected {$raw} to fail");
    }
});

it('preserves explicit international + numbers in BootcampParticipant::normalizePhone', function () {
    expect(BootcampParticipant::normalizePhone('+91 98765 43210'))->toBe('919876543210');
    expect(BootcampParticipant::normalizePhone('+1 (801) 234-5678'))->toBe('18012345678');
    expect(BootcampParticipant::normalizePhone('+44 7911 123456'))->toBe('447911123456');
    expect(BootcampParticipant::normalizePhone('08012345678'))->toBe('2348012345678');
    expect(BootcampParticipant::normalizePhone('8012345678'))->toBe('2348012345678');
});

it('allows student registration with non-Nigerian international phone numbers', function () {
    $res = $this->postJson('/api/students/register', [
        'firstname' => 'Priya',
        'surname' => 'Sharma',
        'email' => 'priya@example.com',
        'tel' => '+91 98765 43210',
        'password' => 'Password123!',
        'confirmPassword' => 'Password123!',
        'gender' => 'female',
        'date_of_birth' => '2006-05-10',
        'location' => 'Mumbai',
        'department' => 'science',
    ]);

    $res->assertCreated();
    $this->assertDatabaseHas('students', [
        'email' => 'priya@example.com',
        'tel' => '+919876543210',
    ]);
});
