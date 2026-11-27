<?php

declare(strict_types=1);

use App\Enums\AttendanceStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('attendances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('scheduled_course_id')->constrained('scheduled_courses');
            $table->foreignId('student_id')->index()->constrained('students');
            $table->date('date');
            $table->pgEnum('status', 'enum_attendance_status', array_column(AttendanceStatus::cases(), 'value'))->default('presente');
            $table->timestamp('registered_at')->nullable();
            $table->foreignId('registered_by')->nullable()->index()->constrained('users');
            $table->text('notes')->nullable();
            $table->foreignId('origin_scheduled_course_id')->nullable()->index()->constrained('scheduled_courses');
            $table->timestamps();
            $table->softDeletes();
        });

        DB::statement('CREATE UNIQUE INDEX uq_daily_attendance ON attendances (scheduled_course_id, student_id, date) WHERE deleted_at IS NULL');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('attendances');
    }
};
