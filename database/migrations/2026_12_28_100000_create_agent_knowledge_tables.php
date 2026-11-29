<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Otak Agent Bizbos (Tools › Inbox › Agent Bizbos):
 *  - ai_knowledge_notes: catatan pengetahuan yang ditulis admin (paket, FAQ & fitur dibaca langsung dari tabelnya);
 *  - ai_unanswered: pertanyaan yang diserahkan AI ke admin karena infonya belum ada, untuk dijadikan pengetahuan;
 *  - social_inbox_settings: penyedia & model AI khusus agent (tidak mengubah penyedia aktif di Settings › AI).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_knowledge_notes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('title', 150);
            $table->text('content');
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->string('source', 10)->default('manual'); // manual | suggested (dari pertanyaan belum terjawab)
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['is_active', 'sort_order']);
        });

        Schema::create('ai_unanswered', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('social_thread_id')->nullable()->constrained('social_threads')->nullOnDelete();
            $table->string('channel', 20);
            $table->text('question');
            $table->string('status', 10)->default('open'); // open | resolved | ignored
            $table->foreignUuid('ai_knowledge_note_id')->nullable()->constrained('ai_knowledge_notes')->nullOnDelete();
            $table->foreignUuid('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
        });

        Schema::table('social_inbox_settings', function (Blueprint $table) {
            $table->string('persona_name', 60)->default('Bizbos')->after('ai_mode');
            $table->foreignUuid('ai_provider_id')->nullable()->after('persona_name')->constrained('ai_providers')->nullOnDelete();
            $table->string('ai_model', 100)->nullable()->after('ai_provider_id');
            $table->boolean('comment_prices')->default(false)->after('ai_model');
        });
    }

    public function down(): void
    {
        Schema::table('social_inbox_settings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('ai_provider_id');
            $table->dropColumn(['persona_name', 'ai_model', 'comment_prices']);
        });

        Schema::dropIfExists('ai_unanswered');
        Schema::dropIfExists('ai_knowledge_notes');
    }
};
