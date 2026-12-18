<?php

use App\Http\Controllers\AdminDashboardAnalyticsController;
use App\Http\Controllers\AdminSupportController;
use App\Http\Controllers\AdvisorDashboardController;
use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\ClassesController;
use App\Http\Controllers\CognitiveTestController;
use App\Http\Controllers\CourseController;
use App\Http\Controllers\ExamActivityController;
use App\Http\Controllers\ExamBodyController;
use App\Http\Controllers\ExamInteractionController;
use App\Http\Controllers\ExamYearController;
use App\Http\Controllers\FeedbackController;
use App\Http\Controllers\GuardianController;
use App\Http\Controllers\GuardianDashboardController;
use App\Http\Controllers\JambEnrollmentRepairController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\PastQuestionController;
use App\Http\Controllers\PastQuestionGroupController;
use App\Http\Controllers\PastQuestionOptionController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\PaystackWebhookController;
use App\Http\Controllers\SpecialEventCalendarController;
use App\Http\Controllers\StaffController;
use App\Http\Controllers\StudentAchievementController;
use App\Http\Controllers\StudentController;
use App\Http\Controllers\StudentDashboardController;
use App\Http\Controllers\StudentExamController;
use App\Http\Controllers\StudentExamQuestionController;
use App\Http\Controllers\StudentExamResultController;
use App\Http\Controllers\SubjectController;
use App\Http\Controllers\SupportController;
use App\Http\Controllers\BlogController;
use App\Http\Controllers\ZoomController;
use App\Http\Controllers\AssessmentController;
use App\Http\Controllers\StudentSurveyController;
use App\Http\Controllers\ModuleController;
use App\Http\Controllers\LessonController;
use App\Http\Controllers\LessonMaterialController;
use App\Http\Controllers\QuizController;
use App\Http\Controllers\LessonProgressController;
use App\Http\Controllers\AdminBootcampController;
use App\Http\Controllers\PublicBootcampCbtController;
use App\Http\Controllers\PublicBootcampClassController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
*/

Route::get('/courses', [CourseController::class, 'index']); // Public: List all active courses
Route::get('/subjects', [SubjectController::class, 'index']); // Public: List all active subjects

// Cognitive tests
Route::get('/cognitive-tests', [CognitiveTestController::class, 'index']);
Route::post('/cognitive-tests/start', [CognitiveTestController::class, 'store']);
Route::post('/cognitive-tests/{cognitiveTest}/complete', [CognitiveTestController::class, 'complete']);

// Unlisted Public Bootcamp CBT & Class Gateway Routes
Route::prefix('public/bootcamp/cbt/{token}')->middleware('throttle:60,1')->group(function () {
    Route::get('/', [PublicBootcampCbtController::class, 'show']);
    Route::post('/register', [PublicBootcampCbtController::class, 'register']);
    Route::post('/login', [PublicBootcampCbtController::class, 'login']);
    Route::post('/start', [PublicBootcampCbtController::class, 'start']);
    Route::post('/submit', [PublicBootcampCbtController::class, 'submit']);
});
Route::prefix('public/bootcamp/class/{token}')->middleware('throttle:90,1')->group(function () {
    Route::get('/', [PublicBootcampClassController::class, 'show']);
    Route::post('/join', [PublicBootcampClassController::class, 'join']);
});
Route::post('/course/enrollment', [CourseController::class, 'courseEnroll']); // Public: Enroll in a course
Route::post('/subject/enrollment', [SubjectController::class, 'subjectEnroll']); // Public: Enroll in a subject
Route::get('/courses/{courseId}/subjects', [SubjectController::class, 'subjectsByCourse']); // Public: List subjects by course
Route::get('/courses/{courseId}/subjects/{department}', [SubjectController::class, 'subjectsByCourseAndDepartment']); // Public: List subjects by course and department
Route::post('payments', [PaymentController::class, 'store']);
Route::post('payments/paystack/initiate', [PaymentController::class, 'initiatePaystackPayment']);
Route::post('payments/verify-paystack', [PaymentController::class, 'verifyPaystackPayment']);
Route::post('payments/bank-transfer', [PaymentController::class, 'initiateBankTransfer']);
Route::post('payments/guardian-bank-transfer', [PaymentController::class, 'initiateGuardianBankTransfer']);
Route::post('payments/bank-transfer/{reference}/claim', [PaymentController::class, 'claimBankTransferPaid'])
    ->where('reference', '[A-Za-z0-9_-]+');
Route::get('payments/bank-transfer/{reference}', [PaymentController::class, 'bankTransferStatus'])
    ->where('reference', '[A-Za-z0-9_-]+');
Route::post('paystack/webhook', [PaystackWebhookController::class, 'handle']);

// Interactive Courses Public Material Download
Route::get('/lesson-materials/{id}/download', [LessonMaterialController::class, 'download']);

// Blog Public Routes
Route::get('/blogs', [BlogController::class, 'index']);
Route::get('/blogs/categories', [BlogController::class, 'categories']);
Route::get('/blogs/{slug}', [BlogController::class, 'show']);
Route::post('/blogs/{id}/comments', [BlogController::class, 'storeComment']);
// Public: Process payment

/*
|--------------------------------------------------------------------------
| Authenticated User Routes
|--------------------------------------------------------------------------
*/
Route::middleware('auth:sanctum')->group(function () {
    Route::get('/notifications', [NotificationController::class, 'index']);
    Route::post('/notifications/{id}/read', [NotificationController::class, 'markAsRead']);
    Route::post('/notifications/mark-all-read', [NotificationController::class, 'markAllAsRead']);
    Route::get('/notifications/unread-count', [NotificationController::class, 'unreadCount']);
});

/*
|--------------------------------------------------------------------------
| Student Public Routes
|--------------------------------------------------------------------------
*/
Route::prefix('students')->group(function () {
    Route::post('/send-phone-otp', [StudentController::class, 'sendPhoneOtp']); // Send Phone OTP
    Route::post('/login', [StudentController::class, 'login']); // Login Method
    // Route::post('/register', [StudentController::class, 'store']); // Registration
    // Route::post('/biodata', [StudentController::class, 'biodata']); // Biodata completion (NO AUTH REQUIRED, but verification enforced)
    Route::post('/verify-email', [StudentController::class, 'verifyEmail']); // Email verification
    Route::post('/enroll-course', [CourseController::class, 'courseEnroll']); // Course enrollment
    Route::post('/verify-phone', [StudentController::class, 'verifyPhoneOtp']); // Phone OTP verification
    Route::post('/register', [StudentController::class, 'registerWithBiodata']); // Registration
    Route::post('/forget-password', [StudentController::class, 'forgetPassword']); // Forget Password
    Route::post('/change-password', [StudentController::class, 'changePassword']); // Change Password with OTP
    Route::post('/resend-phone-otp', [StudentController::class, 'resendPhoneOtp']); // Resend Phone Verification
    Route::post('/resend-email-verification', [StudentController::class, 'resendEmailVerification']); // Resend Email Verification
    // Student Feedback & Learning Experience Survey
    Route::post('/survey/submit', [StudentSurveyController::class, 'submit']);
    Route::get('/survey/status', [StudentSurveyController::class, 'status']);
});

