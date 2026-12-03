<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Antrean Sapa: kenalan yang sudah dikunjungi (prioritas) disapa Agent 1 paling dulu, dengan sapaan akrab. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('prospects', function (Blueprint $table) {
            $table->boolean('wa_priority')->default(false)->after('wa_excluded');
        });
    }

    public function down(): void
    {
        Schema::table('prospects', function (Blueprint $table) {
            $table->dropColumn('wa_priority');
        });
    }
};
