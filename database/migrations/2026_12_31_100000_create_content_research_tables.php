<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Agent 2 · Riset Mingguan (Tools › Konten Harian › Riset): laporan riset dari data bizbos sendiri + pencarian web Claude,
 * dengan sumber yang diverifikasi. Ide terpilih dikirim ke rencana Konten Harian (alur persetujuan tetap sama).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('content_research_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->boolean('weekly_enabled')->default(false);
            $table->unsignedTinyInteger('weekday')->default(1); // 1 = Senin ... 7 = Minggu
            $table->string('run_at', 5)->default('07:00');
            $table->text('focus')->nullable();               // fokus riset dari admin
            $table->unsignedTinyInteger('max_searches')->default(8);
            $table->foreignUuid('ai_provider_id')->nullable()->constrained('ai_providers')->nullOnDelete();
            $table->string('ai_model', 100)->nullable();
            $table->foreignUuid('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('content_research_reports', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('status', 10)->default('running'); // running | ready | failed
            $table->string('trigger', 10)->default('manual'); // manual | weekly
            $table->text('summary')->nullable();
            $table->json('findings')->nullable(); // [{title, body, kind, sources: [url]}]
            $table->json('ideas')->nullable();    // [{title, angle, format, reason, findings: [i]}]
            $table->json('sources')->nullable();  // sumber terverifikasi: [{url, title, page_age}]
            $table->json('internal')->nullable(); // ringkasan data bizbos yang dipakai (jumlah, bukan isi pesan)
            $table->unsignedSmallInteger('searches')->default(0);
            $table->string('model', 100)->nullable();
            $table->string('error', 500)->nullable();
            $table->json('used_ideas')->nullable(); // indeks ide yang sudah dijadikan rencana
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('content_research_reports');
        Schema::dropIfExists('content_research_settings');
    }
};
