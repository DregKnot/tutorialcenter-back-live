<?php

use App\Models\Course;
use App\Models\Guardian;
use App\Models\Staff;
use App\Models\Student;
use App\Models\Subject;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

function makeProfileAdminStaff(): Staff
{
    static $seq = 500;
    $seq++;

    return Staff::create([
        'staff_id' => 'TC2612' . str_pad((string) $seq, 4, '0', STR_PAD_LEFT),
        'firstname' => 'Admin',
        'surname' => 'Profile',
        'email' => "admin-profile-{$seq}@tutorialcenter.africa",
        'tel' => '0809500' . str_pad((string) $seq, 4, '0', STR_PAD_LEFT),
        'password' => Hash::make('password123'),
        'gender' => 'male',
        'profile_picture' => 'default.png',
        'location' => 'Lagos',
        'address' => '123 Tutorial Street',
        'role' => 'admin',
    ]);
}

it('stores student profile_picture when admin creates and edits a student', function () {
    Storage::fake('public');

    $admin = makeProfileAdminStaff();
    $adminToken = $admin->createToken('staff-token')->plainTextToken;

    $course = Course::create([
        'title' => 'JAMB',
        'slug' => 'jamb-pic',
        'banner' => 'jamb.png',
        'description' => 'JAMB UTME',
        'price' => 5000,
        'status' => 'active',
    ]);

    $subject = Subject::create([
        'name' => 'Mathematics',
        'description' => 'Mathematics',
        'banner' => 'math.png',
        'status' => 'active',
        'departments' => ['science'],
    ]);

    $createPhoto = UploadedFile::fake()->image('student-create.jpg');

    $createRes = $this->withHeaders(['Authorization' => "Bearer {$adminToken}"])
        ->post('/api/admin/students/complimentary-registration', [
            'payment_type' => 'free',
            'payer_type' => 'free_grant',
            'firstname' => 'Kemi',
            'surname' => 'Ade',
            'email' => 'kemi.ade@example.test',
            'tel' => '+2348091234567',
            'password' => 'Password123!',
            'confirmPassword' => 'Password123!',
            'gender' => 'female',
            'date_of_birth' => '2007-05-10',
            'location' => 'Lagos, Nigeria',
            'address' => '10 Allen Ave',
            'department' => 'science',
            'course_id' => $course->id,
            'subject_ids' => [$subject->id],
            'billing_cycle' => 'monthly',
            'reason' => 'Approved complimentary enrollment with photo.',
            'profile_picture' => $createPhoto,
        ], ['Accept' => 'application/json']);

    $createRes->assertStatus(201);

    $student = Student::where('email', 'kemi.ade@example.test')->firstOrFail();
    expect($student->profile_picture)->toStartWith('student_profile_pictures/');
    Storage::disk('public')->assertExists($student->profile_picture);

    // Edit student image using POST + _method=PUT (multipart/form-data)
    $editPhoto = UploadedFile::fake()->image('student-updated.png');

    $updateRes = $this->withHeaders(['Authorization' => "Bearer {$adminToken}"])
        ->post("/api/admin/students/{$student->id}", [
            '_method' => 'PUT',
            'firstname' => 'Kemi-Edited',
            'profile_picture' => $editPhoto,
        ], ['Accept' => 'application/json']);

    $updateRes->assertOk();

    $student->refresh();
    expect($student->firstname)->toBe('Kemi-Edited');
    expect($student->profile_picture)->toStartWith('student_profile_pictures/');
    Storage::disk('public')->assertExists($student->profile_picture);
});

it('allows authenticated guardians to update their own profile and picture', function () {
    Storage::fake('public');

    $guardian = Guardian::create([
        'firstname' => 'Chinedu',
        'surname' => 'Okafor',
        'email' => 'chinedu.guardian@example.test',
        'tel' => '+2348039998888',
        'password' => Hash::make('password123'),
        'gender' => 'male',
        'location' => 'Lagos',
        'address' => '5 Old Street',
    ]);

    $token = $guardian->createToken('guardian-token')->plainTextToken;
    $photo = UploadedFile::fake()->image('guardian-avatar.png');

    $response = $this->withHeaders(['Authorization' => "Bearer {$token}"])
        ->post('/api/guardians/profile/update', [
            'firstname' => 'Chinedu-Updated',
            'location' => 'Abuja, Nigeria',
            'profile_picture' => $photo,
        ], ['Accept' => 'application/json']);

    $response->assertOk()
        ->assertJsonPath('guardian.firstname', 'Chinedu-Updated')
        ->assertJsonPath('guardian.location', 'Abuja, Nigeria');

    $guardian->refresh();
    expect($guardian->profile_picture)->toStartWith('guardian_profile_pictures/');
    Storage::disk('public')->assertExists($guardian->profile_picture);
});
