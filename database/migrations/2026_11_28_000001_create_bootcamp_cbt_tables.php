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
        Schema::create('bootcamp_participants', function (Blueprint $table) {
            $table->id();
            $table->string('phone_normalized', 32)->unique();
            $table->string('phone_raw', 32);
            $table->string('full_name', 255);
            $table->string('pin_hash');
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();
        });

        Schema::create('bootcamp_subjects', function (Blueprint $table) {
            $table->id();
            $table->foreignId('subject_id')->unique()->constrained('subjects')->cascadeOnDelete();
            $table->string('day_of_week', 20)->nullable(); // monday..sunday or null
            $table->string('custom_label', 120)->nullable();
            $table->unsignedInteger('display_order')->default(0);
            $table->string('join_token', 64)->unique();
            $table->timestamps();
        });

        Schema::create('bootcamp_class_joins', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bootcamp_subject_id')->constrained('bootcamp_subjects')->cascadeOnDelete();
            $table->date('join_date'); // Africa/Lagos session date
            $table->string('identity_key', 64); // phone:<normalized> or visitor:<uuid> or ip:<hash>
            $table->foreignId('participant_id')->nullable()->constrained('bootcamp_participants')->nullOnDelete();
            $table->string('visitor_id', 64)->nullable();
            $table->string('phone_normalized', 32)->nullable()->index();
            $table->string('full_name', 255)->nullable();
            $table->unsignedInteger('click_count')->default(1); // 1 = initial join; >=2 means rejoins = click_count - 1
            $table->timestamp('first_joined_at');
            $table->timestamp('last_joined_at');
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->timestamps();

            $table->unique(['bootcamp_subject_id', 'join_date', 'identity_key'], 'bootcamp_joins_unique_identity');
            $table->index(['bootcamp_subject_id', 'join_date'], 'bootcamp_joins_subject_date_idx');
        });

        Schema::create('bootcamp_cbts', function (Blueprint $table) {
            $table->id();
            $table->string('title', 255);
            $table->foreignId('subject_id')->nullable()->constrained('subjects')->nullOnDelete();
            $table->string('subject_track', 64)->nullable()->index(); // optional legacy slug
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

            $table->unique(['bootcamp_cbt_id', 'participant_id']);
            $table->index(['bootcamp_cbt_id', 'score', 'time_taken_seconds']);
        });

        $this->seedDefaultBootcampSubjects();
    }

    public function down(): void
    {
        Schema::dropIfExists('bootcamp_cbt_attempts');
        Schema::dropIfExists('bootcamp_cbt_questions');
        Schema::dropIfExists('bootcamp_cbts');
        Schema::dropIfExists('bootcamp_class_joins');
        Schema::dropIfExists('bootcamp_subjects');
        Schema::dropIfExists('bootcamp_participants');
    }

    private function seedDefaultBootcampSubjects(): void
    {
        if (!Schema::hasTable('subjects') || !Schema::hasTable('course_subject') || !Schema::hasTable('courses')) {
            return;
        }

        $subjects = DB::table('subjects')
            ->where('status', 'active')
            ->get();

        if ($subjects->isEmpty()) {
            return;
        }

        $courseLinks = DB::table('course_subject')
            ->join('courses', 'courses.id', '=', 'course_subject.course_id')
            ->select('course_subject.subject_id', 'courses.title as course_title')
            ->get()
            ->groupBy('subject_id');

        $defaults = [
            [
                'day' => 'monday',
                'label' => 'JAMB Use of English',
                'sub' => ['use of english', 'english'],
                'course' => ['jamb', 'utme'],
            ],
            [
                'day' => 'tuesday',
                'label' => "O'Level English",
                'sub' => ['english'],
                'course' => ['o-level', 'olevel', 'waec', 'neco', 'gce'],
            ],
            [
                'day' => 'wednesday',
                'label' => 'JAMB Mathematics',
                'sub' => ['mathematics', 'maths', 'math'],
                'course' => ['jamb', 'utme'],
            ],
            [
                'day' => 'thursday',
                'label' => "O'Level Mathematics",
                'sub' => ['mathematics', 'maths', 'math'],
                'course' => ['o-level', 'olevel', 'waec', 'neco', 'gce'],
            ],
        ];

        $order = 1;
        foreach ($defaults as $rule) {
            $matchedSubject = $subjects->first(function ($sub) use ($rule, $courseLinks) {
                $name = strtolower((string) $sub->name);
                $courseNames = collect($courseLinks->get($sub->id, []))->pluck('course_title')->implode(' ');
                $courseLower = strtolower($courseNames);
                $combined = "{$name} {$courseLower}";

                $subOk = collect($rule['sub'])->contains(fn ($kw) => str_contains($name, $kw));
                $courseOk = collect($rule['course'])->contains(fn ($kw) => str_contains($combined, $kw));
                return $subOk && $courseOk;
            });

            if ($matchedSubject) {
                DB::table('bootcamp_subjects')->insertOrIgnore([
                    'subject_id' => $matchedSubject->id,
                    'day_of_week' => $rule['day'],
                    'custom_label' => $rule['label'],
                    'display_order' => $order++,
                    'join_token' => Str::random(32),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }
};
