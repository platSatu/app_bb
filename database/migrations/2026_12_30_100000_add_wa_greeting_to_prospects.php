<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sapa Prospek lewat WhatsApp Bizbos Official (Tools › Inbox › Antrean Sapa).
 *  - prospects.wa_*: status sapaan WhatsApp per prospek (terpisah dari status email outreach_*);
 *  - social_inbox_settings.greet_*: sakelar, kuota harian, jam & hari kerja, sapaan ulang.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('prospects', function (Blueprint $table) {
            // queued | greeted | followed | replied | interested | customer | rejected | invalid | skipped
            $table->string('wa_status', 20)->nullable()->after('email_blast_id')->index();
            $table->string('wa_number', 20)->nullable()->after('wa_status')->index(); // 62..., nomor yang disapa
            $table->boolean('wa_excluded')->default(false)->after('wa_number');        // "Jangan disapa"
            $table->string('wa_note', 255)->nullable()->after('wa_excluded');
            $table->dateTime('wa_queued_at')->nullable()->after('wa_note');
            $table->dateTime('wa_greeted_at')->nullable()->after('wa_queued_at');
            $table->dateTime('wa_followed_at')->nullable()->after('wa_greeted_at');
            $table->dateTime('wa_replied_at')->nullable()->after('wa_followed_at');
            $table->foreignUuid('wa_chat_id')->nullable()->after('wa_replied_at')->constrained('wa_chats')->nullOnDelete();
        });

        Schema::table('social_inbox_settings', function (Blueprint $table) {
            $table->boolean('greet_enabled')->default(false)->after('wa_enabled');
            $table->unsignedSmallInteger('greet_daily')->default(15)->after('greet_enabled');
            $table->string('greet_start', 5)->default('09:00')->after('greet_daily');
            $table->string('greet_end', 5)->default('15:00')->after('greet_start');
            $table->json('greet_days')->nullable()->after('greet_end'); // 1 = Senin ... 7 = Minggu
            $table->unsignedTinyInteger('greet_followup_days')->default(3)->after('greet_days'); // 0 = tanpa sapaan ulang
            $table->dateTime('greet_next_at')->nullable()->after('greet_followup_days');
        });
    }

    public function down(): void
    {
        Schema::table('social_inbox_settings', function (Blueprint $table) {
            $table->dropColumn(['greet_enabled', 'greet_daily', 'greet_start', 'greet_end', 'greet_days', 'greet_followup_days', 'greet_next_at']);
        });

        Schema::table('prospects', function (Blueprint $table) {
            $table->dropConstrainedForeignId('wa_chat_id');
            $table->dropIndex(['wa_status']);
            $table->dropIndex(['wa_number']);
            $table->dropColumn(['wa_status', 'wa_number', 'wa_excluded', 'wa_note', 'wa_queued_at', 'wa_greeted_at', 'wa_followed_at', 'wa_replied_at']);
        });
    }
};
