<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Agent 2 · SEO & Kompetitor (Tools › Konten Harian › SEO & Kompetitor).
 *  - marketing_studies: riset kata kunci SEO (2b) & banding kompetitor (2c), sumber web diverifikasi;
 *  - marketing_article_drafts: draf artikel blog dari kata kunci, ditinjau admin lalu disalin ke Website › Artikel (nonaktif).
 * Tabel baru saja; tidak mengubah tabel yang sudah ada.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('marketing_studies', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('type', 12);                        // seo | competitor
            $table->string('status', 10)->default('running');  // running | ready | failed
            $table->text('input')->nullable();                 // fokus / nama kompetitor dari admin
            $table->text('summary')->nullable();
            $table->json('items')->nullable();                 // kata kunci atau kompetitor (lihat StudyAgent::clean*)
            $table->json('extra')->nullable();                 // kompetitor: posisi bizbos & saran jawaban CS
            $table->json('sources')->nullable();               // [{url, title, page_age}] yang benar-benar dibuka
            $table->unsignedSmallInteger('searches')->default(0);
            $table->string('model', 100)->nullable();
            $table->string('error', 500)->nullable();
            $table->foreignUuid('knowledge_note_id')->nullable()->constrained('ai_knowledge_notes')->nullOnDelete();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['type', 'status', 'created_at']);
        });

        Schema::create('marketing_article_drafts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('study_id')->nullable()->constrained('marketing_studies')->nullOnDelete();
            $table->string('keyword', 150);
            $table->string('status', 10)->default('writing');  // writing | ready | failed | exported
            $table->string('title')->nullable();
            $table->string('meta_description', 300)->nullable();
            $table->string('meta_keywords', 300)->nullable();
            $table->longText('body')->nullable();              // HTML yang sudah dibersihkan
            $table->json('sources')->nullable();
            $table->unsignedSmallInteger('searches')->default(0);
            $table->string('model', 100)->nullable();
            $table->string('error', 500)->nullable();
            $table->foreignUuid('web_article_id')->nullable()->constrained('web_articles')->nullOnDelete();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('marketing_article_drafts');
        Schema::dropIfExists('marketing_studies');
    }
};
