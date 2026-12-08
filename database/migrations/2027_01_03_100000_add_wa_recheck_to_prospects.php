<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Antrean Sapa: prospek yang bilang "nanti saya pertimbangkan" ditindaklanjuti Agent 1 sekali pada waktu ini (default 3 hari kerja, 10.00). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('prospects', function (Blueprint $table) {
            $table->dateTime('wa_recheck_at')->nullable()->after('wa_replied_at');
        });
    }

    public function down(): void
    {
        Schema::table('prospects', function (Blueprint $table) {
            $table->dropColumn('wa_recheck_at');
        });
    }
};