/*
|--------------------------------------------------------------------------
| Student Protected Routes
|--------------------------------------------------------------------------
*/
Route::prefix('students')->middleware(['auth:sanctum', 'auth:student'])->group(function () {
    Route::get('/dashboard-summary', [StudentDashboardController::class, 'summary']);
    // Masterclass Attendance Lifecycle
    Route::post('/classes/attendance/join', [AttendanceController::class, 'joinAttendance']);
    Route::post('/classes/attendance/heartbeat', [AttendanceController::class, 'heartbeat']);
    Route::post('/classes/attendance/leave', [AttendanceController::class, 'leaveAttendance']);

    // Achievement endpoints: list the student's awards and current progress.
    Route::get('/achievements', [StudentAchievementController::class, 'index']); // List active achievements and earned awards
    Route::get('/achievements/progress', [StudentAchievementController::class, 'progress']); // Get milestone, streak, time, and weekly progress
    Route::get('/leaderboard', [AdminDashboardAnalyticsController::class, 'leaderboard']); // Leaderboard
    Route::get('/leaderboard/standings', [\App\Http\Controllers\StudentLeaderboardController::class, 'index']);
    Route::get('/leaderboard/students/{id}', [AdminDashboardAnalyticsController::class, 'studentLeaderboardDetail']); // Student Subject & Daily Leaderboard Detail
    Route::post('/zoom/signature', [ZoomController::class, 'generateSignature']);
    Route::post('/logout', [StudentController::class, 'logout']); // Logout Method
    Route::get('/streak', [StudentController::class, 'learningStreak']); // Get ongoing and maximum learning streak
    Route::match(['put', 'patch', 'post'], '/profile/update', [StudentController::class, 'update']); // Update student profile
    Route::match(['put', 'patch', 'post'], '/update', [StudentController::class, 'update']);
    Route::get('/payments', [PaymentController::class, 'myPayments']); // Listing out all payments
    Route::post('/attendance', [AttendanceController::class, 'store']); // Record attendance for a class session
    Route::get('/courses', [CourseController::class, 'getActiveCourses']); // Get Active Courses and Subject
    Route::get('/class/schedule', [ClassesController::class, 'studentClassSchedule']); // Get student schedule with attendance status
    Route::get('/calendar/schedule', [ClassesController::class, 'studentCalenderSchedule']); // Get student schedule (classes and sessions)
    Route::post('/courses/disenroll/{courseId}', [CourseController::class, 'disenrollCourse']); // Course disenrollment
    Route::post('/contact/change/request', [StudentController::class, 'requestContactChange']); // Request contact change (phone or email)
    Route::post('/contact/change/confirm', [StudentController::class, 'confirmContactChange']); // Verify contact change with OTP
    // Route::post('/phone/change/resend-otp', [StudentController::class, 'resendPhoneChangeOtp']); // Resend OTP for phone number change

    // Subject Changes Notifications (Student)
    Route::get('/subject-changes/pending', [StudentController::class, 'getPendingSubjectChanges']);
    Route::post('/subject-changes/{id}/acknowledge', [StudentController::class, 'acknowledgeSubjectChange']);

    // Notification Routes
    Route::get('/notifications', [NotificationController::class, 'index']);
    Route::post('/notifications/{id}/read', [NotificationController::class, 'markAsRead']);
    Route::post('/notifications/mark-all-read', [NotificationController::class, 'markAllAsRead']);
    // Route::delete('/notifications/{id}', [NotificationController::class, 'destroy']);
    Route::get('/notifications/unread-count', [NotificationController::class, 'unreadCount']);

    // Assessment Routes (student)
    Route::prefix('assessments')->group(function () {
        Route::post('/upload', [AssessmentController::class, 'upload']);
        Route::get('/', [AssessmentController::class, 'studentIndex']);
        Route::get('/{assessment}', [AssessmentController::class, 'studentShow']);
        Route::post('/{assessment}/submit', [AssessmentController::class, 'submit']);
    });

    /*
    |--------------------------------------------------------------------------
    | Student Exam Routes
    |--------------------------------------------------------------------------
    */
    Route::prefix('exams')->group(function () {
        Route::get('/available', [StudentExamController::class, 'available']); // List exams student can access
        Route::post('/start-jamb', [StudentExamController::class, 'startJamb']);
        Route::post('/start/{examYear}', [StudentExamController::class, 'start']); // Start an exam
        Route::get('/{attempt}/questions', [StudentExamQuestionController::class, 'questions']); // Get questions for an attempt
        Route::post('/{attempt}/questions/{question}/view', [ExamInteractionController::class, 'viewed']);
        Route::post('/{attempt}/questions/{question}/answer', [ExamInteractionController::class, 'answered']);
        Route::post('/{attempt}/questions/{question}/skip', [ExamInteractionController::class, 'skipped']);
        Route::post('/{attempt}/activity/start', [ExamActivityController::class, 'start']);
        Route::post('/{attempt}/activity/heartbeat', [ExamActivityController::class, 'heartbeat']);
        Route::post('/{attempt}/activity/end', [ExamActivityController::class, 'end']);
        Route::post('/{attempt}/answer', [StudentExamQuestionController::class, 'submitAnswer']); // Save/update answer
        Route::post('/{attempt}/submit', [StudentExamResultController::class, 'submit']); // Submit and finish exam
        Route::post('/{attempt}/abandon', [StudentExamResultController::class, 'abandon']); // Mark exam as abandoned
        Route::get('/results/history', [StudentExamResultController::class, 'history']); // Student attempt history
        Route::get('/{attempt}/review', [StudentExamResultController::class, 'review']); // Review attempt with answers and explanations
    });
    // Recorded Classes (Student Only)
    Route::get('/recorded-classes', [ClassesController::class, 'getRecordedClasses']);
    Route::post('/recorded-classes/{classSession}/view', [ClassesController::class, 'recordRecordingView']); // Record a student's view of a class recording

    // Feedback Routes
    Route::prefix('feedback')->group(function () {
        Route::get('/', [FeedbackController::class, 'index']); // My feedback history
        Route::post('/', [FeedbackController::class, 'store']); // Submit feedback
        Route::get('/{feedback}', [FeedbackController::class, 'show']); // View one feedback
        // Route::put('/{feedback}',[FeedbackController::class, 'update']); // Update my feedback
        // Route::patch('/{feedback}',[FeedbackController::class, 'update']); // Update my feedback (PATCH alternative)
    });



    // Support Routes
    Route::prefix('support')->group(function () {
        Route::get('/', [SupportController::class, 'index']); // List my support tickets
        Route::post('/', [SupportController::class, 'store']); // Create a new support ticket
        Route::get('/{supportTicket}', [SupportController::class, 'show']); // View a specific support ticket
        Route::post('/{supportTicket}/reply', [SupportController::class, 'reply']); // Reply to a specific support ticket
        Route::patch('/{supportTicket}/close', [SupportController::class, 'close']); // Close a specific support ticket
        Route::patch('/{supportTicket}/reopen', [SupportController::class, 'reopen']); // Reopen a specific support ticket
        // Route::delete('/{supportTicket}',[SupportController::class, 'destroy']); // Delete a specific support ticket (if needed)
    });

    // Interactive Courses & Video Lessons (Self-Paced Curriculum)
    Route::prefix('courses')->group(function () {
        Route::get('/subjects/{subjectId}/progress', [LessonProgressController::class, 'subjectProgress']);
        Route::get('/modules/subject/{subjectId}', [ModuleController::class, 'studentIndex']);
        Route::get('/modules/{id}', [ModuleController::class, 'studentShow']);
        Route::get('/lessons/{id}', [LessonController::class, 'studentShow']);
        Route::post('/lessons/{lessonId}/progress', [LessonProgressController::class, 'update']);
        Route::post('/lessons/{lessonId}/complete', [LessonProgressController::class, 'complete']);

        // Lesson Quizzes
        Route::prefix('quizzes')->group(function () {
            Route::get('/lesson/{lessonId}', [QuizController::class, 'studentIndex']);
            Route::get('/{id}', [QuizController::class, 'studentShow']);
            Route::post('/{id}/start', [QuizController::class, 'start']);
            Route::post('/{id}/submissions/{submissionId}', [QuizController::class, 'submit']);
            Route::get('/{id}/submissions', [QuizController::class, 'mySubmissions']);
        });
    });
});

