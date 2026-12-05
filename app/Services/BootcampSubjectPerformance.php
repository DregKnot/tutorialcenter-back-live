<?php

namespace App\Services;

use App\Models\BootcampCbtAttempt;

class BootcampSubjectPerformance
{
    /** @param iterable<BootcampCbtAttempt> $attempts Only this participant's attempts */
    public function summarize(iterable $attempts): array
    {
        $totals = $this->emptyTotals();
        $subjects = [];

        foreach ($attempts as $attempt) {
            if ($attempt->submitted_at === null) {
                continue;
            }

            $cbt = $attempt->cbt;
            $track = trim((string) $cbt?->subject_track);
            $subjectId = $cbt?->subject_id;
            $key = $subjectId !== null
                ? "subject:{$subjectId}"
                : ($track !== '' ? "track:{$track}" : "unassigned:{$attempt->bootcamp_cbt_id}");

            $subjects[$key] ??= [
                ...$this->emptyTotals(),
                'key' => $key,
                'subject' => $subjectId !== null || $track !== ''
                    ? ($cbt?->subject_label ?: 'Unknown subject')
                    : ('Unassigned subject' . ($cbt?->title ? " ({$cbt->title})" : '')),
                'subject_assigned' => $subjectId !== null || $track !== '',
            ];

            $breakdown = $attempt->answerBreakdown();
            $this->accumulate($subjects[$key], $attempt, $breakdown);
            $this->accumulate($totals, $attempt, $breakdown);
        }

        $subjects = array_values(array_map(fn ($subject) => $this->finalize($subject), $subjects));
        usort($subjects, static fn ($a, $b) =>
            ($b['subject_assigned'] <=> $a['subject_assigned']) ?: (($b['exam_score_percent'] ?? -1) <=> ($a['exam_score_percent'] ?? -1))
            ?: strcmp($a['subject'], $b['subject']) ?: strcmp($a['key'], $b['key'])
        );
        $highest = null;
        foreach ($subjects as $subject) {
            if ($subject['subject_assigned'] && $subject['exam_score_percent'] !== null) {
                $highest = $subject['exam_score_percent'];
                break;
            }
        }
        foreach ($subjects as &$subject) {
            $subject['highest_score'] = $subject['subject_assigned']
                && $highest !== null && $subject['exam_score_percent'] === $highest;
        }
        unset($subject);

        return ['totals' => $this->finalize($totals), 'subjects' => $subjects];
    }

    private function emptyTotals(): array
    {
        return [
            'completed_tests' => 0,
            'correct' => 0,
            'wrong' => 0,
            'skipped' => 0,
            'total_questions' => 0,
            'time_taken_seconds' => 0,
            'attempts_missing_breakdown' => 0,
        ];
    }

    private function accumulate(array &$totals, BootcampCbtAttempt $attempt, ?array $breakdown): void
    {
        $totals['completed_tests']++;
        $totals['correct'] += (int) $attempt->score;
        $totals['total_questions'] += (int) $attempt->total_questions;
        $totals['time_taken_seconds'] += (int) $attempt->time_taken_seconds;

        if ($breakdown === null) {
            $totals['attempts_missing_breakdown']++;
        } else {
            $totals['wrong'] += $breakdown['wrong'];
            $totals['skipped'] += $breakdown['skipped'];
        }
    }

    private function finalize(array $totals): array
    {
        if ($totals['attempts_missing_breakdown'] > 0) {
            $totals['wrong'] = null;
            $totals['skipped'] = null;
        }

        $totals['exam_score_percent'] = $totals['total_questions'] > 0
            ? round(100 * $totals['correct'] / $totals['total_questions'], 1)
            : null;

        return $totals;
    }
}
