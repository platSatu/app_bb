<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Agent Bizbos di WhatsApp (nomor branch milik superadmin):
 *  - social_inbox_settings.wa_enabled: sakelar agent di WhatsApp (bawaan mati);
 *  - ai_unanswered.wa_chat_id: pertanyaan belum terjawab yang datang dari WhatsApp.
 * Tidak mengubah tabel wa_* lain.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('social_inbox_settings', function (Blueprint $table) {
            $table->boolean('wa_enabled')->default(false)->after('comment_prices');
        });

        Schema::table('ai_unanswered', function (Blueprint $table) {
            $table->foreignUuid('wa_chat_id')->nullable()->after('social_thread_id')->constrained('wa_chats')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('ai_unanswered', function (Blueprint $table) {
            $table->dropConstrainedForeignId('wa_chat_id');
        });

        Schema::table('social_inbox_settings', function (Blueprint $table) {
            $table->dropColumn('wa_enabled');
        });
    }
};