/*
|--------------------------------------------------------------------------
| Student Public Route
|--------------------------------------------------------------------------
*/
Route::prefix('students')->group(function () {
    Route::post('/phone/change/confirm', [StudentController::class, 'confirmPhoneNumberChange']); // Confirm phone number change with OTP verification
});

/*
|--------------------------------------------------------------------------
| Guardian Registration & Verification
|--------------------------------------------------------------------------
*/
Route::prefix('guardians')->group(function () {
    // Route::post('/register', [GuardianController::class, 'store']);
    Route::post('/register', [GuardianController::class, 'registerWithBiodata']);

    Route::post('/verify-email', [GuardianController::class, 'verifyEmail']);

    Route::post('/verify-phone', [GuardianController::class, 'verifyPhoneOtp']);
    Route::post('/resend-phone-otp', [GuardianController::class, 'resendPhoneOtp']);

    Route::post('/resend-email', [GuardianController::class, 'resendEmailVerification']);
    Route::post('/login', [GuardianController::class, 'login']);
    Route::post('/forget-password', [GuardianController::class, 'forgetPassword']);
    Route::post('/change-password', [GuardianController::class, 'changePassword']);
});

/*
|--------------------------------------------------------------------------
| Guardian Protected Routes
|--------------------------------------------------------------------------
*/
Route::prefix('guardians')->middleware(['auth:sanctum', 'auth:guardian'])->group(function () {
    Route::get('/profile', [GuardianController::class, 'profile']);
    Route::post('/profile/update', [GuardianController::class, 'update']);
    Route::post('/contact/change/request', [GuardianController::class, 'requestContactChange']);
    Route::post('/contact/change/confirm', [GuardianController::class, 'confirmContactChange']);
    Route::get('/dashboard/wards', [GuardianDashboardController::class, 'getWardsDashboard']);
    Route::get('/dashboard/wards/{student_id}/performance', [GuardianDashboardController::class, 'getWardPerformance']);
    Route::get('/dashboard/wards/{student_id}/attendance', [GuardianDashboardController::class, 'getWardAttendance']);
    Route::get('/dashboard/wards/{student_id}/classes/schedule', [GuardianDashboardController::class, 'getWardClassesSchedule']);
    Route::get('/dashboard/wards/{student_id}/performance-overview', [GuardianDashboardController::class, 'getWardPerformanceOverview']);
    Route::get('/dashboard/wards/{student_id}/subscription', [GuardianDashboardController::class, 'getWardSubscription']);
    Route::get('/dashboard/wards/{student_id}/weekly-report', [GuardianDashboardController::class, 'getWardWeeklyReport']);
    Route::get('/dashboard/wards/{student_id}/performance-details', [GuardianDashboardController::class, 'getWardDetailedPerformance']);
    Route::get('/audit-logs', [GuardianDashboardController::class, 'getWardAuditLogs']);
    Route::post('/wards/create-or-link', [GuardianDashboardController::class, 'createOrLinkWard']);
    Route::get('/payments/history', [GuardianDashboardController::class, 'getPaymentHistory']);
    Route::post('/payments/training/renew', [GuardianDashboardController::class, 'renewTrainingSubscription']);
    Route::post('/payments/training/add-course', [GuardianDashboardController::class, 'addTrainingCourse']);
    Route::post('/logout', [GuardianController::class, 'logout']);
});

