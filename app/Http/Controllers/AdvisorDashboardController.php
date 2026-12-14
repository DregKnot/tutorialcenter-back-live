<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use App\Models\ExamAttempt;
use App\Models\Student;
use App\Models\Guardian;

class AdvisorDashboardController extends Controller
{
    /**
     * Get dashboard statistics (Average attempts and points)
     */
    public function stats(Request $request)
    {
        // Calculate average attempts per student
        $totalAttempts = ExamAttempt::count();
        $totalStudents = Student::count();
        
        $averageAttemptsPerStudent = $totalStudents > 0 ? round($totalAttempts / $totalStudents, 2) : 0;
        
        // Calculate average point across all exams
        $averagePointPerExam = ExamAttempt::avg('percentage') ?? 0;
        
        return response()->json([
            'average_attempts_per_student' => $averageAttemptsPerStudent,
            'average_point_per_exam' => round($averagePointPerExam, 2),
        ], 200);
    }

    /**
     * Get all guardians and their wards
     */
    public function guardians(Request $request)
    {
        // Fetch guardians with their associated students and academic enrollments
        $guardians = Guardian::with([
            'students.courseEnrollments.course',
            'students.courseEnrollments.subjects.subject',
        ])
        ->orderBy('created_at', 'desc')
        ->get();
        
        return response()->json([
            'message' => 'Guardians retrieved successfully',
            'guardians' => $guardians,
        ], 200);
    }

    /**
     * Get a single guardian and their wards with academic enrollments
     */
    public function show(Request $request, $id)
    {
        $guardian = Guardian::with([
            'students.courseEnrollments.course',
            'students.courseEnrollments.subjects.subject',
        ])->find($id);

        if (!$guardian) {
            return response()->json([
                'message' => 'Guardian not found.',
            ], 404);
        }

        return response()->json([
            'message' => 'Guardian retrieved successfully',
            'guardian' => $guardian,
        ], 200);
    }

    /**
     * Update a guardian's profile information (admin only).
     */
    public function update(Request $request, $id)
    {
        $guardian = Guardian::find($id);

        if (!$guardian) {
            return response()->json([
                'message' => 'Guardian not found.',
            ], 404);
        }

        $validator = Validator::make($request->all(), [
            'firstname' => 'sometimes|required|string|max:50',
            'surname' => 'sometimes|required|string|max:50',
            'email' => [
                'sometimes',
                'required',
                'email',
                'max:100',
                Rule::unique('guardians', 'email')->ignore($guardian->id),
            ],
            'tel' => [
                'sometimes',
                'nullable',
                'string',
                'max:25',
                Rule::unique('guardians', 'tel')->ignore($guardian->id),
            ],
            'gender' => 'sometimes|nullable|string|in:male,female,others',
            'date_of_birth' => 'sometimes|nullable|date|before:today',
            'location' => 'sometimes|nullable|string|max:255',
            'address' => 'sometimes|nullable|string|max:500',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $data = $validator->validated();
        $fields = ['firstname', 'surname', 'email', 'tel', 'gender', 'date_of_birth', 'location', 'address'];
        $updateData = [];

        foreach ($fields as $field) {
            if (array_key_exists($field, $data)) {
                $updateData[$field] = $data[$field];
            }
        }

        DB::transaction(function () use ($guardian, $updateData) {
            if (!empty($updateData)) {
                $guardian->update($updateData);
            }
        });

        return response()->json([
            'message' => 'Guardian updated successfully.',
            'guardian' => $guardian->fresh([
                'students.courseEnrollments.course',
                'students.courseEnrollments.subjects.subject',
            ]),
        ], 200);
    }
}
