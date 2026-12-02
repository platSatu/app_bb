<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Agent Prospek: akun Instagram calon pelanggan (dari website + Business Discovery) untuk daftar follow harian yang
 * dikerjakan manual, dan pilihan kirim email pembuka tanpa persetujuan satu per satu (default MATI).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('prospects', function (Blueprint $table) {
            $table->string('instagram', 60)->nullable()->after('website')->index();       // handle tanpa "@"
            $table->unsignedInteger('instagram_followers')->nullable()->after('instagram');
            $table->dateTime('instagram_followed_at')->nullable()->after('instagram_followers');
        });

        Schema::table('prospect_agent_settings', function (Blueprint $table) {
            $table->boolean('auto_approve_agent')->default(false)->after('auto_approve_import');
        });
    }

    public function down(): void
    {
        Schema::table('prospect_agent_settings', function (Blueprint $table) {
            $table->dropColumn('auto_approve_agent');
        });

        Schema::table('prospects', function (Blueprint $table) {
            $table->dropIndex(['instagram']);
            $table->dropColumn(['instagram', 'instagram_followers', 'instagram_followed_at']);
        });
    }
};