/*
|--------------------------------------------------------------------------
| Staff Registration Verification
|--------------------------------------------------------------------------
*/
Route::prefix('staffs')->group(function () {
    // Login (restricted until verified)
    Route::post('/login', [StaffController::class, 'login']);

    // Password reset
    Route::post('/forgot-password', [StaffController::class, 'forgotPassword']);
    Route::post('/reset-password', [StaffController::class, 'resetPassword']);

    // Email verification
    Route::post('/verify-email', [StaffController::class, 'verifyEmail']);
    Route::post('/resend-email-verification', [StaffController::class, 'resendEmailVerification']);

    // Phone OTP verification
    Route::post('/verify-phone', [StaffController::class, 'verifyPhoneOtp']);
    Route::post('/resend-phone-otp', [StaffController::class, 'resendPhoneOtp']);

    Route::middleware('auth:staff')->group(function () {
        // Logout
        Route::post('/logout', [StaffController::class, 'logout']);

        // Reports & Class Interactions
        Route::post('/classes/tutor-report', [\App\Http\Controllers\FeedbackController::class, 'storeTutorReport']);
        Route::post('/classes/advisor-report', [\App\Http\Controllers\FeedbackController::class, 'storeAdvisorReport']);
        Route::get('/leaderboard', [AdminDashboardAnalyticsController::class, 'leaderboard']);
        Route::get('/leaderboard/students/{id}', [AdminDashboardAnalyticsController::class, 'studentLeaderboardDetail']);
        Route::post('/zoom/signature', [ZoomController::class, 'generateSignature']);

        // System Audit Logs & Feedbacks
        Route::get('/audit-logs', [\App\Http\Controllers\NotificationController::class, 'adminAuditLogs']);
        Route::get('/feedbacks/all', [\App\Http\Controllers\FeedbackController::class, 'adminIndex']);

        // Staff Analytics & Class Hierarchy
        Route::prefix('enrollments')->group(function () {
            Route::get('/subjects/roster', [\App\Http\Controllers\EnrollmentAnalyticsController::class, 'subjectRoster']);
            Route::get('/subjects/popular', [\App\Http\Controllers\EnrollmentAnalyticsController::class, 'mostRegisteredSubjects']);
            Route::get('/courses/hierarchy', [\App\Http\Controllers\EnrollmentAnalyticsController::class, 'courseSubjectHierarchy']);
        });
        Route::get('/courses/hierarchy', [\App\Http\Controllers\EnrollmentAnalyticsController::class, 'courseSubjectHierarchy']);
        Route::get('/classes/sessions/{classSession}/viewers', [\App\Http\Controllers\ClassesController::class, 'getSessionViewers']);
        Route::get('/analytics/traffic', [\App\Http\Controllers\AdminDashboardAnalyticsController::class, 'siteTraffic']);
        // Classes & Video Vault
        Route::get('/recorded-classes', [ClassesController::class, 'getStaffRecordedClasses']); // Video Vault for Staff (Admins, COOs, Advisors)
        Route::post('/classes/session/recording', [ClassesController::class, 'updateSessionRecording']); // Update recording link for a session
        Route::post('/classes/sessions/recording', [ClassesController::class, 'updateSessionRecording']);
        Route::post('/classes/sessions/{classSession}/status', [ClassesController::class, 'updateSessionStatus']); // Update session status

        // Notification Routes
        Route::get('/notifications', [NotificationController::class, 'index']);
        Route::post('/notifications/{id}/read', [NotificationController::class, 'markAsRead']);
        Route::post('/notifications/mark-all-read', [NotificationController::class, 'markAllAsRead']);
        Route::delete('/notifications/{id}', [NotificationController::class, 'destroy']);
        Route::get('/notifications/unread-count', [NotificationController::class, 'unreadCount']);

        // Feedback Routes
        Route::prefix('feedback')->group(function () {
            Route::get('/', [FeedbackController::class, 'index']); // My feedback history
            Route::post('/', [FeedbackController::class, 'store']); // Submit feedback
            Route::get('/{feedback}', [FeedbackController::class, 'show']); // View one feedback
            // Route::put('/{feedback}', [FeedbackController::class, 'update']); // Update my feedback
            // Route::patch('/{feedback}', [FeedbackController::class, 'update']); // Update my feedback (PATCH alternative)
            // Route::delete('/{feedback}', [FeedbackController::class, 'destroy']); // Delete my feedback
        });

        // Support Routes
        Route::prefix('support')->group(function () {
            Route::get('/', [SupportController::class, 'index']); // List my support tickets
            Route::post('/', [SupportController::class, 'store']); // Create a new support ticket
            Route::get('/{supportTicket}', [SupportController::class, 'show']); // View a specific support ticket
            Route::post('/{supportTicket}/reply', [SupportController::class, 'reply']); // Reply to a specific support ticket
            Route::patch('/{supportTicket}/close', [SupportController::class, 'close']); // Close a specific support ticket
            Route::patch('/{supportTicket}/reopen', [SupportController::class, 'reopen']); // Reopen a specific support ticket
            // Route::delete('/{supportTicket}',[SupportController::class, 'destroy']); // Delete a specific support ticket (if needed)
        });

        // Blog Categories Management
        Route::prefix('blog-categories')->group(function () {
            Route::get('/', [BlogController::class, 'categories']);
            Route::post('/', [BlogController::class, 'storeCategory']);
            Route::put('/{id}', [BlogController::class, 'updateCategory']);
            Route::post('/{id}', [BlogController::class, 'updateCategory']);
            Route::delete('/{id}', [BlogController::class, 'destroyCategory']);
        });

        // Blog Management (COO & Admin)
        Route::prefix('blogs')->group(function () {
            Route::get('/categories', [BlogController::class, 'categories']);
            Route::post('/categories', [BlogController::class, 'storeCategory']);
            Route::put('/categories/{id}', [BlogController::class, 'updateCategory']);
            Route::delete('/categories/{id}', [BlogController::class, 'destroyCategory']);
            Route::get('/', [BlogController::class, 'index']);
            Route::post('/media/upload', [BlogController::class, 'uploadMedia']);
            Route::post('/', [BlogController::class, 'store']);
            Route::get('/{id}', [BlogController::class, 'show']);
            Route::post('/{id}', [BlogController::class, 'update']);
            Route::delete('/{id}', [BlogController::class, 'destroy']);
        });
        Route::get('/blog-categories', [BlogController::class, 'categories']);
        Route::post('/blog-categories', [BlogController::class, 'storeCategory']);
    });
});

/*
 * Admin Only Protected Routes (enforced in controller)
 */
