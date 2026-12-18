<?php

namespace App\Http\Controllers;

use Carbon\Carbon;
use App\Models\Course;
use App\Models\CoursesEnrollment;
use App\Models\Payment;
use App\Models\Student;
use App\Models\Staff;
use App\Models\Subject;
use App\Models\SubjectsEnrollment;
use App\Models\StudentSubjectChange;
use App\Models\EmailVerification;
use App\Models\Guardian;
use App\Notifications\ContactChangeOtpNotification;
use App\Notifications\StudentEmailVerification;
use App\Notifications\StudentPasswordReset;
use App\Services\BulkSMSService;
use App\Services\EmailVerificationService;
use App\Services\OnboardingAchievementService;
use App\Services\StudentNotificationService;
use App\Support\PhoneNumber;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Support\Str;

class StudentController extends Controller
{
    public function learningStreak(Request $request)
    {
        $student = $request->user();
        $progress = $student->achievementProgress()
            ->where('progress_key', 'learning_streak')
            ->whereNull('subject_id')
            ->first();
        $metadata = $progress?->metadata ?? [];

        $lastActivityDate = $metadata['last_activity_date'] ?? null;
        $timezone = $metadata['timezone'] ?? 'Africa/Lagos';
        $ongoingStreak = $progress?->integer_value ?? 0;

        if ($lastActivityDate && ! now($timezone)->startOfDay()->subDay()->lte(
            \Carbon\Carbon::parse($lastActivityDate, $timezone)->startOfDay()
        )) {
            $ongoingStreak = 0;
        }

        return response()->json([
            'success' => true,
            'data' => [
                'ongoing_streak' => (int) $ongoingStreak,
                'max_streak' => (int) ($metadata['maximum_streak'] ?? 0),
                'last_activity_date' => $lastActivityDate,
                'streak_started_date' => $metadata['streak_started_date'] ?? null,
                'timezone' => $metadata['timezone'] ?? 'Africa/Lagos',
            ],
        ]);
    }

    /**
     * Login
     **/
    public function login(Request $request)
    {
        // 1️⃣ Validate input
        $validator = Validator::make($request->all(), [
            'entry' => 'required|string',
            'password' => 'required|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Login Fails',
                'errors' => $validator->errors(),
            ], 400);
        }

