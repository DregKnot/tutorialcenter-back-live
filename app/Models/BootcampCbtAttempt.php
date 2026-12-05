<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BootcampCbtAttempt extends Model
{
    protected $table = 'bootcamp_cbt_attempts';

    protected $fillable = [
        'bootcamp_cbt_id',
        'participant_id',
        'answers',
        'score',
        'total_questions',
        'time_taken_seconds',
        'started_at',
        'submitted_at',
    ];

    protected $casts = [
        'answers' => 'array',
        'score' => 'integer',
        'total_questions' => 'integer',
        'time_taken_seconds' => 'integer',
        'started_at' => 'datetime',
        'submitted_at' => 'datetime',
    ];

    /**
     * Derive counts from the graded submission, not the editable question bank.
     * Older attempts without a recorded answer map cannot distinguish wrong from skipped.
     */
    public function answerBreakdown(): ?array
    {
        if ($this->submitted_at === null || !is_array($this->answers)) {
            return null;
        }

        $answered = count(array_filter(
            $this->answers,
            static fn ($choice) => is_string($choice) && trim($choice) !== ''
        ));

        $correct = $this->score;
        $total = $this->total_questions;

        if ($correct === null || $total === null || $correct < 0 || $answered < $correct || $answered > $total) {
            return null;
        }

        return [
            'correct' => $correct,
            'wrong' => $answered - $correct,
            'skipped' => $total - $answered,
        ];
    }

    public function cbt()
    {
        return $this->belongsTo(BootcampCbt::class, 'bootcamp_cbt_id');
    }

    public function participant()
    {
        return $this->belongsTo(BootcampParticipant::class, 'participant_id');
    }
}