Route::prefix('admin')->middleware(['auth:sanctum', 'auth:staff', 'staff.role:admin,moderator,coo,csa,customer support'])->group(function () {
    // Enrollment Analytics & Subject Rosters
    Route::prefix('enrollments')->group(function () {
        Route::get('/subjects/roster', [\App\Http\Controllers\EnrollmentAnalyticsController::class, 'subjectRoster']);
        Route::get('/subjects/popular', [\App\Http\Controllers\EnrollmentAnalyticsController::class, 'mostRegisteredSubjects']);
        Route::get('/courses/hierarchy', [\App\Http\Controllers\EnrollmentAnalyticsController::class, 'courseSubjectHierarchy']);
        Route::get('/analytics/overview', [\App\Http\Controllers\EnrollmentAnalyticsController::class, 'overviewAnalytics']);
        Route::post('/{id}/extend', [\App\Http\Controllers\StudentController::class, 'extendEnrollment'])
            ->middleware('staff.role:admin');
        Route::post('/{id}/renew', [\App\Http\Controllers\StudentController::class, 'renewEnrollment'])
            ->middleware('staff.role:admin');
        Route::post('/{id}/terminate', [\App\Http\Controllers\PaymentController::class, 'terminateEnrollment'])
            ->middleware('staff.role:admin');
        Route::post('/{id}/approve', [\App\Http\Controllers\PaymentController::class, 'approveEnrollment'])
            ->middleware('staff.role:admin');
    });

    Route::get('/feedbacks/all', [\App\Http\Controllers\FeedbackController::class, 'adminIndex']);

    // Student Survey Analytics & Reports
    Route::prefix('surveys')->group(function () {
        Route::get('/summary', [StudentSurveyController::class, 'adminSummary']);
        Route::get('/export', [StudentSurveyController::class, 'adminExport']);
        Route::get('/{id}', [StudentSurveyController::class, 'adminShow']);
    });
    Route::patch('/feedbacks/{id}/status', [\App\Http\Controllers\FeedbackController::class, 'adminToggleStatus']);
    Route::delete('/feedbacks/{id}/admin', [\App\Http\Controllers\FeedbackController::class, 'adminDestroy']);


    // Guardians Management
    Route::get('/advisors/all', [StudentController::class, 'allAdvisors']);

    Route::prefix('guardians')->group(function () {
        Route::get('/all', [App\Http\Controllers\AdvisorDashboardController::class, 'guardians']);
        Route::get('/{id}', [App\Http\Controllers\AdvisorDashboardController::class, 'show']);
        Route::match(['put', 'patch'], '/update/{id}', [App\Http\Controllers\AdvisorDashboardController::class, 'update'])
            ->middleware('staff.role:admin');
        Route::match(['put', 'patch'], '/{id}', [App\Http\Controllers\AdvisorDashboardController::class, 'update'])
            ->middleware('staff.role:admin');
    });

    Route::prefix('dashboard')->group(function () {
        Route::get('/leaderboard', [AdminDashboardAnalyticsController::class, 'leaderboard']); // Leaderboard
        Route::get('/leaderboard/students/{id}', [AdminDashboardAnalyticsController::class, 'studentLeaderboardDetail']); // Student Subject & Daily Leaderboard Detail
        Route::get('/mock-analytics', [AdminDashboardAnalyticsController::class, 'examAnalytics']); // Exam Analytics
    });

    // Staffs Management
    Route::get('/audit-logs', [\App\Http\Controllers\NotificationController::class, 'adminAuditLogs']);

    // Assessment Routes (read-only for admin)
    Route::prefix('assessments')->group(function () {
        Route::get('/', [AssessmentController::class, 'adminIndex']);
        Route::get('/{assessment}', [AssessmentController::class, 'adminShow']);
        Route::get('/{assessment}/stats', [AssessmentController::class, 'adminStats']);
        Route::get('/{assessment}/submissions', [AssessmentController::class, 'adminSubmissions']);
        Route::get('/{assessment}/submissions/{submission}', [AssessmentController::class, 'adminSubmissionDetail']);
        Route::post('/{assessment}/publish', [AssessmentController::class, 'publish']);
        Route::delete('/{assessment}', [AssessmentController::class, 'destroy']);
    });

    Route::prefix('staffs')->group(function () {
        Route::post('/classes/tutor-report', [\App\Http\Controllers\FeedbackController::class, 'storeTutorReport']);

        Route::get('/all', [StaffController::class, 'index']); // List all staff members
        Route::get('/{id}', [StaffController::class, 'show']); // View a specific staff member's details
        Route::post('/register', [StaffController::class, 'store']); // Registration a new Staff
        Route::put('/update/{id}', [StaffController::class, 'update']); // Update staff member details
        Route::post('/restore/{id}', [StaffController::class, 'restore']); // Restore a soft-deleted staff member
        Route::delete('/destroy/{id}', [StaffController::class, 'destroy']); // Soft delete a staff member
        Route::post('/active', [StaffController::class, 'activeStaffs']); // Test Route
    });

    // Course Management
    Route::get('/courses/hierarchy', [\App\Http\Controllers\EnrollmentAnalyticsController::class, 'courseSubjectHierarchy']);
    Route::get('/classes/sessions/{classSession}/viewers', [\App\Http\Controllers\ClassesController::class, 'getSessionViewers']);
    Route::get('/analytics/traffic', [\App\Http\Controllers\AdminDashboardAnalyticsController::class, 'siteTraffic']);

    Route::prefix('courses')->group(function () {
        Route::post('/', [CourseController::class, 'store']);
        Route::put('/update/{id}', [CourseController::class, 'update']);
        Route::put('/{id}', [CourseController::class, 'update']);
        Route::delete('/destroy/{id}', [CourseController::class, 'destroy']);
        Route::delete('/{id}', [CourseController::class, 'destroy']);
        Route::post('/restore/{id}', [CourseController::class, 'restore']);
        Route::get('/disenrollments', [CourseController::class, 'getDisenrolledCourses']); // List all course disenrollments
    });

    // Subject Management
    Route::prefix('subjects')->group(function () {
        Route::get('/all', [SubjectController::class, 'allSubjects']); // View all subjects (including inactive)
        Route::post('/', [SubjectController::class, 'store']); // Create new subject
        Route::put('/update/{id}', [SubjectController::class, 'update']); // Update subject
        Route::put('/{id}', [SubjectController::class, 'update']);
        Route::delete('/destroy/{id}', [SubjectController::class, 'destroy']); // Soft delete subject
        Route::delete('/{id}', [SubjectController::class, 'destroy']);
        Route::post('/restore/{id}', [SubjectController::class, 'restore']); // Restore soft-deleted subject
    });

    // Classes Management
    Route::prefix('classes')->group(function () {
        Route::post('/create', [ClassesController::class, 'store']); // Create class, class schedule, assign staff to class and class sessions
        Route::put('/update/{id}', [ClassesController::class, 'update']); // Update class, staff assignments, schedules and sessions
        Route::post('/update/{id}', [ClassesController::class, 'update']);
        Route::delete('/destroy/{id}', [ClassesController::class, 'destroy']); // Deactivate class and cleanup future sessions
        Route::get('/all', [ClassesController::class, 'allClassesSchedule']); // List all classes
        Route::post('/session/recording', [ClassesController::class, 'updateSessionRecording']);
        Route::post('/sessions/recording', [ClassesController::class, 'updateSessionRecording']);
        Route::post('/sessions/{classSession}/status', [ClassesController::class, 'updateSessionStatus']);
        Route::match(['patch', 'post'], '/sessions/{id}/reschedule', [ClassesController::class, 'rescheduleSession']);
        Route::match(['patch', 'post'], '/sessions/{id}/cancel', [ClassesController::class, 'cancelSession']);
        Route::match(['patch', 'post'], '/sessions/{id}/reopen', [ClassesController::class, 'reopenSession']);
        Route::delete('/sessions/{id}', [ClassesController::class, 'destroySession']);
        Route::post('/sessions/{id}/check-clash', [ClassesController::class, 'checkSessionClash']);
        Route::match(['patch', 'post'], '/{id}/reschedule', [ClassesController::class, 'rescheduleSession']);
        Route::match(['patch', 'post'], '/{id}/cancel', [ClassesController::class, 'cancelSession']);
        Route::match(['patch', 'post'], '/{id}/reopen', [ClassesController::class, 'reopenSession']);
    });

    // Session Management Direct Routes (/api/admin/sessions/...)
    Route::prefix('sessions')->group(function () {
        Route::match(['patch', 'post'], '/{id}/reschedule', [ClassesController::class, 'rescheduleSession']);
        Route::match(['patch', 'post'], '/{id}/cancel', [ClassesController::class, 'cancelSession']);
        Route::match(['patch', 'post'], '/{id}/reopen', [ClassesController::class, 'reopenSession']);
        Route::delete('/{id}', [ClassesController::class, 'destroySession']);
        Route::post('/{id}/check-clash', [ClassesController::class, 'checkSessionClash']);
    });

    // Student Management
    Route::prefix('students')->group(function () {
        Route::post('/complimentary-registration', [StudentController::class, 'createComplimentaryRegistration'])
            ->middleware('staff.role:admin');
        Route::prefix('/{studentId}/enrollments/{enrollmentId}/jamb-repair')
            ->where(['studentId' => '[0-9]+', 'enrollmentId' => '[0-9]+'])
            ->middleware(['staff.role:admin', 'throttle:30,1'])
            ->group(function () {
                Route::get('/preview', [JambEnrollmentRepairController::class, 'preview']);
                Route::post('/apply', [JambEnrollmentRepairController::class, 'apply']);
                Route::get('/manual-preview', [JambEnrollmentRepairController::class, 'manualPreview']);
                Route::post('/manual-apply', [JambEnrollmentRepairController::class, 'manualApply']);
            });
        Route::post('/{id}/change-subject', [StudentController::class, 'changeSubject'])
            ->middleware('staff.role:admin');
        Route::post('/restore/{id}', [StudentController::class, 'restore']); // Restore a soft-deleted student
        Route::delete('/destroy/{id}', [StudentController::class, 'destroy']); // Soft delete a student
        Route::get('/all', [StudentController::class, 'index']); // List all students
        Route::get('/{id}', [StudentController::class, 'show']); // Show student details
        Route::match(['put', 'patch'], '/update/{id}', [StudentController::class, 'update']);
        Route::match(['put', 'patch'], '/update', [StudentController::class, 'update']); // Update student profile
        Route::match(['put', 'patch'], '/{id}', [StudentController::class, 'update']);
        Route::post('/{id}/guardians', [StudentController::class, 'assignGuardian']);
        Route::delete('/{id}/guardians/{guardianId}', [StudentController::class, 'detachGuardian']);
        Route::post('/{id}/advisors', [StudentController::class, 'assignAdvisor']);
        Route::delete('/{id}/advisors/{staffId}', [StudentController::class, 'detachAdvisor']);
    });

    // Exam Body Management
    Route::prefix('exam-bodies')->group(function () {
        Route::get('/all', [ExamBodyController::class, 'index']); // List all exam bodies (including inactive)
        Route::post('/', [ExamBodyController::class, 'store']); // Create new exam body
        Route::get('/{id}', [ExamBodyController::class, 'show']); // Show exam body details
        Route::put('/update/{id}', [ExamBodyController::class, 'update']); // Update exam body
        Route::delete('/destroy/{id}', [ExamBodyController::class, 'destroy']); // Soft delete exam body
    });

    // Exam Data Management
    Route::prefix('exam-data')->group(function () {

        // List exam bodies
        Route::get('/bodies', [ExamYearController::class, 'examBodies']);

        // List subjects with exam year count
        Route::get('/subjects', [ExamYearController::class, 'subjects']);

        // List exam years
        Route::get('/years', [ExamYearController::class, 'years']);

        // List questions
        Route::get('/questions', [ExamYearController::class, 'questions']);
    });

    // Exam Year Management
    Route::prefix('exam-years')->group(function () {
        Route::get('/all', [ExamYearController::class, 'index']); // List all exam years (including inactive)
        Route::post('/', [ExamYearController::class, 'store']); // Create new exam year
        Route::get('/{id}', [ExamYearController::class, 'show']); // Show exam year details
        Route::put('/update/{id}', [ExamYearController::class, 'update'])
            ->middleware('staff.role:admin,super_admin,superadmin,moderator'); // Update exam year
        Route::delete('/destroy/{id}', [ExamYearController::class, 'destroy']); // Soft delete exam year
    });

    // Past Question Group Management
    Route::prefix('past-question-groups')->group(function () {
        Route::post('/', [PastQuestionGroupController::class, 'store']); // Create new past question group
        Route::get('/all', [PastQuestionGroupController::class, 'index']); // List all past question groups (including inactive)
        Route::get('/{id}', [PastQuestionGroupController::class, 'show']); // Show past question group details
        Route::put('/update/{id}', [PastQuestionGroupController::class, 'update']); // Update past question group
        Route::post('/restore/{id}', [PastQuestionGroupController::class, 'restore']); // Restore soft-deleted past question group
        Route::delete('/destroy/{id}', [PastQuestionGroupController::class, 'destroy']); // Soft delete past question group
    });

    // Past Question Management
    Route::prefix('past-questions')->group(function () {
        Route::post('/upload-image', [PastQuestionController::class, 'uploadImage']);
        Route::post('/', [PastQuestionController::class, 'store']); // Create new past question
        Route::get('/all', [PastQuestionController::class, 'index']); // List all past questions (including inactive)
        Route::get('/{id}', [PastQuestionController::class, 'show']); // Show past question details
        Route::put('/update/{id}', [PastQuestionController::class, 'update']); // Update past question
        Route::post('/restore/{id}', [PastQuestionController::class, 'restore']); // Restore soft-deleted past question
        Route::delete('/destroy/{id}', [PastQuestionController::class, 'destroy']); // Soft delete past question
    });

    // Past Question Option Management
    Route::prefix('past-question-options')->group(function () {
        Route::put('/update/{id}', [PastQuestionOptionController::class, 'update']); // Update past question option
        Route::post('/restore/{id}', [PastQuestionOptionController::class, 'restore']); // Restore soft-deleted past question option
        Route::delete('/destroy/{id}', [PastQuestionOptionController::class, 'destroy']); // Soft delete past question option
    });

    // Payment Management
    Route::prefix('payments')->group(function () {
        Route::get('/all', [PaymentController::class, 'index']); // List all payments with filters
        Route::get('/bank-transfers', [PaymentController::class, 'adminBankTransfers']);
        Route::post('/{payment}/bank-transfer/approve', [PaymentController::class, 'approveBankTransfer'])
            ->middleware('staff.role:admin');
        Route::post('/{payment}/bank-transfer/resend-receipt', [PaymentController::class, 'resendBankTransferReceipt'])
            ->middleware('staff.role:admin');
        Route::post('/{payment}/bank-transfer/reject', [PaymentController::class, 'rejectBankTransfer'])
            ->middleware('staff.role:admin');
        Route::post('/{payment}/bank-transfer/terminate', [PaymentController::class, 'terminateBankTransfer'])
            ->middleware('staff.role:admin');
        Route::post('/enrollments/{id}/terminate', [PaymentController::class, 'terminateEnrollment'])
            ->middleware('staff.role:admin');
        Route::get('/registration-recovery/search', [PaymentController::class, 'searchRegistrationRecovery']);
        Route::post('/{payment}/registration-recovery', [PaymentController::class, 'completeRegistrationRecovery'])
            ->middleware('staff.role:admin');
    });

    Route::prefix('special-event-calendars')->group(function () {
        // Special-event calendar management for country-specific achievement windows.
        Route::get('/', [SpecialEventCalendarController::class, 'index']); // List calendars and filter by country, event, status, or year
        Route::get('/{specialEventCalendar}', [SpecialEventCalendarController::class, 'show']); // View one calendar entry
        Route::post('/', [SpecialEventCalendarController::class, 'store'])
            ->middleware('staff.role:admin'); // Create a calendar entry; local dates are stored as UTC
        Route::put('/{specialEventCalendar}', [SpecialEventCalendarController::class, 'update'])
            ->middleware('staff.role:admin'); // Replace a calendar entry
        Route::patch('/{specialEventCalendar}', [SpecialEventCalendarController::class, 'update'])
            ->middleware('staff.role:admin'); // Partially update a calendar entry
        Route::delete('/{specialEventCalendar}', [SpecialEventCalendarController::class, 'destroy'])
            ->middleware('staff.role:admin'); // Deactivate a calendar entry without deleting history
    });

    // Notification Routes
    Route::get('/notifications', [NotificationController::class, 'index']);
    Route::post('/notifications/{id}/read', [NotificationController::class, 'markAsRead']);
    Route::post('/notifications/mark-all-read', [NotificationController::class, 'markAllAsRead']);
    Route::delete('/notifications/{id}', [NotificationController::class, 'destroy']);
    Route::get('/notifications/unread-count', [NotificationController::class, 'unreadCount']);

    // Feedback Routes
    Route::prefix('feedback')->group(function () {
        Route::get('/', [FeedbackController::class, 'index']); // My feedback history
        Route::post('/', [FeedbackController::class, 'store']); // Submit feedback
        Route::get('/{feedback}', [FeedbackController::class, 'show']); // View one feedback
        Route::put('/{feedback}', [FeedbackController::class, 'update']); // Update my feedback
        Route::patch('/{feedback}', [FeedbackController::class, 'update']); // Update my feedback (PATCH alternative)
        Route::delete('/{feedback}', [FeedbackController::class, 'destroy']); // Delete my feedback
    });

    // Support Routes
    Route::prefix('support')->group(function () {
        Route::get('/', [AdminSupportController::class, 'index']); // List all support tickets
        Route::get('/analytics', [AdminSupportController::class, 'analytics']); // Support analytics
        Route::get('/{supportTicket}', [AdminSupportController::class, 'show']); // View a specific support ticket
        Route::patch('/{supportTicket}/assign', [AdminSupportController::class, 'assign']); // Assign a specific support ticket to a staff member
        Route::post('/{supportTicket}/reply', [AdminSupportController::class, 'reply']); // Reply to a specific support ticket
        Route::patch('/{supportTicket}/status', [AdminSupportController::class, 'status']); // Update the status of a specific support ticket
        Route::patch('/{supportTicket}/priority', [AdminSupportController::class, 'priority']); // Update the priority of a specific support ticket
        Route::delete('/{supportTicket}', [AdminSupportController::class, 'destroy']); // Delete a specific support ticket
    });

    // Interactive Courses - Modules Management
    Route::prefix('modules')->group(function () {
        Route::get('/subject/{subjectId}', [ModuleController::class, 'index']);
        Route::post('/subject/{subjectId}', [ModuleController::class, 'store']);
        Route::get('/{id}', [ModuleController::class, 'show']);
        Route::put('/{id}', [ModuleController::class, 'update']);
        Route::post('/{id}/publish', [ModuleController::class, 'publish']);
        Route::post('/{id}/archive', [ModuleController::class, 'archive']);
        Route::delete('/{id}', [ModuleController::class, 'destroy']);
        Route::post('/{id}/restore', [ModuleController::class, 'restore']);
        Route::post('/subject/{subjectId}/reorder', [ModuleController::class, 'reorder']);
    });

    // Interactive Courses - Lessons Management
    Route::prefix('lessons')->group(function () {
        Route::get('/module/{moduleId}', [LessonController::class, 'index']);
        Route::post('/module/{moduleId}', [LessonController::class, 'store']);
        Route::get('/{id}', [LessonController::class, 'show']);
        Route::put('/{id}', [LessonController::class, 'update']);
        Route::post('/{id}/publish', [LessonController::class, 'publish']);
        Route::post('/{id}/archive', [LessonController::class, 'archive']);
        Route::delete('/{id}', [LessonController::class, 'destroy']);
        Route::post('/module/{moduleId}/reorder', [LessonController::class, 'reorder']);
    });

    // Interactive Courses - Lesson Materials Management
    Route::prefix('lesson-materials')->group(function () {
        Route::get('/lesson/{lessonId}', [LessonMaterialController::class, 'index']);
        Route::post('/lesson/{lessonId}', [LessonMaterialController::class, 'store']);
        Route::get('/{id}', [LessonMaterialController::class, 'show']);
        Route::put('/{id}', [LessonMaterialController::class, 'update']);
        Route::delete('/{id}', [LessonMaterialController::class, 'destroy']);
        Route::post('/lesson/{lessonId}/reorder', [LessonMaterialController::class, 'reorder']);
    });

    // Interactive Courses - Quizzes Management
    Route::prefix('quizzes')->group(function () {
        Route::get('/lesson/{lessonId}', [QuizController::class, 'index']);
        Route::post('/lesson/{lessonId}', [QuizController::class, 'store']);
        Route::get('/{id}', [QuizController::class, 'show']);
        Route::put('/{id}', [QuizController::class, 'update']);
        Route::post('/{id}/publish', [QuizController::class, 'publish']);
        Route::post('/{id}/archive', [QuizController::class, 'archive']);
        Route::delete('/{id}', [QuizController::class, 'destroy']);
        Route::get('/{id}/submissions', [QuizController::class, 'submissions']);
        Route::get('/{id}/submissions/{submissionId}', [QuizController::class, 'submissionDetail']);
    });

    // Interactive Courses - Progress Analytics
    Route::prefix('course-progress')->group(function () {
        Route::get('/subject/{subjectId}/overview', [LessonProgressController::class, 'subjectOverview']);
        Route::get('/student/{studentId}/subject/{subjectId}', [LessonProgressController::class, 'studentProgress']);
    });

    // Bootcamp Management (Mirrored Schedules, Tracked Class Links, CBTs, Questions, Participants, PIN Reset)
    Route::prefix('bootcamp')->group(function () {
        Route::get('/schedules', [AdminBootcampController::class, 'schedules']);
        Route::get('/available-schedules', [AdminBootcampController::class, 'availableSchedules']);
        Route::post('/schedules', [AdminBootcampController::class, 'storeSchedule']);
        Route::post('/schedules/{id}/regenerate-token', [AdminBootcampController::class, 'regenerateScheduleToken']);
        Route::get('/schedules/{id}/joins', [AdminBootcampController::class, 'scheduleJoins']);
        Route::delete('/schedules/{id}', [AdminBootcampController::class, 'destroySchedule']);
        Route::get('/cbts', [AdminBootcampController::class, 'index']);
        Route::post('/cbts', [AdminBootcampController::class, 'store']);
        Route::get('/cbts/{id}', [AdminBootcampController::class, 'show']);
        Route::put('/cbts/{id}', [AdminBootcampController::class, 'update']);
        Route::patch('/cbts/{id}/toggle-active', [AdminBootcampController::class, 'toggleActive']);
        Route::post('/cbts/{id}/regenerate-token', [AdminBootcampController::class, 'regenerateToken']);
        Route::delete('/cbts/{id}', [AdminBootcampController::class, 'destroy']);
        Route::post('/upload-image', [AdminBootcampController::class, 'uploadImage']);
        Route::get('/participants', [AdminBootcampController::class, 'participants']);
        Route::get('/participants/{id}/subject-performance', [AdminBootcampController::class, 'participantSubjectPerformance'])
            ->whereNumber('id');
        Route::post('/participants/{id}/reset-pin', [AdminBootcampController::class, 'resetParticipantPin']);
    });
});