        try {
            // Create unique throttle key
            $throttleKey = Str::lower($request->input('entry')) . '|' . $request->ip();

            // Check if user is rate limited
            if (RateLimiter::tooManyAttempts($throttleKey, 5)) {

                $seconds = RateLimiter::availableIn($throttleKey);

                return response()->json([
                    'message' => "Too many login attempts. Please try again in {$seconds} seconds."
                ], 429);
            }
            //  Fetch student
            $student = Student::where('email', $request->entry)->orWhere('tel', $request->entry)->first();

            if (!$student) {
                return response()->json([
                    'message' => 'Login Fails',
                    'errors' => 'Student not found, please register ' . $request->entry,
                ], 403);
            }

            // Check password
            if (!Hash::check($request->password, $student->password)) {
                RateLimiter::hit($throttleKey, 60); // lock attempt for 60 seconds

                return response()->json([
                    'message' => 'Login Fails',
                    'errors' => 'Invalid Login Credentials',
                ], 403);
            }

            // Restrict login if email not verified
            if (is_null($student->email_verified_at) && is_null($student->tel_verified_at)) {
                return response()->json([
                    'message' => 'Please verify your email address before logging in.',
                    'verification_required' => 'email',
                ], 403);
            }

            // 8. Clear rate limiter after successful login
            RateLimiter::clear($throttleKey);

            //Clearing the token
            $student->tokens()->delete();

            // Create Sanctum token
            $token = $student->createToken('student-token')->plainTextToken;

            StudentNotificationService::notify($student, 'login');

            return response()->json([
                'message' => 'Login successful.',
                'token' => $token,
                'student' => $student,
            ], 200);
        } catch (\Exception $error) {
            return response()->json([
                'message' => 'Login Fails',
                'errors' => $error->getMessage(),
            ], 500);
        }
    }

    /**
     * logout.
     **/
    public function logout(Request $request)
    {
        $request->user()->tokens()->delete();
        StudentNotificationService::notify($request->user(), 'logout');

        return response()->json([
            'message' => 'Logged out successfully.',
        ]);
    }

    /**
     * Forget Password - Send OTP to email or phone
     **/
    public function forgetPassword(Request $request)
    {
        try {
            $request->validate([
                'email' => 'nullable|email|exists:students,email|required_without:tel',
                'tel' => [
                    'nullable',
                    'string',
                    'exists:students,tel',
                    'required_without:email',
                    PhoneNumber::validationRule(),
                ],
            ]);

            // Find student by email or phone
            $student = null;
            if ($request->email) {
                $student = Student::where('email', $request->email)->first();
            } elseif ($request->tel) {
                $student = Student::where('tel', $request->tel)->first();
            }

            if (!$student) {
                return response()->json([
                    'message' => 'Student not found.',
                ], 404);
            }

            DB::beginTransaction();
            // try {

            // Send OTP based on available contact method
            if ($student->email) {
                $this->sendPasswordResetEmail($student);
            }

            if ($student->tel) {
                $this->sendPasswordResetOtp($student->tel);
            }

            DB::commit();
            StudentNotificationService::notify($student, 'forget password');

            return response()->json([
                'message' => 'Password reset OTP sent successfully.',
            ], 200);
        } catch (\Throwable $e) {
            DB::rollBack();

            return response()->json([
                'message' => 'Failed to send password reset OTP.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Change Password using OTP
     **/
    public function changePassword(Request $request)
    {
        try {
            $request->validate([
                'email' => 'nullable|email|exists:students,email|required_without:tel',
                'tel' => [
                    'nullable',
                    'string',
                    'exists:students,tel',
                    'required_without:email',
                    PhoneNumber::validationRule(),
                ],
                'otp' => 'required|string',
                'password' => [
                    'required',
                    'string',
                    'min:8',
                    'same:confirmPassword',
                ],
                'confirmPassword' => [
                    'required',
                    'string',
                    'min:8',
                    'same:password',
                ],
            ]);

            // Find student by email or phone
            $student = null;
            if ($request->email) {
                $student = Student::where('email', $request->email)->first();
            } elseif ($request->tel) {
                $student = Student::where('tel', $request->tel)->first();
            }

            if (!$student) {
                return response()->json([
                    'message' => 'Student not found.',
                ], 404);
            }

            // try {
            DB::beginTransaction();

            // Verify OTP based on contact method
            if ($request->email) {
                $record = EmailVerification::where('verifiable_type', Student::class)
                    ->where('verifiable_id', $student->id)
                    ->where('token', $request->otp)
                    ->where('expires_at', '>', now())
                    ->first();

                if (!$record) {
                    DB::rollBack();

                    return response()->json([
                        'message' => 'Invalid or expired OTP.',
                    ], 400);
                }

                $record->delete();
            } elseif ($request->tel) {
                $otpRecord = DB::table('phone_otps')->where('tel', $student->tel)->latest()->first();

                if (!$otpRecord) {
                    DB::rollBack();

                    return response()->json([
                        'message' => 'OTP not found.',
                    ], 400);
                }

                if (Carbon::parse($otpRecord->expires_at)->isPast()) {
                    DB::rollBack();

                    return response()->json([
                        'message' => 'OTP expired.',
                    ], 400);
                }

                if (!Hash::check($request->otp, $otpRecord->code)) {
                    DB::rollBack();

                    return response()->json([
                        'message' => 'Invalid OTP.',
                    ], 400);
                }

                DB::table('phone_otps')->where('tel', $otpRecord->tel)->delete();
            }

            // Update password
            $student->update([
                'password' => Hash::make($request->password),
            ]);

            DB::commit();

            StudentNotificationService::notify($student, 'change password');

            return response()->json([
                'message' => 'Password changed successfully.',
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();

            return response()->json([
                'message' => 'Failed to change password.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Update student profile information
     * Allows authenticated students to update their profile (excluding email, tel and department)
     **/
    public function update(Request $request, $id = null)
    {
        DB::beginTransaction();

        try {
            // 1. Resolve student to update
            $targetId = $id ?: $request->input('student_id') ?: $request->input('id');
            $authUser = $request->user();

            if ($targetId) {
                $student = Student::find($targetId);
            } else if ($authUser instanceof Student) {
                $student = $authUser;
            } else {
                $student = null;
            }

            if (!$student) {
                DB::rollBack();

                return response()->json([
                    'message' => 'Student not found.',
                ], 404);
            }

            // 2. Validate input
            $validator = Validator::make($request->all(), [
                'firstname' => 'nullable|string|max:50',
                'middlename' => 'nullable|string|max:50',
                'surname' => 'nullable|string|max:50',
                'gender' => 'nullable|string|in:male,female,others',
                'profile_picture' => $request->hasFile('profile_picture')
                    ? 'nullable|image|mimes:jpeg,png,jpg,gif,webp|max:2048'
                    : 'nullable',
                'date_of_birth' => 'nullable|date|before:today',
                'location' => 'nullable|string',
                'address' => 'nullable|string',
                'department' => 'nullable|string|max:100',
                'email' => 'nullable|email|max:100',
                'tel' => 'nullable|string|max:25',
            ]);

            if ($validator->fails()) {
                DB::rollBack();

                return response()->json([
                    'errors' => $validator->errors(),
                    'message' => 'Validation failed.',
                ], 422);
            }

            $data = $validator->validated();

            $fields = ['firstname', 'middlename', 'surname', 'gender', 'profile_picture', 'date_of_birth', 'location', 'address', 'department'];
            $oldValues = $student->only($fields);

            // 3. Handle profile picture upload if provided
            if ($request->hasFile('profile_picture')) {
                $file = $request->file('profile_picture');
                $path = $file->store('student_profile_pictures', 'public');
                $data['profile_picture'] = $path;
            }

            // 4. Build update payload
            $updateData = [
                'firstname' => array_key_exists('firstname', $data) ? $data['firstname'] : $student->firstname,
                'middlename' => array_key_exists('middlename', $data) ? $data['middlename'] : $student->middlename,
                'surname' => array_key_exists('surname', $data) ? $data['surname'] : $student->surname,
                'gender' => array_key_exists('gender', $data) ? $data['gender'] : $student->gender,
                'date_of_birth' => array_key_exists('date_of_birth', $data) ? $data['date_of_birth'] : $student->date_of_birth,
                'location' => array_key_exists('location', $data) ? $data['location'] : $student->location,
                'address' => array_key_exists('address', $data) ? $data['address'] : $student->address,
                'department' => array_key_exists('department', $data) ? $data['department'] : $student->department,
            ];

            if (isset($data['profile_picture'])) {
                $updateData['profile_picture'] = $data['profile_picture'];
            }

            // Allow email/tel update if provided and unique
            if ($request->filled('email') && $request->input('email') !== $student->email) {
                $emailExists = Student::where('email', $request->input('email'))->where('id', '!=', $student->id)->exists();
                if (!$emailExists) {
                    $updateData['email'] = $request->input('email');
                }
            }

            if ($request->filled('tel') && $request->input('tel') !== $student->tel) {
                $telExists = Student::where('tel', $request->input('tel'))->where('id', '!=', $student->id)->exists();
                if (!$telExists) {
                    $updateData['tel'] = $request->input('tel');
                }
            }

            $student->update($updateData);

            if (class_exists(OnboardingAchievementService::class)) {
                try {
                    app(OnboardingAchievementService::class)
                        ->awardProfileIfComplete($student->fresh());
                } catch (\Throwable $ignored) {
                }
            }

            // Collect changes
            $changes = [];
            foreach ($fields as $field) {
                $newValue = $data[$field] ?? ($oldValues[$field] ?? null);
                if ($newValue !== ($oldValues[$field] ?? null)) {
                    $changes[$field] = ['from' => $oldValues[$field] ?? null, 'to' => $newValue];
                }
            }

            DB::commit();

            try {
                StudentNotificationService::notify($student, 'update profile', $changes);
            } catch (\Throwable $ignored) {
            }

            return response()->json([
                'success' => true,
                'message' => 'Profile updated successfully.',
                'student' => $student->fresh(),
                'data' => $student->fresh(),
            ], 200);
        } catch (\Throwable $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => 'Failed to update profile.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    // Version 1: Basic registration with separate biodata completion
    public function registerWithBiodata(Request $request)
    {
        if ($request->filled('tel')) {
            $request->merge(['tel' => PhoneNumber::sanitize($request->input('tel'))]);
        }

        // 1. Validate everything
        $validator = Validator::make($request->all(), [
            // Auth fields
            'email' => 'nullable|email|unique:students,email|required_without:tel',
            'tel' => [
                'nullable',
                'string',
                'unique:students,tel',
                'required_without:email',
                PhoneNumber::validationRule(),
            ],
            'password' => [
                'required',
                'string',
                'min:8',
                'same:confirmPassword',
            ],
            'confirmPassword' => 'required|string|min:8|same:password',

            // Biodata fields
            'firstname' => 'required|string|max:50',
            'surname' => 'required|string|max:50',
            'gender' => 'required|string|in:male,female,others',
            'profile_picture' => 'nullable|image|mimes:jpeg,png,jpg,gif|max:2048',
            'date_of_birth' => 'required|date|before:today',
            'location' => 'required|string',
            'address' => 'nullable|string',
            'department' => 'required|string',
            'guardian_id' => 'nullable|exists:guardians,id',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'errors' => $validator->errors(),
                'message' => 'Registration failed.',
            ], 422);
        }

        DB::beginTransaction();

        try {
            $data = $validator->validated();

            /**
             * 2. Create student
             */
            $student = Student::create([
                'email' => $data['email'] ?? null,
                'tel' => $data['tel'] ?? null,
                'password' => Hash::make($data['password']),
            ]);

            /**
             * ⚠️ IMPORTANT DESIGN DECISION
             * 
             * You CANNOT enforce verification here yet,
             * because verification happens AFTER this request.
             * 
             * So we store biodata but mark user as "pending verification"
             */

            /**
             * 3. Handle profile picture
             */
            if ($request->hasFile('profile_picture')) {
                $file = $request->file('profile_picture');
                $path = $file->store('student_profile_pictures', 'public');
                $data['profile_picture'] = $path;
            }

            /**
             * 4. Save biodata
             */
            $student->update([
                'firstname' => $data['firstname'],
                'surname' => $data['surname'],
                'gender' => $data['gender'],
                'profile_picture' => $data['profile_picture'] ?? null,
                'date_of_birth' => $data['date_of_birth'],
                'location' => $data['location'],
                'address' => $data['address'] ?? null,
                'department' => $data['department'],
            ]);

            $guardianIds = [];

            \Log::info('Student Registration Request Data:', ['data' => $data]);
            
            if (!empty($data['guardian_id'])) {
                $guardianIds[] = (int) $data['guardian_id'];
            }
            
            if ($request->user() instanceof Guardian) {
                $guardianIds[] = $request->user()->id;
            }
            
            $guardianIds = array_unique($guardianIds);
            
            \Log::info('Guardian IDs to sync:', ['ids' => $guardianIds]);
            
            foreach ($guardianIds as $guardianId) {
                $student->guardians()->syncWithoutDetaching([
                    $guardianId => ['relationship' => 'parent'],
                ]);
            }

            $onboardingAchievements = app(OnboardingAchievementService::class);
            $accountAward = $onboardingAchievements->accountCreated($student);

            DB::commit();

            /**
             * 5. Trigger verification notifications (outside the DB transaction to avoid blocking locks)
             */
            if ($student->email) {
                try {
                    app(EmailVerificationService::class)->send($student);
                } catch (\Throwable $mailError) {
                    \Illuminate\Support\Facades\Log::warning('Failed to send student verification email during registration', [
                        'student_id' => $student->id,
                        'email' => $student->email,
                        'error' => $mailError->getMessage(),
                    ]);
                }
            }

            if ($student->tel) {
                try {
                    $this->dispatchStudentPhoneOtp($student->tel);
                } catch (\Throwable $smsError) {
                    \Illuminate\Support\Facades\Log::warning('Failed to send student phone OTP during registration', [
                        'student_id' => $student->id,
                        'tel' => $student->tel,
                        'error' => $smsError->getMessage(),
                    ]);
                }
            }

            return response()->json([
                'message' => 'Registration successful. Please verify your email or phone.',
                'student' => $student->fresh(),
                'new_achievement' => $this->formatAchievement($accountAward),
            ], 201);
        } catch (\Throwable $e) {
            DB::rollBack();

            return response()->json([
                'message' => 'Registration failed.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /*
     * Request contact change (email or phone)
     * Requires authentication - uses current user to find the request
     * Validates input, checks for existing pending requests, generates OTP, sends notification, and stores request in DB
     *
     */
    public function requestContactChange(Request $request)
    {
        try {
            $student = auth('sanctum')->user();

            if (!$student) {
                return response()->json([
                    'message' => 'Unauthorized. Please login first.',
                ], 401);
            }

            /*
            |--------------------------------------------------------------------------
            | 1. Validate Input
            |--------------------------------------------------------------------------
            */

            $validator = Validator::make($request->all(), [
                'type' => 'required|in:phone,email',
                'value' => 'required|string',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'message' => 'Validation failed',
                    'errors' => $validator->errors(),
                ], 422);
            }

            $type = $request->type;
            $value = $request->value;

            /*
            |--------------------------------------------------------------------------
            | 2. Type-Specific Validation
            |--------------------------------------------------------------------------
            */

            if ($type === 'phone') {
                Validator::make($request->all(), [
                    'value' => [
                        PhoneNumber::validationRule(),
                        'unique:students,tel',
                        'different:tel',
                    ],
                ])->validate();
            }

            if ($type === 'email') {
                Validator::make($request->all(), [
                    'value' => [
                        'email',
                        'unique:students,email',
                        'different:email',
                    ],
                ])->validate();
            }

            DB::beginTransaction();

            /*
            |--------------------------------------------------------------------------
            | 3. Prevent OTP Spam
            |--------------------------------------------------------------------------
            */

            $existingRequest = DB::table('contact_change_requests')
                ->where('requestable_type', Student::class)
                ->where('requestable_id', $student->id)
                ->where('change_type', $type)
                ->where('is_verified', false)
                ->where('otp_expires_at', '>', now())
                ->first();

            if ($existingRequest) {
                DB::rollBack();

                return response()->json([
                    'message' => 'OTP already sent. Please wait.',
                    'expires_at' => $existingRequest->otp_expires_at,
                ], 429);
            }

            /*
            |--------------------------------------------------------------------------
            | 4. Clean Previous Requests
            |--------------------------------------------------------------------------
            */

            DB::table('contact_change_requests')
                ->where('requestable_type', Student::class)
                ->where('requestable_id', $student->id)
                ->where('change_type', $type)
                ->delete();

            /*
            |--------------------------------------------------------------------------
            | 5. Generate OTP
            |--------------------------------------------------------------------------
            */

            $code = rand(100000, 999999);

            /*
            |--------------------------------------------------------------------------
            | 6. Send OTP
            |--------------------------------------------------------------------------
            */

            if ($type === 'email') {

                // 🔥 REAL EMAIL SENDING
                Notification::route('mail', $value)
                    ->notify(new ContactChangeOtpNotification($code, 'email'));
            } else {

                app(BulkSMSService::class)->sendSMS(
                    $value,
                    "Your Tutorial Center phone change verification code is {$code}. It expires in 10 minutes."
                );
                logger()->info("SMS OTP to {$value}: {$code}");
            }

            /*
            |--------------------------------------------------------------------------
            | 7. Store Request
            |--------------------------------------------------------------------------
            */

            DB::table('contact_change_requests')->insert([
                'requestable_type' => Student::class,
                'requestable_id' => $student->id,
                'change_type' => $type,
                'new_value' => $value,
                'otp_code' => $code,
                'otp_expires_at' => now()->addMinutes(10),
                'is_verified' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::commit();

            /*
            |--------------------------------------------------------------------------
            | 8. Send Notification
            |--------------------------------------------------------------------------
            */

            StudentNotificationService::notify(
                $request->user(),
                'contact change request',
                [
                    'change type' => $type,
                    'new value' => $value,
                    'requested at' => now()->toDateTimeString(),
                ]
            );

            return response()->json([
                'message' => "OTP sent successfully to your {$type}.",
                'type' => $type,
                'value' => $value,
                'expires_in_minutes' => 10,
            ], 200);
        } catch (\Throwable $e) {

            DB::rollBack();

            return response()->json([
                'message' => 'Failed to send OTP.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /*
     * Confirm contact change with OTP
     * Requires authentication - uses current user to find the request
     **/
    public function confirmContactChange(Request $request)
    {
        try {
            /*
            |--------------------------------------------------------------------------
            | 1. Validate Input
            |--------------------------------------------------------------------------
            */

            $request->validate([
                'type' => 'required|in:phone,email',
                'otp' => 'required|string|size:6',
                'value' => 'required|string', // important for extra security
            ], [
                'type.required' => 'Change type is required.',
                'type.in' => 'Invalid change type.',
                'otp.required' => 'OTP is required.',
                'otp.size' => 'OTP must be 6 digits.',
                'value.required' => 'Value is required.',
            ]);

            DB::beginTransaction();

            try {
                /*
                |--------------------------------------------------------------------------
                | 2. Find Matching Request (STRICT MATCH)
                |--------------------------------------------------------------------------
                */

                $changeRequest = DB::table('contact_change_requests')
                    ->where('change_type', $request->type)
                    ->where('otp_code', $request->otp)
                    ->where('new_value', $request->value)
                    ->where('is_verified', false)
                    ->latest()
                    ->lockForUpdate() // 🔒 prevents race condition
                    ->first();

                if (!$changeRequest) {
                    DB::rollBack();

                    return response()->json([
                        'message' => 'Invalid or already used OTP.',
                    ], 400);
                }

                /*
                |--------------------------------------------------------------------------
                | 3. Check Expiry
                |--------------------------------------------------------------------------
                */

                if (Carbon::parse($changeRequest->otp_expires_at)->isPast()) {

                    DB::table('contact_change_requests')
                        ->where('id', $changeRequest->id)
                        ->delete();

                    DB::rollBack();

                    return response()->json([
                        'message' => 'OTP has expired. Please request a new one.',
                    ], 400);
                }

                /*
                |--------------------------------------------------------------------------
                | 4. Get Student
                |--------------------------------------------------------------------------
                */

                $student = Student::find($changeRequest->requestable_id);

                if (!$student) {
                    DB::rollBack();

                    return response()->json([
                        'message' => 'Student not found.',
                    ], 404);
                }

                /*
                |--------------------------------------------------------------------------
                | 5. Store Old Value
                |--------------------------------------------------------------------------
                */

                $oldValue = $request->type === 'phone'
                    ? $student->tel
                    : $student->email;

                /*
                |--------------------------------------------------------------------------
                | 6. Apply Update Dynamically
                |--------------------------------------------------------------------------
                */

                if ($request->type === 'phone') {
                    $student->update([
                        'tel' => $changeRequest->new_value,
                        'tel_verified_at' => now(),
                    ]);
                }

                if ($request->type === 'email') {
                    $student->update([
                        'email' => $changeRequest->new_value,
                        'email_verified_at' => now(),
                    ]);
                }

                /*
                |--------------------------------------------------------------------------
                | 7. Mark Request as Verified
                |--------------------------------------------------------------------------
                */

                DB::table('contact_change_requests')
                    ->where('id', $changeRequest->id)
                    ->update([
                        'is_verified' => true,
                        'updated_at' => now(),
                    ]);

                /*
                |--------------------------------------------------------------------------
                | 8. Cleanup Old OTP Records
                |--------------------------------------------------------------------------
                */

                if ($request->type === 'phone') {
                    DB::table('phone_otps')
                        ->where('tel', $oldValue)
                        ->delete();
                }

                if ($request->type === 'email') {
                    DB::table('email_otps')
                        ->where('email', $oldValue)
                        ->delete();
                }

                DB::commit();
                StudentNotificationService::notify(
                    $request->user(),
                    'confirm contact change',
                    [
                        'change type' => $$request->type,
                        'old value' => $oldValue,
                        'new value' => $changeRequest->new_value,
                        'changed at' => now()->toDateTimeString(),
                    ]
                );

                return response()->json([
                    'message' => ucfirst($request->type) . ' updated successfully.',
                    'type' => $request->type,
                    'new_value' => $changeRequest->new_value,
                    'verified_at' => now(),
                ], 200);
            } catch (\Throwable $e) {
                DB::rollBack();
                throw $e;
            }
        } catch (\Throwable $e) {

            return response()->json([
                'message' => 'Failed to confirm contact change.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }


























    /**
     * Summary of sendEmailVerification
     **/
    protected function sendEmailVerification(Model $user): void
    {
        // Remove existing verification records
        EmailVerification::where('verifiable_type', get_class($user))
            ->where('verifiable_id', $user->id)
            ->delete();

        // $token = Str::uuid();
        $token = rand(100000, 999999);

        EmailVerification::create([
            'verifiable_type' => get_class($user),
            'verifiable_id' => $user->id,
            'token' => $token,
            'expires_at' => now()->addMinutes(30),
        ]);

        $user->notify(new StudentEmailVerification($token));
    }

    /**
     * Summary of verifyEmail
     **/
    public function verifyEmail(Request $request)
    {
        try {
            $request->validate([
                'token' => 'required|string',
            ]);

            $record = EmailVerification::where('token', $request->token)
                ->where('expires_at', '>', now())
                ->first();

            if (!$record) {
                return response()->json([
                    'message' => 'Invalid or expired verification link.',
                ], 400);
            }

            $user = $record->verifiable;

            if (!$user) {
                return response()->json([
                    'message' => 'User not found for this verification token.',
                ], 404);
            }

            $user->update([
                'email_verified_at' => now(),
            ]);

            $profileAward = app(OnboardingAchievementService::class)
                ->awardProfileIfComplete($user->fresh());

            $record->delete();

            return response()->json([
                'message' => 'Email verified successfully.',
                'new_achievement' => $this->formatAchievement($profileAward),
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'message' => 'Email verification failed.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Summary of resendEmailVerification
     **/
    public function resendEmailVerification(Request $request)
    {
        DB::beginTransaction();
        try {
            $request->validate([
                'email' => 'required|email|exists:students,email',
            ]);

            $student = Student::where('email', $request->email)->first();

            if (!$student) {
                return response()->json([
                    'message' => 'Student not found.',
                ], 404);
            }

            if ($student->email_verified_at) {
                return response()->json([
                    'message' => 'Email is already verified.',
                ], 400);
            }


            EmailVerification::where('verifiable_type', Student::class)
                ->where('verifiable_id', $student->id)
                ->delete();

            app(EmailVerificationService::class)->send($student);

            DB::commit();

            return response()->json([
                'message' => 'Verification email resent successfully.',
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();

            return response()->json([
                'message' => 'Failed to resend verification email.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Summary of sendPhoneOtp
     **/
    /**
     * Dispatch student phone OTP via BulkSMSService
     */
    protected function dispatchStudentPhoneOtp(string $tel): void
    {
        DB::beginTransaction();

        try {
            // 1. Delete any existing OTPs for this phone
            DB::table('phone_otps')
                ->where('tel', $tel)
                ->delete();

            // 2. Generate OTP
            $code = random_int(100000, 999999);

            $message = "Your Tutorial Center verification code is {$code}. It expires in 10 minutes.";

            // 3. Send SMS via BulkSMSService
            try {
                app(BulkSMSService::class)->sendSMS($tel, $message);
            } catch (\Throwable $smsEx) {
                \Illuminate\Support\Facades\Log::error("BulkSMS dispatch failed for {$tel}: " . $smsEx->getMessage());
                if (app()->isLocal() || config('services.bulksms.sandbox')) {
                    \Illuminate\Support\Facades\Log::warning("DEV/SANDBOX OTP fallback for {$tel}: {$code}");
                } else {
                    throw $smsEx;
                }
            }

            // 4. Save OTP
            DB::table('phone_otps')->insert([
                'tel' => $tel,
                'code' => Hash::make($code),
                'expires_at' => Carbon::now()->addMinutes(10),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::commit();

            logger()->info("Student OTP sent to {$tel}: {$code}");
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }
    }

    /**
     * Send phone OTP (Supports both HTTP Request and direct phone string invocation)
     */
    public function sendPhoneOtp($requestOrTel)
    {
        if (is_string($requestOrTel)) {
            $this->dispatchStudentPhoneOtp($requestOrTel);
            return null;
        }

        try {
            $requestOrTel->validate([
                'tel' => ['required', 'string'],
            ]);

            $this->dispatchStudentPhoneOtp($requestOrTel->tel);

            return response()->json([
                'success' => true,
                'message' => 'OTP sent successfully.',
            ]);
        } catch (\Throwable $error) {
            return response()->json([
                'success' => false,
                'message' => $error->getMessage() ?: 'Failed to send OTP.',
            ], 500);
        }
    }

    /**
     * Summary of verifyPhoneOtp
     **/
    public function verifyPhoneOtp(Request $request)
    {
        try {
            $request->validate([
                'tel' => 'required|string|exists:students,tel',
                'otp' => 'required|string',
            ]);

            $student = Student::where('tel', $request->tel)->first();

            if ($student->tel_verified_at) {
                return response()->json([
                    'message' => 'Phone number already verified.',
                ], 400);
            }

            $otpRecord = DB::table('phone_otps')->where('tel', $student->tel)->latest()->first();

            if (!$otpRecord) {
                return response()->json([
                    'message' => 'OTP not found.',
                ], 400);
            }

            if (Carbon::parse($otpRecord->expires_at)->isPast()) {
                return response()->json([
                    'message' => 'OTP expired.',
                ], 400);
            }

            // if ($otpRecord->expires_at->isPast()) {
            //     return response()->json([
            //         'message' => 'OTP expired.',
            //     ], 400);
            // }

            if (!Hash::check($request->otp, $otpRecord->code)) {
                return response()->json([
                    'message' => 'Invalid OTP.',
                ], 400);
            }

            DB::transaction(function () use ($student, $otpRecord) {
                $student->update([
                    'tel_verified_at' => now(),
                ]);

                DB::table('phone_otps')->where('tel', $otpRecord->tel)->delete();
            });

            $profileAward = app(OnboardingAchievementService::class)
                ->awardProfileIfComplete($student->fresh());

            return response()->json([
                'message' => 'Phone number verified successfully.',
                'new_achievement' => $this->formatAchievement($profileAward),
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'message' => 'Phone verification failed.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Summary of resendPhoneOtp
     **/
    public function resendPhoneOtp(Request $request)
    {
        try {
            $request->validate([
                'tel' => 'required|string|exists:students,tel',
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'message' => 'Validation failed.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 422);
        }

        $student = Student::where('tel', $request->tel)->first();
        if (!$student) {
            return response()->json([
                'message' => 'Student not found.',
            ], 404);
        }

        if ($student->tel_verified_at) {
            return response()->json([
                'message' => 'Phone number already verified.',
            ], 400);
        }



        try {
            DB::beginTransaction();

            $this->dispatchStudentPhoneOtp($student->tel);
            DB::commit();

            return response()->json([
                'message' => 'OTP sent successfully.',
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();

            return response()->json([
                'message' => 'Failed to send OTP. Try again.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Send password reset email
     **/
    protected function sendPasswordResetEmail(Student $student): void
    {
        // Remove existing password reset records for this user
        EmailVerification::where('verifiable_type', Student::class)
            ->where('verifiable_id', $student->id)
            ->delete();

        $token = rand(100000, 999999);

        EmailVerification::create([
            'verifiable_type' => Student::class,
            'verifiable_id' => $student->id,
            'token' => $token,
            'expires_at' => now()->addMinutes(30),
        ]);

        // Send password reset notification (you'll need to create this notification)
        $student->notify(new StudentPasswordReset($token));
    }

    /**
     * Send password reset OTP to phone
     **/
    protected function sendPasswordResetOtp(string $tel): void
    {
        // Delete any existing OTPs for this phone
        DB::table('phone_otps')
            ->where('tel', $tel)
            ->delete();

        $code = random_int(100000, 999999);
        $message = "Your Tutorial Center password reset code is {$code}. It expires in 10 minutes.";

        app(BulkSMSService::class)->sendSMS($tel, $message);

        DB::table('phone_otps')->insert([
            'tel' => $tel,
            'code' => Hash::make($code),
            'expires_at' => Carbon::now()->addMinutes(10),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        logger()->info("Password reset OTP for {$tel} is {$code}");
    }

    /**
     * Resend OTP for phone number change
     * Requires authentication
     **/
    public function resendPhoneChangeOtp(Request $request)
    {
        try {
            $student = auth('sanctum')->user();

            if (!$student) {
                return response()->json([
                    'message' => 'Unauthorized. Please login first.',
                ], 401);
            }

            DB::beginTransaction();

            try {
                // 1. Check if there's a pending phone change request
                $changeRequest = DB::table('contact_change_requests')
                    ->where('requestable_type', Student::class)
                    ->where('requestable_id', $student->id)
                    ->where('change_type', 'phone')
                    ->latest()
                    ->first();

                if (!$changeRequest) {
                    DB::rollBack();

                    return response()->json([
                        'message' => 'No pending phone change request found.',
                    ], 400);
                }

                // 2. Generate new OTP
                $code = random_int(100000, 999999);
                $message = "Your phone number change verification code is {$code}. It expires in 10 minutes.";

                // 3. Send SMS via BulkSMSService
                app(BulkSMSService::class)->sendSMS($changeRequest->new_value, $message);

                // 4. Update the contact change request with new OTP
                DB::table('contact_change_requests')
                    ->where('id', $changeRequest->id)
                    ->update([
                        'otp_code' => $code,
                        'otp_expires_at' => Carbon::now()->addMinutes(10),
                        'updated_at' => now(),
                    ]);

                DB::commit();

                // TEMP: log instead of sending SMS
                logger()->info("Phone change OTP resent for {$changeRequest->new_value} is {$code}");

                return response()->json([
                    'message' => 'OTP resent successfully to your new phone number.',
                    'new_tel' => $changeRequest->new_value,
                    'expires_in_minutes' => 10,
                ], 200);
            } catch (\Throwable $e) {
                DB::rollBack();
                throw $e;
            }
        } catch (\Throwable $e) {
            return response()->json([
                'message' => 'Failed to resend OTP.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /*
     * (Admin) Delete staff using soft delete
     */
    public function destroy($id)
    {
        try {
            $student = Student::findOrFail($id);

            $student->delete();

            return response()->json([
                'message' => 'Student suspended successfully.',
                'student' => $student,
            ], 200);
        } catch (\Throwable $e) {
            return response()->json([
                'message' => 'Failed to suspend student.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /*
     * (Admin) Restore staff using soft delete
     */
    public function restore($id)
    {
        try {
            $student = Student::withTrashed()->findOrFail($id);
            $student->restore();

            return response()->json([
                'message' => 'Student restored successfully.',
                'student' => $student,
            ], 200);
        } catch (\Throwable $e) {
            return response()->json([
                'message' => 'Failed to restore student.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /*
     * Fetch all students (for admin use)
     */
    public function index(Request $request)
    {
        $search = trim($request->input('search', ''));
        $statusFilter = strtolower(trim($request->input('status', '')));
        $perPage = (int) $request->input('per_page', 10);
        $page = (int) $request->input('page', 1);
        $returnAll = $request->boolean('all') || !$request->has('page');

        // Base query with column selection on students
        $query = Student::withTrashed()
            ->select([
                'id',
                'firstname',
                'surname',
                'email',
                'tel',
                'profile_picture',
                'gender',
                'date_of_birth',
                'department',
                'location',
                'address',
                'email_verified_at',
                'tel_verified_at',
                'created_at',
                'updated_at',
                'deleted_at',
            ])
            ->with([
                'courseEnrollments' => function ($q) {
                    $q->select([
                        'id',
                        'student_id',
                        'course_id',
                        'status',
                        'start_date',
                        'end_date',
                        'created_at',
                        'enrollment_code',
                        'exam_track',
                        'billing_cycle',
                    ])->with([
                        'course:id,title,slug,price',
                        'subjects.subject:id,name',
                        'payments' => function ($pq) {
                            $pq->select([
                                'id',
                                'student_id',
                                'course_enrollment_id',
                                'amount',
                                'status',
                                'paid_at',
                                'created_at',
                                'gateway',
                            ])->orderBy('created_at', 'desc')->orderBy('id', 'desc');
                        },
                    ]);
                },
                'subjectEnrollments.subject:id,name',
                'payments' => function ($q) {
                    $q->select([
                        'id',
                        'student_id',
                        'course_enrollment_id',
                        'amount',
                        'currency',
                        'status',
                        'paid_at',
                        'created_at',
                        'gateway',
                        'billing_cycle',
                        'gateway_reference',
                    ])->orderBy('created_at', 'desc')->orderBy('id', 'desc');
                },
                'guardians:id,firstname,surname,tel',
                'advisors:staffs.id,staffs.firstname,staffs.surname',
            ]);

        // Search Filter (SQL indexed & relation aware)
        if ($search !== '') {
            $query->where(function ($sq) use ($search) {
                $sq->where('firstname', 'like', "%{$search}%")
                    ->orWhere('surname', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('tel', 'like', "%{$search}%")
                    ->orWhereHas('courseEnrollments', function ($ceq) use ($search) {
                        $ceq->where('enrollment_code', 'like', "%{$search}%");
                    });

                if (str_contains($search, ' ')) {
                    $parts = explode(' ', $search, 2);
                    $sq->orWhere(function ($fnQ) use ($parts) {
                        $fnQ->where('firstname', 'like', "%{$parts[0]}%")
                            ->where('surname', 'like', "%{$parts[1]}%");
                    });
                }
            });
        }

        // Support filtering for assigned students
        if ($request->boolean('assigned') || $request->boolean('assigned_to_me') || $request->input('filter') === 'assigned') {
            $staff = auth('staff')->user() ?? $request->user('staff') ?? auth()->user();
            $staffId = $staff?->id ?? $request->input('staff_id');
            if ($staffId) {
                $query->whereHas('advisors', function ($q) use ($staffId) {
                    $q->where('staffs.id', $staffId);
                });
            }
        } elseif ($request->input('advisor_id')) {
            $query->whereHas('advisors', function ($q) use ($request) {
                $q->where('staffs.id', $request->input('advisor_id'));
            });
        }

        // Status filter at SQL level
        if ($statusFilter === 'suspended') {
            $query->whereNotNull('deleted_at');
        } elseif ($statusFilter === 'active' || $statusFilter === 'inactive') {
            $query->whereNull('deleted_at');
        }

        // Order newest to oldest
        $query->orderBy('created_at', 'desc')->orderBy('id', 'desc');

        // Total count before pagination
        $totalMatching = (clone $query)->count();

        // Pagination or Full fetch
        if ($returnAll) {
            $students = $query->get();
            $currentPage = 1;
            $lastPage = 1;
            $perPage = $students->count();
        } else {
            $perPage = max(1, min(100, $perPage));
            $currentPage = max(1, $page);
            $students = $query->skip(($currentPage - 1) * $perPage)->take($perPage)->get();
            $lastPage = (int) ceil($totalMatching / $perPage);
        }

        // Format students (computing isActive strictly based on active unexpired payment)
        $now = Carbon::now();

        $formatted = $students->map(function ($student) use ($now) {
            $hasUnexpiredPayment = false;

            foreach ($student->payments as $p) {
                if (!in_array(strtolower($p->status), ['successful', 'paid'])) {
                    continue;
                }

                $paidAt = $p->paid_at ?: $p->created_at;
                $cycle = strtolower($p->billing_cycle ?: 'monthly');
                $days = match($cycle) {
                    'weekly' => 7,
                    'quarterly' => 90,
                    'semi_annual' => 180,
                    'annual' => 365,
                    default => 30,
                };
                
                $expiryFromPayment = $paidAt ? Carbon::parse($paidAt)->addDays($days) : null;
                $ce = $student->courseEnrollments->firstWhere('id', $p->course_enrollment_id);
                $expiryFromEnrollment = $ce?->end_date ? Carbon::parse($ce->end_date) : null;

                if (($expiryFromEnrollment && $expiryFromEnrollment->gte($now)) ||
                    ($expiryFromPayment && $expiryFromPayment->gte($now))) {
                    $hasUnexpiredPayment = true;
                    break;
                }
            }

            if (!$hasUnexpiredPayment) {
                $hasActiveFutureEnrollment = $student->courseEnrollments->contains(function ($ce) use ($now) {
                    return $ce->status === 'active' && $ce->end_date && Carbon::parse($ce->end_date)->gte($now);
                });
                $hasSuccessfulPayment = $student->payments->contains(function ($p) {
                    return in_array(strtolower($p->status), ['successful', 'paid']);
                });
                if ($hasActiveFutureEnrollment && $hasSuccessfulPayment) {
                    $hasUnexpiredPayment = true;
                }
            }

            // An active student is strictly a student who has paid and their payment is still on
            $isActive = $hasUnexpiredPayment && !$student->trashed();

            $activeCourseEnrollments = $student->courseEnrollments
                ->filter(function ($enrollment) use ($now) {
                    return $enrollment->status === 'active'
                        && (is_null($enrollment->end_date) || Carbon::parse($enrollment->end_date)->gte($now));
                });

            $pendingCourseEnrollments = $student->courseEnrollments
                ->filter(function ($enrollment) {
                    return $enrollment->status === 'pending';
                });

            $enrolledSubjects = $student->courseEnrollments
                ->where('status', 'active')
                ->flatMap(function ($enrollment) {
                    return $enrollment->subjects->map(function ($subEnrollment) {
                        return $subEnrollment->subject;
                    });
                })
                ->merge($student->subjectEnrollments->map(fn ($se) => $se->subject))
                ->filter()
                ->unique('id')
                ->values();

            $enrolledCourses = $activeCourseEnrollments
                ->map(fn ($ce) => $ce->course)
                ->filter()
                ->unique('id')
                ->values();

            $enrollmentStatus = 'inactive';
            if ($student->trashed()) {
                $enrollmentStatus = 'suspended';
            } elseif ($isActive) {
                $enrollmentStatus = 'active';
            } elseif ($pendingCourseEnrollments->isNotEmpty() || $student->payments->contains(function ($p) {
                if ($p->status !== 'pending') return false;
                if ($p->gateway === 'paystack') return false;
                if ($p->payment_method === 'bank_transfer') {
                    $claimedAt = $p->meta['bank_transfer']['claimed_paid_at'] ?? null;
                    return !empty($claimedAt);
                }
                return true;
            })) {
                $enrollmentStatus = 'pending_approval';
            } elseif ($student->courseEnrollments->contains(fn($ce) => in_array($ce->status, ['terminated', 'expired']))) {
                $enrollmentStatus = 'terminated';
            }

            $latestEnrollment = $student->courseEnrollments->sortByDesc('created_at')->first();
            $latestEndDate = $activeCourseEnrollments->sortByDesc('end_date')->first()?->end_date;

            $data = $student->toArray();
            $data['is_active'] = $isActive;
            $data['enrollment_status'] = $enrollmentStatus;
            $data['enrollment_code'] = $latestEnrollment?->enrollment_code;
            $data['latest_end_date'] = $latestEndDate;
            $data['enrolled_subjects'] = $enrolledSubjects;
            $data['enrolled_courses'] = $enrolledCourses;
            $data['pending_courses'] = $pendingCourseEnrollments->map(fn($ce) => [
                'id' => $ce->course?->id,
                'title' => $ce->course?->title,
                'enrollment_id' => $ce->id,
                'enrollment_code' => $ce->enrollment_code,
                'status' => $ce->status,
                'expires_at' => $ce->expires_at,
            ])->values();
            $data['subject_enrollments'] = $enrolledSubjects;

            return $data;
        });

        // Client-side status filter fallback if requested
        if ($statusFilter === 'active') {
            $formatted = $formatted->filter(fn($s) => $s['is_active'] && $s['enrollment_status'] !== 'suspended')->values();
        } elseif ($statusFilter === 'inactive') {
            $formatted = $formatted->filter(fn($s) => !$s['is_active'] && $s['enrollment_status'] !== 'suspended')->values();
        }

        // Fast platform statistics across all students
        $allStudentsForStats = Student::withTrashed()->with(['payments', 'courseEnrollments'])->get();
        $totalAll = $allStudentsForStats->count();
        $suspendedCount = 0;
        $activeCount = 0;
        $newThisMonth = 0;

        foreach ($allStudentsForStats as $sObj) {
            if ($sObj->trashed()) {
                $suspendedCount++;
                continue;
            }

            if ($sObj->created_at && Carbon::parse($sObj->created_at)->isCurrentMonth() && Carbon::parse($sObj->created_at)->isCurrentYear()) {
                $newThisMonth++;
            }

            $sStillOn = false;
            foreach ($sObj->payments as $p) {
                if (!in_array(strtolower($p->status), ['successful', 'paid'])) continue;
                $pPaidAt = $p->paid_at ?: $p->created_at;
                $pCycle = strtolower($p->billing_cycle ?: 'monthly');
                $pDays = match($pCycle) {
                    'weekly' => 7,
                    'quarterly' => 90,
                    'semi_annual' => 180,
                    'annual' => 365,
                    default => 30,
                };
                $pExp = $pPaidAt ? Carbon::parse($pPaidAt)->addDays($pDays) : null;
                $pCe = $sObj->courseEnrollments->firstWhere('id', $p->course_enrollment_id);
                $pCeEnd = $pCe?->end_date ? Carbon::parse($pCe->end_date) : null;

                if (($pCeEnd && $pCeEnd->gte($now)) || ($pExp && $pExp->gte($now))) {
                    $sStillOn = true;
                    break;
                }
            }

            if (!$sStillOn) {
                $hasCeFuture = $sObj->courseEnrollments->contains(fn($ce) => $ce->status === 'active' && $ce->end_date && Carbon::parse($ce->end_date)->gte($now));
                $hasPaidP = $sObj->payments->contains(fn($p) => in_array(strtolower($p->status), ['successful', 'paid']));
                if ($hasCeFuture && $hasPaidP) $sStillOn = true;
            }

            if ($sStillOn) {
                $activeCount++;
            }
        }

        $inactiveCount = max(0, $totalAll - $suspendedCount - $activeCount);

        return response()->json([
            'success' => true,
            'message' => 'Students retrieved successfully.',
            'students' => $formatted,
            'data' => $formatted,
            'pagination' => [
                'total' => $totalMatching,
                'per_page' => $perPage,
                'current_page' => $currentPage,
                'last_page' => $lastPage,
                'has_more' => $currentPage < $lastPage,
            ],
            'stats' => [
                'total' => $totalAll,
                'active' => $activeCount,
                'inactive' => $inactiveCount,
                'suspended' => $suspendedCount,
                'new_this_month' => $newThisMonth,
            ],
        ], 200);
    }

    /*
     * Fetch single student by ID (for admin use)
     */
    public function show($id)
    {
        $student = Student::withTrashed()
            // ->with([
            //     'guardians',
            //     'courseEnrollments.course',
            //     'courseEnrollments.course.subjects',
            //     'advisors',
            //     'attendances',
            // ])
            ->with([
                'guardians',
                'courseEnrollments.course.subjects',
                'courseEnrollments.subjects.subject',
                'courseEnrollments.payments' => function ($q) {
                    $q->orderBy('created_at', 'desc')->orderBy('id', 'desc');
                },
                'payments' => function ($q) {
                    $q->orderBy('created_at', 'desc')->orderBy('id', 'desc');
                },
                'advisors',
                'attendances',
            ])
            ->find($id);

        if (!$student) {
            return response()->json([
                'message' => 'Student not found.',
            ], 404);
        }

        $latestPendingPayment = $student->payments()->where('status', 'pending')->latest()->first();
        $pendingSubjectIds = $latestPendingPayment?->meta['bank_transfer']['subjects'] ?? [];
        $pendingSubjects = [];
        if (!empty($pendingSubjectIds)) {
            $ids = collect($pendingSubjectIds)->map(fn($item) => is_array($item) ? ($item['id'] ?? null) : $item)->filter()->toArray();
            $pendingSubjects = \App\Models\Subject::whereIn('id', $ids)->get();
        }

        $latestEnrollment = $student->courseEnrollments->sortByDesc('created_at')->first();

        return response()->json([
            'message' => 'Student retrieved successfully.',
            'student' => [
                'information' => $student,
                'guardians' => $student->guardians,
                'enrollment_code' => $latestEnrollment?->enrollment_code,
                'pending_subjects' => $pendingSubjects,
                'courses' => $student->courseEnrollments->map(function ($enrollment) {
                    return [
                        'enrollment_id' => $enrollment->id,
                        'enrollment_code' => $enrollment->enrollment_code,
                        'expires_at' => $enrollment->expires_at,
                        'paid_at' => $enrollment->paid_at,
                        'student_id' => $enrollment->student_id,
                        'course_id' => $enrollment->course_id,
                        'enrollment_status' => $enrollment->status ?? null,
                        'enrolled_at' => $enrollment->created_at,
                        // 'subjects' => $enrollment->course->subjects ?? [],
                        'subjects' => $enrollment->subjects
                            ->map(function ($subjectEnrollment) {
                                return [
                                    'subject_enrollment_id' => $subjectEnrollment->id,
                                    'subject_id' => $subjectEnrollment->subject->id,
                                    'progress' => $subjectEnrollment->progress,
                                    'subject' => $subjectEnrollment->subject,
                                ];
                            })
                            ->values(),
                        'course_information' => $enrollment->course,
                        'available_subjects' => $enrollment->course?->subjects ?? [],
                    ];
                }),
                // 'enrolled_subjects' => $student->courseEnrollments->flatMap(function ($enrollment) {
                //     return $enrollment->course->subjects ?? [];
                // })->unique('id')->values(),
                'enrolled_subjects' => $student->courseEnrollments
                    ->flatMap(function ($enrollment) {
                        return $enrollment->subjects->map(function ($subjectEnrollment) {
                            return $subjectEnrollment->subject;
                        });
                    })
                    ->unique('id')
                    ->values(),
                'advisors' => $student->advisors,
                'attendance' => $student->attendances,
            ],
        ], 200);
    }

    // Admin: Register a new student and grant complimentary course access
    public function createComplimentaryRegistration(Request $request)
    {
        if ($request->filled('tel')) {
            $request->merge(['tel' => PhoneNumber::sanitize($request->input('tel'))]);
        }

        $studentId = $request->input('student_id');

        $validated = $request->validate([
            'student_id' => 'nullable|integer|exists:students,id',
            'payment_id' => 'nullable|integer|exists:payments,id',
            'payment_type' => 'nullable|in:paid,free',
            'payer_type' => 'nullable|in:student,guardian,scholarship,free,free_grant',
            'amount_paid' => 'required_if:payment_type,paid|nullable|numeric|min:0',
            'reference_code' => [
                'required_if:payment_type,paid',
                'nullable',
                'string',
                'min:3',
                'max:191',
                Rule::unique('payments', 'gateway_reference'),
            ],
            'payment_method' => 'nullable|in:bank_transfer,card,pos,cash,manual,ussd,free_grant',
            'firstname' => 'required|string|max:50',
            'surname' => 'required|string|max:50',
            'email' => [
                'nullable',
                'email',
                'required_without:tel',
                $studentId ? Rule::unique('students', 'email')->ignore($studentId) : Rule::unique('students', 'email'),
            ],
            'tel' => [
                'nullable',
                'string',
                'required_without:email',
                PhoneNumber::validationRule(),
                $studentId ? Rule::unique('students', 'tel')->ignore($studentId) : Rule::unique('students', 'tel'),
            ],
            'password' => $studentId ? 'nullable|string|min:8|same:confirmPassword' : 'required|string|min:8|same:confirmPassword',
            'confirmPassword' => $studentId ? 'nullable|string|min:8|same:password' : 'required|string|min:8|same:password',
            'gender' => 'required|in:male,female,others',
            'date_of_birth' => 'required|date|before:today',
            'location' => 'required|string|max:255',
            'address' => 'nullable|string|max:1000',
            'department' => 'required|string|max:255',
            'course_id' => 'required|integer|exists:courses,id',
            'subject_ids' => 'required|array|min:1',
            'subject_ids.*' => 'required|integer|distinct|exists:subjects,id',
            'billing_cycle' => 'required|in:monthly,quarterly,semi_annual,annual',
            'exam_track' => 'nullable|string|max:20',
            'reason' => 'required|string|min:5|max:1000',
            'profile_picture' => 'nullable|image|mimes:jpeg,png,jpg,gif,webp|max:2048',
        ]);

        try {
            $result = DB::transaction(function () use ($request, $validated, $studentId) {
                $profilePicturePath = null;
                if ($request->hasFile('profile_picture')) {
                    $profilePicturePath = $request->file('profile_picture')->store('student_profile_pictures', 'public');
                }
                $course = Course::whereKey($validated['course_id'])
                    ->where('status', 'active')
                    ->lockForUpdate()
                    ->first();

                if (!$course) {
                    abort(422, 'The selected course is not active.');
                }

                $validSubjects = Subject::whereIn('id', $validated['subject_ids'])
                    ->where('status', 'active')
                    ->pluck('id');

                if ($validSubjects->count() !== count($validated['subject_ids'])) {
                    abort(422, 'One or more selected subjects do not exist or are not active.');
                }

                // Ensure selected subjects are linked to the course in pivot table
                $course->subjects()->syncWithoutDetaching($validSubjects);
                $subjectIds = $validSubjects;

                if (!empty($studentId)) {
                    $student = Student::lockForUpdate()->findOrFail($studentId);
                    $updateData = [
                        'firstname' => $validated['firstname'],
                        'surname' => $validated['surname'],
                        'gender' => $validated['gender'],
                        'date_of_birth' => $validated['date_of_birth'],
                        'location' => $validated['location'],
                        'address' => $validated['address'] ?? null,
                        'department' => $validated['department'],
                    ];
                    if (!empty($validated['email'])) {
                        $updateData['email'] = $validated['email'];
                    }
                    if (!empty($validated['tel'])) {
                        $updateData['tel'] = $validated['tel'];
                    }
                    if (!empty($validated['password'])) {
                        $updateData['password'] = Hash::make($validated['password']);
                    }
                    if ($profilePicturePath) {
                        $updateData['profile_picture'] = $profilePicturePath;
                    }
                    $student->update($updateData);
                } else {
                    $student = Student::create([
                        'firstname' => $validated['firstname'],
                        'surname' => $validated['surname'],
                        'email' => $validated['email'] ?? null,
                        'tel' => $validated['tel'] ?? null,
                        'password' => Hash::make($validated['password']),
                        'gender' => $validated['gender'],
                        'date_of_birth' => $validated['date_of_birth'],
                        'location' => $validated['location'],
                        'address' => $validated['address'] ?? null,
                        'department' => $validated['department'],
                        'profile_picture' => $profilePicturePath,
                        'email_verified_at' => null,
                        'tel_verified_at' => null,
                    ]);
                }

                $months = match ($validated['billing_cycle']) {
                    'monthly' => 1,
                    'quarterly' => 3,
                    'semi_annual' => 6,
                    'annual' => 12,
                };

                $isPaid = ($validated['payment_type'] ?? 'free') === 'paid';
                $amountPaid = $isPaid ? (float) ($validated['amount_paid'] ?? 0) : 0.00;
                                if ($isPaid) {
                    $referenceCode = trim($validated['reference_code']);
                } elseif (!empty($validated['reference_code'])) {
                    $referenceCode = trim($validated['reference_code']);
                } else {
                    $prefix = (($validated['payer_type'] ?? null) === 'scholarship') ? 'FREE-GRANT-' : 'FREE-';
                    do {
                        $referenceCode = $prefix . random_int(100000, 999999);
                    } while (Payment::withTrashed()->where('gateway_reference', $referenceCode)->exists());
                }
                $paymentMethod = $validated['payment_method'] ?? ($isPaid ? 'bank_transfer' : 'manual');
                $gateway = $isPaid ? 'manual_entry' : 'complimentary';

                $existingEnrollment = CoursesEnrollment::where('student_id', $student->id)
                    ->where('course_id', $course->id)
                    ->first();

                if ($existingEnrollment) {
                    $adminExamTrack = !empty($validated['exam_track'])
                        ? strtoupper(trim($validated['exam_track']))
                        : match ((int) $course->id) {
                            1 => 'JAMB',
                            2 => 'WAEC',
                            3 => 'NECO',
                            4 => 'GCE',
                            default => 'WAEC',
                        };

                    $existingEnrollment->update([
                        'start_date' => now(),
                        'end_date' => now()->addMonths($months),
                        'billing_cycle' => $validated['billing_cycle'],
                        'cost' => $amountPaid,
                        'exam_track' => $adminExamTrack,
                        'status' => 'active',
                    ]);
                    $enrollment = $existingEnrollment;
                } else {
                    $adminExamTrack = !empty($validated['exam_track'])
                        ? strtoupper(trim($validated['exam_track']))
                        : match ((int) $course->id) {
                            1 => 'JAMB',
                            2 => 'WAEC',
                            3 => 'NECO',
                            4 => 'GCE',
                            default => 'WAEC',
                        };

                    $enrollment = CoursesEnrollment::create([
                        'student_id' => $student->id,
                        'course_id' => $course->id,
                        'exam_track' => $adminExamTrack,
                        'start_date' => now(),
                        'end_date' => now()->addMonths($months),
                        'billing_cycle' => $validated['billing_cycle'],
                        'cost' => $amountPaid,
                        'status' => 'active',
                    ]);
                }

                $payment = null;
                if (!empty($validated['payment_id'])) {
                    $existingPayment = Payment::where('id', $validated['payment_id'])
                        ->where('student_id', $student->id)
                        ->lockForUpdate()
                        ->first();

                    if ($existingPayment) {
                        $existingPayment->update([
                            'course_enrollment_id' => $enrollment->id,
                            'status' => 'successful',
                            'paid_at' => $existingPayment->paid_at ?? now(),
                            'billing_cycle' => $validated['billing_cycle'],
                            'meta' => array_merge($existingPayment->meta ?? [], [
                                'registration_recovery' => [
                                    'completed_by_staff_id' => $request->user()->id,
                                    'reason' => $validated['reason'],
                                    'completed_at' => now()->toIso8601String(),
                                    'type' => 'assigned_missing_enrollment',
                                ],
                            ]),
                        ]);
                        $payment = $existingPayment;
                    }
                }

                if (!$payment) {
                    $payment = Payment::create([
                        'student_id' => $student->id,
                        'course_enrollment_id' => $enrollment->id,
                        'amount' => $amountPaid,
                        'currency' => 'NGN',
                        'payment_method' => $paymentMethod,
                        'gateway' => $gateway,
                        'gateway_reference' => $referenceCode,
                        'status' => 'successful',
                        'billing_cycle' => $validated['billing_cycle'],
                        'paid_at' => now(),
                        'meta' => (function() use ($isPaid, $validated, $request, $referenceCode, $student) {
                            $isGuardian = ($validated['payer_type'] ?? null) === 'guardian' || str_starts_with($referenceCode, 'TCG-');
                            $guardianId = $isGuardian ? ($student->guardian_id ?? $student->guardian?->id) : null;
                            $guardianModel = $guardianId ? \App\Models\Guardian::find($guardianId) : null;

                            $meta = [
                                'type' => $isPaid ? 'admin_paid_registration' : 'complimentary',
                                'reason' => $validated['reason'],
                                'created_by_staff_id' => $request->user()->id,
                                'reference_code' => $referenceCode,
                                'payer_type' => $isGuardian ? 'guardian' : 'student',
                                'is_guardian_sponsored' => $isGuardian,
                            ];

                            if ($isGuardian) {
                                $meta['guardian_id'] = $guardianId;
                                if ($guardianModel) {
                                    $meta['guardian_name'] = trim($guardianModel->firstname . ' ' . $guardianModel->surname);
                                    $meta['guardian_email'] = $guardianModel->email;
                                    $meta['guardian_tel'] = $guardianModel->tel;
                                }
                            }
                            return $meta;
                        })(),
                    ]);
                }

                // Clear previous subjects if any and attach new ones
                SubjectsEnrollment::where('course_enrollment_id', $enrollment->id)->delete();

                foreach ($subjectIds as $subjectId) {
                    SubjectsEnrollment::create([
                        'course_enrollment_id' => $enrollment->id,
                        'subject_id' => $subjectId,
                        'student_id' => $student->id,
                    ]);
                }

                return [
                    'student' => $student,
                    'enrollment' => $enrollment->fresh(['course', 'subjects.subject']),
                    'payment' => $payment,
                ];
            });

            $verification = [
                'email_sent' => false,
                'phone_otp_sent' => false,
                'errors' => [],
            ];

            $onboardingAchievements = app(OnboardingAchievementService::class);
            $accountAward = $onboardingAchievements->accountCreated($result['student']);
            $readyAward = $onboardingAchievements->readyToLearn(
                $result['student'],
                [
                    'source' => 'complimentary_registration',
                    'course_enrollment_id' => $result['enrollment']->id,
                    'subject_ids' => $result['enrollment']->subjects
                        ->pluck('subject_id')
                        ->values()
                        ->all(),
                ]
            );

            if ($result['student']->email && empty($result['student']->email_verified_at)) {
                try {
                    app(EmailVerificationService::class)->send($result['student']);
                    $verification['email_sent'] = true;
                } catch (\Throwable $e) {
                    report($e);
                    $verification['errors']['email'] = 'Verification email could not be sent.';
                }
            }

            if ($result['student']->tel && empty($result['student']->tel_verified_at)) {
                try {
                    $this->dispatchStudentPhoneOtp($result['student']->tel);
                    $verification['phone_otp_sent'] = true;
                } catch (\Throwable $e) {
                    report($e);
                    $verification['errors']['tel'] = 'Verification SMS could not be sent.';
                }
            }

            return response()->json([
                'message' => !empty($studentId) 
                    ? 'Student registration completed successfully!' 
                    : ((($validated['payment_type'] ?? 'free') === 'paid')
                        ? 'Student registered and course enrollment activated with recorded payment!' 
                        : 'Student registered with complimentary enrollment. Verification is required before login.'),
                'student' => $result['student']->fresh(),
                'enrollment' => $result['enrollment'],
                'payment' => $result['payment'],
                'verification' => $verification,
                'new_achievements' => array_values(array_filter([
                    $this->formatAchievement($accountAward),
                    $this->formatAchievement($readyAward),
                ])),
            ], 201);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], $e->getStatusCode());
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'message' => 'Complimentary registration failed.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    private function formatAchievement($award): ?array
    {
        if (! $award?->wasRecentlyCreated) {
            return null;
        }

        $award->loadMissing('achievement');

        return [
            'id' => $award->id,
            'code' => $award->achievement?->code,
            'name' => $award->achievement?->name,
            'category' => $award->achievement?->category,
            'type' => $award->achievement?->type,
            'tier' => $award->tier,
            'awarded_at' => $award->awarded_at,
        ];
    }


    /**
     * Get all guardians for admin selection
     */
    public function allGuardians(Request $request)
    {
        $guardians = Guardian::select('id', 'firstname', 'surname', 'email', 'tel', 'profile_picture')
            ->orderBy('firstname', 'asc')
            ->get();

        return response()->json([
            'message' => 'Guardians retrieved successfully.',
            'guardians' => $guardians,
        ], 200);
    }

    /**
     * Get all advisors for admin selection
     */
    public function allAdvisors(Request $request)
    {
        $advisors = Staff::where('role', 'advisor')
            ->select('id', 'staff_id', 'firstname', 'surname', 'email', 'tel', 'role', 'profile_picture')
            ->orderBy('firstname', 'asc')
            ->get();

        return response()->json([
            'message' => 'Advisors retrieved successfully.',
            'advisors' => $advisors,
        ], 200);
    }

    /**
     * Assign or Link Guardian to a Student
     */
    public function assignGuardian(Request $request, $studentId)
    {
        $student = Student::withTrashed()->find($studentId);
        if (!$student) {
            return response()->json(['message' => 'Student not found.'], 404);
        }

        $validated = $request->validate([
            'guardian_id' => 'nullable|integer|exists:guardians,id',
            'firstname' => 'required_without:guardian_id|nullable|string|max:50',
            'surname' => 'required_without:guardian_id|nullable|string|max:50',
            'email' => 'nullable|email|max:100',
            'tel' => 'nullable|string|max:25',
            'gender' => 'nullable|in:male,female,others',
            'date_of_birth' => 'nullable|date|before:today',
            'location' => 'nullable|string|max:255',
            'address' => 'nullable|string|max:1000',
            'relationship' => 'nullable|in:parent,relative,other',
        ]);

        $relationship = $validated['relationship'] ?? 'parent';
        $guardianId = $validated['guardian_id'] ?? null;

        // If creating a new guardian with full biodata
        if (!$guardianId) {
            $existingGuardian = null;
            if (!empty($validated['email'])) {
                $existingGuardian = Guardian::where('email', $validated['email'])->first();
            }
            if (!$existingGuardian && !empty($validated['tel'])) {
                $existingGuardian = Guardian::where('tel', $validated['tel'])->first();
            }

            if ($existingGuardian) {
                $guardianId = $existingGuardian->id;
            } else {
                $randomPassword = Str::random(12);
                $newGuardian = Guardian::create([
                    'firstname' => $validated['firstname'],
                    'surname' => $validated['surname'],
                    'email' => $validated['email'] ?? null,
                    'tel' => $validated['tel'] ?? null,
                    'gender' => $validated['gender'] ?? null,
                    'date_of_birth' => $validated['date_of_birth'] ?? null,
                    'location' => $validated['location'] ?? null,
                    'address' => $validated['address'] ?? null,
                    'password' => Hash::make($randomPassword),
                    'email_verified_at' => !empty($validated['email']) ? now() : null,
                    'tel_verified_at' => !empty($validated['tel']) ? now() : null,
                ]);
                $guardianId = $newGuardian->id;
            }
        }

        // Attach via pivot table without duplicates
        $student->guardians()->syncWithoutDetaching([
            $guardianId => [
                'relationship' => $relationship,
                'created_at' => now(),
                'updated_at' => now(),
            ]
        ]);

        return response()->json([
            'message' => 'Guardian linked successfully with full profile.',
            'guardians' => $student->guardians()->get(),
        ], 200);
    }

    /**
     * Detach / Unlink Guardian from Student
     */
    public function detachGuardian($studentId, $guardianId)
    {
        $student = Student::withTrashed()->find($studentId);
        if (!$student) {
            return response()->json(['message' => 'Student not found.'], 404);
        }

        $student->guardians()->detach($guardianId);

        return response()->json([
            'message' => 'Guardian unlinked successfully.',
            'guardians' => $student->guardians()->get(),
        ], 200);
    }

    /**
     * Assign or Link Advisor (Staff) to Student
     */
    public function assignAdvisor(Request $request, $studentId)
    {
        $student = Student::withTrashed()->find($studentId);
        if (!$student) {
            return response()->json(['message' => 'Student not found.'], 404);
        }

        $validated = $request->validate([
            'staff_id' => 'required|integer|exists:staffs,id',
            'role' => 'nullable|string|max:50',
        ]);

        $staff = Staff::find($validated['staff_id']);
        if (!$staff) {
            return response()->json(['message' => 'Staff advisor not found.'], 404);
        }

        $role = $validated['role'] ?? 'advisor';

        $student->advisors()->syncWithoutDetaching([
            $staff->id => [
                'role' => $role,
                'assigned_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]
        ]);

        return response()->json([
            'message' => 'Advisor assigned successfully.',
            'advisors' => $student->advisors()->get(),
        ], 200);
    }

    /**
     * Detach / Unassign Advisor from Student
     */
    public function detachAdvisor($studentId, $staffId)
    {
        $student = Student::withTrashed()->find($studentId);
        if (!$student) {
            return response()->json(['message' => 'Student not found.'], 404);
        }

        $student->advisors()->detach($staffId);

        return response()->json([
            'message' => 'Advisor unassigned successfully.',
            'advisors' => $student->advisors()->get(),
        ], 200);
    }

    /**
     * Admin: Extend active course enrollment duration for a student
     */
    public function extendEnrollment(Request $request, $enrollmentId)
    {
        $validated = $request->validate([
            'months' => 'nullable|integer|min:1|max:24',
            'days' => 'nullable|integer|min:1|max:365',
            'custom_end_date' => 'nullable|date|after:today',
            'reason' => 'required|string|min:5|max:1000',
            'amount' => 'nullable|numeric|min:0',
            'reference_code' => [
                'nullable',
                'string',
                'min:3',
                'max:191',
                Rule::unique('payments', 'gateway_reference'),
            ],
            'payment_method' => 'nullable|in:bank_transfer,card,pos,cash,manual,ussd,free_grant',
            'payer_type' => 'nullable|in:student,guardian,scholarship,free,free_grant',
        ]);

        try {
            $result = DB::transaction(function () use ($request, $enrollmentId, $validated) {
                $enrollment = CoursesEnrollment::withTrashed()
                    ->with(['course', 'student.guardian'])
                    ->lockForUpdate()
                    ->findOrFail($enrollmentId);

                if ($enrollment->trashed()) {
                    $enrollment->restore();
                }

                // If enrollment end_date is in the future, extend from that end_date; otherwise from now
                $currentEndDate = $enrollment->end_date ? Carbon::parse($enrollment->end_date) : null;
                $effectiveBase = ($currentEndDate && $currentEndDate->isFuture()) ? $currentEndDate->copy() : now();

                if (!empty($validated['custom_end_date'])) {
                    $newEndDate = Carbon::parse($validated['custom_end_date'])->endOfDay();
                } elseif (!empty($validated['months'])) {
                    $newEndDate = $effectiveBase->addMonths((int) $validated['months']);
                } elseif (!empty($validated['days'])) {
                    $newEndDate = $effectiveBase->addDays((int) $validated['days']);
                } else {
                    $newEndDate = $effectiveBase->addMonth(); // default 1 month
                }

                $enrollment->update([
                    'end_date' => $newEndDate,
                    'status' => 'active',
                ]);

                $payment = null;
                if (!empty($validated['reference_code'])) {
                    $refCode = trim($validated['reference_code']);
                    $isGuardian = ($validated['payer_type'] ?? null) === 'guardian' || str_starts_with($refCode, 'TCG-');
                    $isScholarship = ($validated['payer_type'] ?? null) === 'scholarship' || str_starts_with($refCode, 'FREE-GRANT-');
                    $isFreeGrant = ($validated['payer_type'] ?? null) === 'free' || ($validated['payer_type'] ?? null) === 'free_grant' || (str_starts_with($refCode, 'FREE-') && !$isScholarship);

                    $student = $enrollment->student;
                    $guardianId = $isGuardian ? ($student?->guardian_id ?? $student?->guardian?->id) : null;
                    $guardianModel = null;
                    if ($guardianId) {
                        $guardianModel = \App\Models\Guardian::find($guardianId);
                    }

                    $payerType = $isGuardian ? 'guardian' : ($isScholarship ? 'scholarship' : ($isFreeGrant ? 'free_grant' : 'student'));

                    $paymentMeta = [
                        'type' => 'admin_course_extension',
                        'reason' => $validated['reason'],
                        'created_by_staff_id' => $request->user()->id,
                        'reference_code' => $refCode,
                        'payer_type' => $payerType,
                        'is_guardian_sponsored' => $isGuardian,
                        'is_free_grant' => ($isScholarship || $isFreeGrant || (float)($validated['amount'] ?? 0) <= 0),
                    ];

                    if ($isGuardian) {
                        $paymentMeta['guardian_id'] = $guardianId;
                        if ($guardianModel) {
                            $paymentMeta['guardian_name'] = trim($guardianModel->firstname . ' ' . $guardianModel->surname);
                            $paymentMeta['guardian_email'] = $guardianModel->email;
                            $paymentMeta['guardian_tel'] = $guardianModel->tel;
                        }
                    }

                    $payment = Payment::create([
                        'student_id' => $enrollment->student_id,
                        'course_enrollment_id' => $enrollment->id,
                        'amount' => (float) ($validated['amount'] ?? 0),
                        'currency' => 'NGN',
                        'payment_method' => $validated['payment_method'] ?? 'bank_transfer',
                        'gateway' => 'manual_entry',
                        'gateway_reference' => $refCode,
                        'status' => 'successful',
                        'billing_cycle' => $enrollment->billing_cycle ?? 'monthly',
                        'paid_at' => now(),
                        'meta' => $paymentMeta,
                    ]);
                }

                return [
                    'enrollment' => $enrollment->fresh(['course', 'student', 'subjects.subject']),
                    'payment' => $payment,
                ];
            });

            return response()->json([
                'success' => true,
                'message' => 'Course enrollment access extended successfully.',
                'enrollment' => $result['enrollment'],
                'payment' => $result['payment'],
            ], 200);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            return response()->json(['message' => $e->getMessage()], $e->getStatusCode());
        } catch (\Throwable $e) {
            report($e);
            return response()->json([
                'message' => 'Failed to extend course registration.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Admin: Renew an expired course enrollment with a new payment record
     */
    public function renewEnrollment(Request $request, $enrollmentId)
    {
        $validated = $request->validate([
            'billing_cycle' => 'required|in:monthly,quarterly,semi_annual,annual',
            'amount' => 'required|numeric|min:0',
            'reference_code' => [
                'required',
                'string',
                'min:3',
                'max:191',
                Rule::unique('payments', 'gateway_reference'),
            ],
            'payment_method' => 'nullable|in:bank_transfer,card,pos,cash,manual,ussd,free_grant',
            'payer_type' => 'nullable|in:student,guardian,scholarship,free,free_grant',
            'reason' => 'required|string|min:5|max:1000',
        ]);

        try {
            $result = DB::transaction(function () use ($request, $enrollmentId, $validated) {
                $enrollment = CoursesEnrollment::withTrashed()
                    ->with(['course', 'student.guardian'])
                    ->lockForUpdate()
                    ->findOrFail($enrollmentId);

                if ($enrollment->trashed()) {
                    $enrollment->restore();
                }

                $months = match ($validated['billing_cycle']) {
                    'monthly' => 1,
                    'quarterly' => 3,
                    'semi_annual' => 6,
                    'annual' => 12,
                };

                $currentEndDate = $enrollment->end_date ? Carbon::parse($enrollment->end_date) : null;
                $effectiveBase = ($currentEndDate && $currentEndDate->isFuture()) ? $currentEndDate->copy() : now();
                $startDate = ($currentEndDate && $currentEndDate->isFuture()) ? Carbon::parse($enrollment->start_date) : now();
                $endDate = $effectiveBase->addMonths($months);

                $enrollment->update([
                    'start_date' => $startDate,
                    'end_date' => $endDate,
                    'billing_cycle' => $validated['billing_cycle'],
                    'cost' => (float) $validated['amount'],
                    'status' => 'active',
                ]);

                $refCode = trim($validated['reference_code']);
                $isGuardian = ($validated['payer_type'] ?? null) === 'guardian' || str_starts_with($refCode, 'TCG-');
                $isScholarship = ($validated['payer_type'] ?? null) === 'scholarship' || str_starts_with($refCode, 'FREE-GRANT-');
                $isFreeGrant = ($validated['payer_type'] ?? null) === 'free' || ($validated['payer_type'] ?? null) === 'free_grant' || (str_starts_with($refCode, 'FREE-') && !$isScholarship);

                $student = $enrollment->student;
                $guardianId = $isGuardian ? ($student?->guardian_id ?? $student?->guardian?->id) : null;
                $guardianModel = null;
                if ($guardianId) {
                    $guardianModel = \App\Models\Guardian::find($guardianId);
                }

                $payerType = $isGuardian ? 'guardian' : ($isScholarship ? 'scholarship' : ($isFreeGrant ? 'free_grant' : 'student'));

                $paymentMeta = [
                    'type' => 'admin_course_renewal',
                    'reason' => $validated['reason'],
                    'created_by_staff_id' => $request->user()->id,
                    'reference_code' => $refCode,
                    'payer_type' => $payerType,
                    'is_guardian_sponsored' => $isGuardian,
                    'is_free_grant' => ($isScholarship || $isFreeGrant || (float)$validated['amount'] <= 0),
                ];

                if ($isGuardian) {
                    $paymentMeta['guardian_id'] = $guardianId;
                    if ($guardianModel) {
                        $paymentMeta['guardian_name'] = trim($guardianModel->firstname . ' ' . $guardianModel->surname);
                        $paymentMeta['guardian_email'] = $guardianModel->email;
                        $paymentMeta['guardian_tel'] = $guardianModel->tel;
                    }
                }

                // Record brand new payment
                $payment = Payment::create([
                    'student_id' => $enrollment->student_id,
                    'course_enrollment_id' => $enrollment->id,
                    'amount' => (float) $validated['amount'],
                    'currency' => 'NGN',
                    'payment_method' => $validated['payment_method'] ?? 'bank_transfer',
                    'gateway' => 'manual_entry',
                    'gateway_reference' => $refCode,
                    'status' => 'successful',
                    'billing_cycle' => $validated['billing_cycle'],
                    'paid_at' => now(),
                    'meta' => $paymentMeta,
                ]);

                return [
                    'enrollment' => $enrollment->fresh(['course', 'student', 'subjects.subject']),
                    'payment' => $payment,
                ];
            });

            return response()->json([
                'success' => true,
                'message' => 'Course renewed successfully and payment record initialized.',
                'enrollment' => $result['enrollment'],
                'payment' => $result['payment'],
            ], 200);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            return response()->json(['message' => $e->getMessage()], $e->getStatusCode());
        } catch (\Throwable $e) {
            report($e);
            return response()->json([
                'message' => 'Failed to renew course enrollment.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Admin: Change, Add, or Remove a student's subject combination upon request.
     * Actions:
     * - 'swap': Substitute old_subject_id with new_subject_id
     * - 'add': Add an additional subject (new_subject_id) to course_enrollment_id
     * - 'remove': Remove/delete a subject (old_subject_id) from course_enrollment_id
     * Only administrators (role: admin) are permitted.
     */
    public function changeSubject(Request $request, $id)
    {
        $staff = $request->user();
        if (!$staff || strtolower($staff->role ?? '') !== 'admin') {
            return response()->json([
                'message' => 'Unauthorized. Only administrators are authorized to manage subject combinations.',
            ], 403);
        }

        $action = strtolower($request->input('action', 'swap'));
        if (!in_array($action, ['swap', 'add', 'remove'])) {
            $action = 'swap';
        }

        $rules = [
            'action' => 'nullable|string|in:swap,add,remove',
            'course_enrollment_id' => $action === 'add' ? 'required|integer|exists:courses_enrollments,id' : 'nullable|integer|exists:courses_enrollments,id',
            'reason' => 'required|string|min:5|max:1000',
        ];

        if ($action === 'swap') {
            $rules['old_subject_id'] = 'required|integer|exists:subjects,id';
            $rules['new_subject_id'] = 'required|integer|exists:subjects,id|different:old_subject_id';
        } elseif ($action === 'add') {
            $rules['new_subject_id'] = 'required|integer|exists:subjects,id';
        } elseif ($action === 'remove') {
            $rules['old_subject_id'] = 'required|integer|exists:subjects,id';
        }

        $validated = $request->validate($rules);
        $student = Student::findOrFail($id);

        if ($action === 'swap') {
            $oldEnrollmentQuery = SubjectsEnrollment::where('student_id', $student->id)
                ->where('subject_id', $validated['old_subject_id'])
                ->whereNull('deleted_at');

            if (!empty($validated['course_enrollment_id'])) {
                $oldEnrollmentQuery->where('course_enrollment_id', $validated['course_enrollment_id']);
            }

            $activeOldEnrollment = $oldEnrollmentQuery->first();

            if (!$activeOldEnrollment) {
                return response()->json([
                    'message' => 'The student is not actively enrolled in the subject being replaced for this course.',
                ], 422);
            }

            $targetCourseEnrollmentId = $activeOldEnrollment->course_enrollment_id;

            $alreadyEnrolledNew = SubjectsEnrollment::where('student_id', $student->id)
                ->where('course_enrollment_id', $targetCourseEnrollmentId)
                ->where('subject_id', $validated['new_subject_id'])
                ->whereNull('deleted_at')
                ->exists();

            if ($alreadyEnrolledNew) {
                return response()->json([
                    'message' => 'The student is already actively enrolled in the selected replacement subject for this course.',
                ], 422);
            }

            try {
                $changeRecord = DB::transaction(function () use ($student, $activeOldEnrollment, $targetCourseEnrollmentId, $validated, $staff) {
                    $activeOldEnrollment->delete();

                    $existingNewEnrollment = SubjectsEnrollment::withTrashed()
                        ->where('student_id', $student->id)
                        ->where('course_enrollment_id', $targetCourseEnrollmentId)
                        ->where('subject_id', $validated['new_subject_id'])
                        ->first();

                    if ($existingNewEnrollment) {
                        $existingNewEnrollment->restore();
                        $existingNewEnrollment->update(['progress' => 0.0]);
                    } else {
                        SubjectsEnrollment::create([
                            'course_enrollment_id' => $targetCourseEnrollmentId,
                            'student_id' => $student->id,
                            'subject_id' => $validated['new_subject_id'],
                            'progress' => 0.0,
                        ]);
                    }

                    return StudentSubjectChange::create([
                        'student_id' => $student->id,
                        'course_enrollment_id' => $targetCourseEnrollmentId,
                        'action_type' => 'swap',
                        'old_subject_id' => $validated['old_subject_id'],
                        'new_subject_id' => $validated['new_subject_id'],
                        'reason' => trim($validated['reason']),
                        'changed_by_staff_id' => $staff->id,
                        'acknowledged_at' => null,
                    ]);
                });
            } catch (\Throwable $e) {
                report($e);
                return response()->json([
                    'message' => 'Failed to substitute student subject.',
                    'error' => config('app.debug') ? $e->getMessage() : null,
                ], 500);
            }
        } elseif ($action === 'add') {
            $targetCourseEnrollmentId = $validated['course_enrollment_id'];

            // Verify course enrollment belongs to this student
            $courseEnrollment = CoursesEnrollment::with('course')
                ->where('id', $targetCourseEnrollmentId)
                ->where('student_id', $student->id)
                ->first();

            if (!$courseEnrollment) {
                return response()->json([
                    'message' => 'Specified course enrollment not found for this student.',
                ], 404);
            }

            // Enforce maximum subject limits: JAMB is 4 subjects, O-Levels (WAEC, NECO, GCE) is 9 subjects
            $courseTitle = strtolower($courseEnrollment->course?->title ?? '');
            $courseSlug = strtolower($courseEnrollment->course?->slug ?? '');
            $courseId = (int) ($courseEnrollment->course_id ?? 0);
            $isJamb = ($courseId === 1 || str_contains($courseTitle, 'jamb') || str_contains($courseSlug, 'jamb'));
            $maxAllowedSubjects = $isJamb ? 4 : 9;

            $currentActiveCount = SubjectsEnrollment::where('student_id', $student->id)
                ->where('course_enrollment_id', $targetCourseEnrollmentId)
                ->whereNull('deleted_at')
                ->count();

            if ($currentActiveCount >= $maxAllowedSubjects) {
                $programName = $isJamb ? 'JAMB' : 'O-Levels (' . ($courseEnrollment->course?->title ?? 'O-Levels') . ')';
                return response()->json([
                    'message' => "The student has already enrolled in the maximum allowable limit of {$maxAllowedSubjects} subjects for {$programName}.",
                ], 422);
            }

            // Check if already actively enrolled in this subject for this course
            $alreadyEnrolled = SubjectsEnrollment::where('student_id', $student->id)
                ->where('course_enrollment_id', $targetCourseEnrollmentId)
                ->where('subject_id', $validated['new_subject_id'])
                ->whereNull('deleted_at')
                ->exists();

            if ($alreadyEnrolled) {
                return response()->json([
                    'message' => 'The student is already actively enrolled in this subject for this course.',
                ], 422);
            }

            try {
                $changeRecord = DB::transaction(function () use ($student, $targetCourseEnrollmentId, $validated, $staff) {
                    $existingEnrollment = SubjectsEnrollment::withTrashed()
                        ->where('student_id', $student->id)
                        ->where('course_enrollment_id', $targetCourseEnrollmentId)
                        ->where('subject_id', $validated['new_subject_id'])
                        ->first();

                    if ($existingEnrollment) {
                        $existingEnrollment->restore();
                        $existingEnrollment->update(['progress' => 0.0]);
                    } else {
                        SubjectsEnrollment::create([
                            'course_enrollment_id' => $targetCourseEnrollmentId,
                            'student_id' => $student->id,
                            'subject_id' => $validated['new_subject_id'],
                            'progress' => 0.0,
                        ]);
                    }

                    return StudentSubjectChange::create([
                        'student_id' => $student->id,
                        'course_enrollment_id' => $targetCourseEnrollmentId,
                        'action_type' => 'add',
                        'old_subject_id' => null,
                        'new_subject_id' => $validated['new_subject_id'],
                        'reason' => trim($validated['reason']),
                        'changed_by_staff_id' => $staff->id,
                        'acknowledged_at' => null,
                    ]);
                });
            } catch (\Throwable $e) {
                report($e);
                return response()->json([
                    'message' => 'Failed to add subject to student enrollment.',
                    'error' => config('app.debug') ? $e->getMessage() : null,
                ], 500);
            }
        } elseif ($action === 'remove') {
            $enrollmentQuery = SubjectsEnrollment::where('student_id', $student->id)
                ->where('subject_id', $validated['old_subject_id'])
                ->whereNull('deleted_at');

            if (!empty($validated['course_enrollment_id'])) {
                $enrollmentQuery->where('course_enrollment_id', $validated['course_enrollment_id']);
            }

            $activeEnrollment = $enrollmentQuery->first();

            if (!$activeEnrollment) {
                return response()->json([
                    'message' => 'The student is not actively enrolled in the subject to be removed.',
                ], 422);
            }

            $targetCourseEnrollmentId = $activeEnrollment->course_enrollment_id;

            try {
                $changeRecord = DB::transaction(function () use ($student, $activeEnrollment, $targetCourseEnrollmentId, $validated, $staff) {
                    $activeEnrollment->delete();

                    return StudentSubjectChange::create([
                        'student_id' => $student->id,
                        'course_enrollment_id' => $targetCourseEnrollmentId,
                        'action_type' => 'remove',
                        'old_subject_id' => $validated['old_subject_id'],
                        'new_subject_id' => null,
                        'reason' => trim($validated['reason']),
                        'changed_by_staff_id' => $staff->id,
                        'acknowledged_at' => null,
                    ]);
                });
            } catch (\Throwable $e) {
                report($e);
                return response()->json([
                    'message' => 'Failed to remove subject from student enrollment.',
                    'error' => config('app.debug') ? $e->getMessage() : null,
                ], 500);
            }
        }

        $changeRecord->load([
            'oldSubject:id,name',
            'newSubject:id,name',
            'changedByStaff:id,firstname,surname',
            'courseEnrollment.course:id,title,slug'
        ]);

        $courseTitle = $changeRecord->courseEnrollment?->course?->title;
        $oldSubjectLabel = ($courseTitle && $changeRecord->oldSubject) ? "{$courseTitle} - {$changeRecord->oldSubject->name}" : ($changeRecord->oldSubject?->name ?? null);
        $newSubjectLabel = ($courseTitle && $changeRecord->newSubject) ? "{$courseTitle} - {$changeRecord->newSubject->name}" : ($changeRecord->newSubject?->name ?? null);

        if (class_exists(StudentNotificationService::class)) {
            try {
                StudentNotificationService::notify(
                    $student,
                    'subject_combination_changed',
                    [
                        'action' => $action,
                        'course' => $courseTitle,
                        'old_subject' => $oldSubjectLabel,
                        'new_subject' => $newSubjectLabel,
                        'reason' => $changeRecord->reason,
                    ]
                );
            } catch (\Throwable $e) {
                \Log::warning('Failed to dispatch notification for subject change: ' . $e->getMessage());
            }
        }

        $successMsg = match($action) {
            'add' => 'Subject added successfully to student enrollment.',
            'remove' => 'Subject removed successfully from student enrollment.',
            default => 'Subject combination changed successfully.',
        };

        return response()->json([
            'success' => true,
            'message' => $successMsg,
            'change' => $changeRecord,
        ], 200);
    }

    /**
     * Student: Get pending (unacknowledged) subject combination changes.
     */
    public function getPendingSubjectChanges(Request $request)
    {
        $student = $request->user();
        if (!$student) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $pendingChanges = StudentSubjectChange::with([
                'oldSubject:id,name',
                'newSubject:id,name',
                'changedByStaff:id,firstname,surname',
                'courseEnrollment.course:id,title,slug',
            ])
            ->where('student_id', $student->id)
            ->whereNull('acknowledged_at')
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json([
            'success' => true,
            'pending_changes' => $pendingChanges,
        ], 200);
    }

    /**
     * Student: Acknowledge a subject combination change popup.
     */
    public function acknowledgeSubjectChange(Request $request, $id)
    {
        $student = $request->user();
        if (!$student) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $change = StudentSubjectChange::where('student_id', $student->id)
            ->where('id', $id)
            ->first();

        if (!$change) {
            return response()->json(['message' => 'Subject change record not found.'], 404);
        }

        $change->update([
            'acknowledged_at' => now(),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Subject change acknowledged successfully.',
            'change' => $change,
        ], 200);
    }

}
