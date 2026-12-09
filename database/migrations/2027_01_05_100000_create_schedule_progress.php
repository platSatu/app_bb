<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Progres murid (opsional per Bidang).
 *  - schedule_subjects.progress: pengaturan bebas dari admin (aktif, aspek, cara menilai, tampil di portal orang tua).
 *  - schedule_progress: nilai bulanan dari pengajar, satu baris per murid per Bidang per bulan.
 *    scores = {kunci aspek: nilai}; kunci aspek tetap walau namanya diganti, jadi riwayat tidak rusak.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('schedule_subjects', function (Blueprint $table) {
            $table->json('progress')->nullable()->after('description');
        });

        Schema::create('schedule_progress', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('branch_id')->constrained('user_branches')->cascadeOnDelete();
            $table->foreignUuid('student_id')->constrained('schedule_students')->cascadeOnDelete();
            $table->foreignUuid('subject_id')->constrained('schedule_subjects')->cascadeOnDelete();
            $table->foreignUuid('teacher_id')->nullable()->constrained('schedule_teachers')->nullOnDelete();
            // Tanggal 1 bulan yang dinilai.
            $table->date('period');
            $table->json('scores');
            $table->string('summary', 255)->nullable();
            $table->foreignUuid('filled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['student_id', 'subject_id', 'period']);
            $table->index(['subject_id', 'period']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('schedule_progress');

        Schema::table('schedule_subjects', function (Blueprint $table) {
            $table->dropColumn('progress');
        });
    }
};