/*
 * Tutor Only Protected Routes (enforced in controller)
 */
Route::prefix('tutor')->middleware(['auth:sanctum', 'auth:staff', 'staff.role:tutor,admin,moderator,teacher,advisor,course_advisor,coo'])->group(function () {
    Route::get('/dashboard/overview', [\App\Http\Controllers\TutorDashboardController::class, 'overview']);
    Route::post('/classes/sessions/{classSession}/conclude', [\App\Http\Controllers\TutorDashboardController::class, 'concludeSession']);
    Route::prefix('classes')->group(function () {
        Route::get('/schedule', [ClassesController::class, 'tutorClassesSchedule']); // Get tutor schedule with attendance status
    });

    // Assessment Routes (tutor only)
    Route::prefix('assessments')->group(function () {
        Route::post('/upload', [AssessmentController::class, 'upload']);
        Route::get('/', [AssessmentController::class, 'tutorIndex']);
        Route::post('/', [AssessmentController::class, 'store']);
        Route::get('/{assessment}', [AssessmentController::class, 'show']);
        Route::put('/{assessment}', [AssessmentController::class, 'update']);
        Route::delete('/{assessment}', [AssessmentController::class, 'destroy']);
        Route::post('/{assessment}/publish', [AssessmentController::class, 'publish']);
        Route::get('/{assessment}/submissions', [AssessmentController::class, 'submissions']);
        Route::get('/{assessment}/submissions/{submission}', [AssessmentController::class, 'submission']);
        Route::post('/{assessment}/submissions/{submission}/grade', [AssessmentController::class, 'grade']);
        Route::post('/{assessment}/submissions/{submission}/reopen', [AssessmentController::class, 'reopen']);
    });

    // Tutor Course Authoring Routes
    Route::prefix('modules')->group(function () {
        Route::get('/subject/{subjectId}', [ModuleController::class, 'index']);
        Route::post('/subject/{subjectId}', [ModuleController::class, 'store']);
        Route::get('/{id}', [ModuleController::class, 'show']);
        Route::put('/{id}', [ModuleController::class, 'update']);
        Route::post('/{id}/publish', [ModuleController::class, 'publish']);
        Route::post('/{id}/archive', [ModuleController::class, 'archive']);
        Route::delete('/{id}', [ModuleController::class, 'destroy']);
        Route::post('/subject/{subjectId}/reorder', [ModuleController::class, 'reorder']);
    });

    Route::prefix('lessons')->group(function () {
        Route::get('/module/{moduleId}', [LessonController::class, 'index']);
        Route::post('/module/{moduleId}', [LessonController::class, 'store']);
        Route::get('/{id}', [LessonController::class, 'show']);
        Route::put('/{id}', [LessonController::class, 'update']);
        Route::post('/{id}/publish', [LessonController::class, 'publish']);
        Route::post('/{id}/archive', [LessonController::class, 'archive']);
        Route::delete('/{id}', [LessonController::class, 'destroy']);
        Route::post('/module/{moduleId}/reorder', [LessonController::class, 'reorder']);
    });

    Route::prefix('lesson-materials')->group(function () {
        Route::get('/lesson/{lessonId}', [LessonMaterialController::class, 'index']);
        Route::post('/lesson/{lessonId}', [LessonMaterialController::class, 'store']);
        Route::get('/{id}', [LessonMaterialController::class, 'show']);
        Route::put('/{id}', [LessonMaterialController::class, 'update']);
        Route::delete('/{id}', [LessonMaterialController::class, 'destroy']);
        Route::post('/lesson/{lessonId}/reorder', [LessonMaterialController::class, 'reorder']);
    });

    Route::prefix('quizzes')->group(function () {
        Route::get('/lesson/{lessonId}', [QuizController::class, 'index']);
        Route::post('/lesson/{lessonId}', [QuizController::class, 'store']);
        Route::get('/{id}', [QuizController::class, 'show']);
        Route::put('/{id}', [QuizController::class, 'update']);
        Route::post('/{id}/publish', [QuizController::class, 'publish']);
        Route::post('/{id}/archive', [QuizController::class, 'archive']);
        Route::delete('/{id}', [QuizController::class, 'destroy']);
        Route::get('/{id}/submissions', [QuizController::class, 'submissions']);
        Route::get('/{id}/submissions/{submissionId}', [QuizController::class, 'submissionDetail']);
    });
});

