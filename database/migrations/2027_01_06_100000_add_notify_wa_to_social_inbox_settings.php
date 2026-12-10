<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Nomor WhatsApp pemilik bizbos untuk kabar: prospek tertarik, error aplikasi, laporan per jam (dikirim dari nomor Official). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('social_inbox_settings', function (Blueprint $table) {
            $table->string('notify_wa', 20)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('social_inbox_settings', function (Blueprint $table) {
            $table->dropColumn('notify_wa');
        });
    }
};
