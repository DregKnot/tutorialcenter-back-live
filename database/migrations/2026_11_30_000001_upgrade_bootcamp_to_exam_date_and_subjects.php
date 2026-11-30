<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bootcamp_subjects', function (Blueprint $table) {
            $table->id();
            $table->foreignId('subject_id')->unique()->constrained('subjects')->cascadeOnDelete();
            $table->string('day_of_week', 20)->nullable(); // e.g. monday..sunday or null for flexible
            $table->string('custom_label', 120)->nullable();
            $table->unsignedInteger('display_order')->default(0);
            $table->timestamps();
        });

        Schema::table('bootcamp_cbts', function (Blueprint $table) {
            $table->dropIndex(['subject_track', 'week_start_date']);
            $table->dropIndex(['week_start_date']);
        });

        Schema::table('bootcamp_cbts', function (Blueprint $table) {
            $table->renameColumn('week_start_date', 'exam_date');
        });

        Schema::table('bootcamp_cbts', function (Blueprint $table) {
            $table->foreignId('subject_id')
                ->nullable()
                ->after('title')
                ->constrained('subjects')
                ->nullOnDelete();
            $table->string('subject_track', 64)->nullable()->change();
            $table->index('exam_date');
            $table->index(['subject_id', 'exam_date']);
        });

        // Best-effort backfill of Bootcamp subjects & existing CBTs if matching subjects exist
        $this->backfillDefaultSubjects();
    }

    public function down(): void
    {
        Schema::table('bootcamp_cbts', function (Blueprint $table) {
            $table->dropIndex(['subject_id', 'exam_date']);
            $table->dropIndex(['exam_date']);
            $table->dropConstrainedForeignId('subject_id');
        });

        Schema::table('bootcamp_cbts', function (Blueprint $table) {
            $table->renameColumn('exam_date', 'week_start_date');
        });

        Schema::table('bootcamp_cbts', function (Blueprint $table) {
            $table->index('week_start_date');
            $table->index(['subject_track', 'week_start_date']);
        });

        Schema::dropIfExists('bootcamp_subjects');
    }

    private function backfillDefaultSubjects(): void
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

        $trackRules = [
            'jamb_english' => [
                'day' => 'monday',
                'label' => 'JAMB Use of English',
                'sub' => ['use of english', 'english'],
                'course' => ['jamb', 'utme'],
            ],
            'olevel_english' => [
                'day' => 'tuesday',
                'label' => "O'Level English",
                'sub' => ['english'],
                'course' => ['o-level', 'olevel', 'waec', 'neco', 'gce'],
            ],
            'jamb_maths' => [
                'day' => 'wednesday',
                'label' => 'JAMB Mathematics',
                'sub' => ['mathematics', 'maths', 'math'],
                'course' => ['jamb', 'utme'],
            ],
            'olevel_maths' => [
                'day' => 'thursday',
                'label' => "O'Level Mathematics",
                'sub' => ['mathematics', 'maths', 'math'],
                'course' => ['o-level', 'olevel', 'waec', 'neco', 'gce'],
            ],
        ];

        $order = 1;
        foreach ($trackRules as $trackKey => $rule) {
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
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                DB::table('bootcamp_cbts')
                    ->where('subject_track', $trackKey)
                    ->whereNull('subject_id')
                    ->update(['subject_id' => $matchedSubject->id]);
            }
        }
    }
};