/*
 * Tutor Only Protected Routes (enforced in controller)
 */
Route::prefix('advisor')->middleware(['auth:sanctum', 'auth:staff', 'staff.role:advisor,course_advisor,course advisor,admin,moderator,coo'])->group(function () {
    Route::get('/students/all', [StudentController::class, 'index']);
    // Enrollment Analytics & Subject Rosters
    Route::prefix('enrollments')->group(function () {
        Route::get('/subjects/roster', [\App\Http\Controllers\EnrollmentAnalyticsController::class, 'subjectRoster']);
        Route::get('/subjects/popular', [\App\Http\Controllers\EnrollmentAnalyticsController::class, 'mostRegisteredSubjects']);
        Route::get('/courses/hierarchy', [\App\Http\Controllers\EnrollmentAnalyticsController::class, 'courseSubjectHierarchy']);
        Route::get('/analytics/overview', [\App\Http\Controllers\EnrollmentAnalyticsController::class, 'overviewAnalytics']);
    });

    Route::prefix('classes')->group(function () {
        Route::get('/schedule', [ClassesController::class, 'advisorClassesSchedule']);
        Route::post('/classes/report', [\App\Http\Controllers\FeedbackController::class, 'storeAdvisorReport']); // Get advisor schedule with attendance status
        Route::post('/session/recording', [ClassesController::class, 'updateSessionRecording']);
        Route::post('/sessions/recording', [ClassesController::class, 'updateSessionRecording']);
    });

    // Advisor Dashboard
    Route::prefix('dashboard')->group(function () {
        Route::get('/stats', [AdvisorDashboardController::class, 'stats']); // Get average points and attempts
    });

    // Assessment Routes (read-only for advisor)
    Route::prefix('assessments')->group(function () {
        Route::get('/', [AssessmentController::class, 'advisorIndex']);
        Route::get('/{assessment}/stats', [AssessmentController::class, 'advisorStats']);
    });

    // Guardians Management
    Route::get('/advisors/all', [StudentController::class, 'allAdvisors']);

    Route::prefix('guardians')->group(function () {
        Route::get('/all', [AdvisorDashboardController::class, 'guardians']); // List all guardians and their wards
        Route::get('/{id}', [AdvisorDashboardController::class, 'show']);
    });

    // Student Management
    Route::prefix('students')->group(function () {
        // Route::post('/restore/{id}', [StudentController::class, 'restore']); // Restore a soft-deleted student
        // Route::delete('/destroy/{id}', [StudentController::class, 'destroy']); // Soft delete a student
        Route::get('/all', [StudentController::class, 'index']); // List all students
        Route::get('/{id}', [StudentController::class, 'show']); // Show student details
        Route::match(['put', 'patch'], '/update/{id}', [StudentController::class, 'update']);
        Route::match(['put', 'patch'], '/update', [StudentController::class, 'update']);
        Route::match(['put', 'patch'], '/{id}', [StudentController::class, 'update']);
    });
});

// Alias for singular 'staff' prefix to support both api/staff and api/staffs
Route::prefix('staff')->middleware('auth:staff')->group(function () {
    Route::post('/classes/session/recording', [\App\Http\Controllers\ClassesController::class, 'updateSessionRecording']);
    Route::post('/classes/sessions/recording', [\App\Http\Controllers\ClassesController::class, 'updateSessionRecording']);
});
