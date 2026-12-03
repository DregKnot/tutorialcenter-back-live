<?php

namespace App\Http\Controllers;

use App\Models\Student;
use App\Services\StudentLeaderboardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StudentLeaderboardController extends Controller
{
    public function index(Request $request, StudentLeaderboardService $leaderboard): JsonResponse
    {
        $student = $request->user();
        abort_unless($student instanceof Student, 403);

        return response()->json($leaderboard->standings((int) $student->id));
    }
}
