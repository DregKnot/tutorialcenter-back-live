<?php

namespace App\Services;

use App\Models\ExamAttempt;
use App\Models\Student;

class StudentLeaderboardService
{
    private const LIMIT = 20;

    public function standings(int $viewerId): array
    {
        $rows = Student::query()
            ->join('exam_attempts as a', function ($join) {
                $join->on('students.id', '=', 'a.student_id')
                    ->where('a.status', ExamAttempt::COMPLETED);
            })
            ->select('students.id', 'students.firstname', 'students.surname', 'students.profile_picture')
            ->selectRaw('COUNT(a.id) AS total_attempts')
            ->selectRaw('COALESCE(SUM(a.correct_answers), 0) AS total_correct_answers')
            ->selectRaw('SUM(a.correct_answers + a.wrong_answers) AS total_answered')
            ->selectRaw('SUM(a.total_questions) AS total_questions')
            ->selectRaw('SUM(CASE WHEN a.correct_answers >= 0 AND a.wrong_answers >= 0
                AND a.total_questions > 0 AND a.correct_answers + a.wrong_answers <= a.total_questions
                THEN 0 ELSE 1 END) AS incomplete_metrics')
            ->selectRaw('MAX(a.percentage) AS highest_score')
            ->selectRaw('ROUND(AVG(a.percentage), 2) AS average_score')
            ->groupBy('students.id', 'students.firstname', 'students.surname', 'students.profile_picture')
            ->orderByDesc('total_correct_answers')
            ->orderByDesc('highest_score')
            ->orderByDesc('total_attempts')
            ->orderByDesc('average_score')
            ->orderBy('students.id')
            ->limit(self::LIMIT)
            ->get()
            ->values()
            ->map(static function ($student, $index) {
                $correct = (int) $student->total_correct_answers;
                $valid = (int) $student->incomplete_metrics === 0;

                return [
                    'rank' => $index + 1,
                    'student_id' => (int) $student->id,
                    'name' => trim($student->firstname.' '.$student->surname),
                    'profile_picture' => $student->profile_picture,
                    'total_correct_answers' => $correct,
                    'total_attempts' => (int) $student->total_attempts,
                    'answer_accuracy' => $valid ? self::percent($correct, (int) $student->total_answered) : null,
                    'exam_performance' => $valid ? self::percent($correct, (int) $student->total_questions) : null,
                ];
            });

        if ($rows->contains('student_id', $viewerId)) {
            $viewerStatus = 'ranked';
        } else {
            $hasAttempts = ExamAttempt::query()
                ->where('student_id', $viewerId)
                ->where('status', ExamAttempt::COMPLETED)
                ->exists();
            $viewerStatus = $hasAttempts ? 'outside_top_20' : 'no_attempts';
        }

        return ['data' => $rows, 'viewer_status' => $viewerStatus];
    }

    private static function percent(int $correct, int $denominator): ?float
    {
        return $denominator > 0 ? round(100 * $correct / $denominator, 1) : null;
    }
}
