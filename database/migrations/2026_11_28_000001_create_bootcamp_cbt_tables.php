<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('bootcamp_participants')) {
            Schema::create('bootcamp_participants', function (Blueprint $table) {
                $table->id();
                $table->string('phone_normalized', 32)->unique();
                $table->string('phone_raw', 32);
                $table->string('full_name', 255);
                $table->string('pin_hash');
                $table->timestamp('last_seen_at')->nullable();
                $table->timestamps();
            });
        }

        // Thin bookmark linking Bootcamp directly to existing Master Class schedules (no duplicate data)
        if (!Schema::hasTable('bootcamp_schedules')) {
            Schema::create('bootcamp_schedules', function (Blueprint $table) {
                $table->id();
                $table->foreignId('class_schedule_id')->unique()->constrained('class_schedules')->cascadeOnDelete();
                $table->unsignedInteger('display_order')->default(0);
                $table->string('join_token', 64)->unique();
                $table->timestamps();
            });
        }

        // Tracks first-time joins vs rejoins per mirrored schedule and session date
        if (!Schema::hasTable('bootcamp_class_joins')) {
            Schema::create('bootcamp_class_joins', function (Blueprint $table) {
                $table->id();
                $table->foreignId('bootcamp_schedule_id')->constrained('bootcamp_schedules')->cascadeOnDelete();
                $table->date('join_date'); // Africa/Lagos session date
                $table->string('identity_key', 64); // phone:<normalized>, visitor:<uuid>, or ip:<hash>
                $table->foreignId('participant_id')->nullable()->constrained('bootcamp_participants')->nullOnDelete();
                $table->string('visitor_id', 64)->nullable();
                $table->string('phone_normalized', 32)->nullable()->index();
                $table->string('full_name', 255)->nullable();
                $table->unsignedInteger('click_count')->default(1); // 1 = initial join; >=2 => rejoins = click_count - 1
                $table->timestamp('first_joined_at')->nullable();
                $table->timestamp('last_joined_at')->nullable();
                $table->string('ip_address', 45)->nullable();
                $table->string('user_agent', 255)->nullable();
                $table->timestamps();

                $table->unique(['bootcamp_schedule_id', 'join_date', 'identity_key'], 'bootcamp_joins_unique_identity');
                $table->index(['bootcamp_schedule_id', 'join_date'], 'bootcamp_joins_sched_date_idx');
            });
        }

        if (!Schema::hasTable('bootcamp_cbts')) {
            Schema::create('bootcamp_cbts', function (Blueprint $table) {
                $table->id();
                $table->string('title', 255);
                $table->foreignId('subject_id')->nullable()->constrained('subjects')->nullOnDelete();
                $table->string('subject_track', 64)->nullable()->index();
                $table->date('exam_date')->index(); // Exact exam day (Africa/Lagos)
                $table->string('access_token', 64)->unique();
                $table->unsignedInteger('duration_minutes')->default(20);
                $table->timestamp('starts_at')->nullable();
                $table->timestamp('expires_at')->nullable();
                $table->boolean('is_active')->default(true)->index();
                $table->unsignedBigInteger('created_by_staff_id')->nullable();
                $table->timestamps();

                $table->index(['subject_id', 'exam_date']);
                $table->index(['subject_track', 'exam_date']);
            });
        }

        if (!Schema::hasTable('bootcamp_cbt_questions')) {
            Schema::create('bootcamp_cbt_questions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('bootcamp_cbt_id')->constrained('bootcamp_cbts')->cascadeOnDelete();
                $table->text('passage_text')->nullable();
                $table->text('question_text');
                $table->string('image_url', 500)->nullable();
                $table->json('options'); // [{ key: "A", text: "..." }, ...]
                $table->string('correct_option', 10);
                $table->text('explanation')->nullable();
                $table->unsignedInteger('order_index')->default(0);
                $table->timestamps();

                $table->index(['bootcamp_cbt_id', 'order_index']);
            });
        }

        if (!Schema::hasTable('bootcamp_cbt_attempts')) {
            Schema::create('bootcamp_cbt_attempts', function (Blueprint $table) {
                $table->id();
                $table->foreignId('bootcamp_cbt_id')->constrained('bootcamp_cbts')->cascadeOnDelete();
                $table->foreignId('participant_id')->constrained('bootcamp_participants')->cascadeOnDelete();
                $table->json('answers')->nullable();
                $table->unsignedInteger('score')->default(0);
                $table->unsignedInteger('total_questions')->default(0);
                $table->unsignedInteger('time_taken_seconds')->default(0);
                $table->timestamp('started_at')->nullable();
                $table->timestamp('submitted_at')->nullable()->index();
                $table->timestamps();

                $table->unique(['bootcamp_cbt_id', 'participant_id'], 'bootcamp_attempts_unique_pair');
                $table->index(['bootcamp_cbt_id', 'score', 'time_taken_seconds'], 'bootcamp_attempts_rank_idx');
            });
        } elseif (!Schema::hasIndex('bootcamp_cbt_attempts', 'bootcamp_attempts_rank_idx')) {
            Schema::table('bootcamp_cbt_attempts', function (Blueprint $table) {
                $table->index(['bootcamp_cbt_id', 'score', 'time_taken_seconds'], 'bootcamp_attempts_rank_idx');
            });
        }

        $this->seedInitialGroupSchedules();
    }

    public function down(): void
    {
        Schema::dropIfExists('bootcamp_cbt_attempts');
        Schema::dropIfExists('bootcamp_cbt_questions');
        Schema::dropIfExists('bootcamp_cbts');
        Schema::dropIfExists('bootcamp_class_joins');
        Schema::dropIfExists('bootcamp_schedules');
        Schema::dropIfExists('bootcamp_participants');
    }

    private function seedInitialGroupSchedules(): void
    {
        if (!Schema::hasTable('class_schedules') || !Schema::hasTable('classes') || !Schema::hasTable('subjects')) {
            return;
        }

        $query = DB::table('class_schedules')
            ->join('classes', 'classes.id', '=', 'class_schedules.class_id')
            ->join('subjects', 'subjects.id', '=', 'classes.subject_id')
            ->whereNull('class_schedules.deleted_at')
            ->whereNull('classes.deleted_at')
            ->where('classes.status', 'active');

        if (Schema::hasColumn('classes', 'is_private')) {
            $query->where(function ($q) {
                $q->whereNull('classes.is_private')->orWhere('classes.is_private', false);
            });
        }
        if (Schema::hasColumn('classes', 'private_student_id')) {
            $query->whereNull('classes.private_student_id');
        }

        $candidates = $query
            ->select(
                'class_schedules.id as schedule_id',
                'classes.subject_id as subject_id',
                'classes.title as class_title',
                'subjects.name as subject_name'
            )
            ->orderBy('class_schedules.id')
            ->get();

        if ($candidates->isEmpty()) {
            return;
        }

        $courseLinks = collect();
        if (Schema::hasTable('course_subject') && Schema::hasTable('courses')) {
            $courseLinks = DB::table('course_subject')
                ->join('courses', 'courses.id', '=', 'course_subject.course_id')
                ->select('course_subject.subject_id', 'courses.title as course_title')
                ->get()
                ->groupBy('subject_id');
        }

        // Strict target filter: pick at most 1 schedule each for JAMB English, O'Level English,
        // JAMB Mathematics, and O'Level Mathematics (explicitly excluding Further Maths, Literature, & GCE-only).
        $pickedIds = [];
        $trackDefs = [
            ['type' => 'english', 'track' => 'jamb'],
            ['type' => 'english', 'track' => 'olevel'],
            ['type' => 'math', 'track' => 'jamb'],
            ['type' => 'math', 'track' => 'olevel'],
        ];

        foreach ($trackDefs as $target) {
            $match = $candidates->first(function ($row) use ($target, $courseLinks, $pickedIds) {
                if (in_array($row->schedule_id, $pickedIds, true)) {
                    return false;
                }

                $sub = strtolower(trim((string) $row->subject_name));
                $title = strtolower(trim((string) $row->class_title));
                $courses = strtolower(
                    collect($courseLinks->get($row->subject_id, []))->pluck('course_title')->implode(' ')
                );
                $scopeText = "{$title} {$courses}";

                if ($target['type'] === 'english') {
                    $subMatch = str_contains($sub, 'english') && !str_contains($sub, 'literature');
                } else {
                    $hasMath = str_contains($sub, 'math') || preg_match('/\bmaths?\b/', $sub);
                    $isExcludedMath = str_contains($sub, 'further')
                        || str_contains($sub, 'furher')
                        || str_contains($sub, 'additional');
                    $subMatch = $hasMath && !$isExcludedMath;
                }

                if (!$subMatch) {
                    return false;
                }

                if ($target['track'] === 'jamb') {
                    return str_contains($scopeText, 'jamb') || str_contains($scopeText, 'utme');
                }

                // O'Level excludes GCE-only classes whose title lacks o-level / waec / neco
                if (str_contains($title, 'gce') && !str_contains($title, 'o-level') && !str_contains($title, 'olevel') && !str_contains($title, 'waec')) {
                    return false;
                }

                return str_contains($scopeText, 'o-level')
                    || str_contains($scopeText, 'olevel')
                    || str_contains($scopeText, 'waec')
                    || str_contains($scopeText, 'neco');
            });

            if ($match) {
                $pickedIds[] = $match->schedule_id;
            }
        }

        $order = 1;
        foreach ($pickedIds as $scheduleId) {
            DB::table('bootcamp_schedules')->insertOrIgnore([
                'class_schedule_id' => $scheduleId,
                'display_order' => $order++,
                'join_token' => Str::random(32),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }
};
