<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Agent Prospek: pemilik tempat les (nama & akun Instagram) dari website, halaman "Tentang Kami" dan bio Instagram
 * usaha. owner_checked_at = sudah pernah dicari (tiap prospek dicari sekali), owner_source = website|instagram|manual.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('prospects', function (Blueprint $table) {
            $table->string('owner_name', 100)->nullable()->after('instagram_followed_at');
            $table->string('owner_instagram', 60)->nullable()->after('owner_name');
            $table->string('owner_source', 20)->nullable()->after('owner_instagram');
            $table->dateTime('owner_checked_at')->nullable()->after('owner_source')->index();
        });
    }

    public function down(): void
    {
        Schema::table('prospects', function (Blueprint $table) {
            $table->dropIndex(['owner_checked_at']);
            $table->dropColumn(['owner_name', 'owner_instagram', 'owner_source', 'owner_checked_at']);
        });
    }
};
