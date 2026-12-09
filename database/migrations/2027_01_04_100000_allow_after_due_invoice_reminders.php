<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pengingat invoice setelah jatuh tempo: hari pengingat kategori boleh negatif (-3 = 3 hari sesudah jatuh tempo),
 * jadi kolom penanda di log pengingat dibuat bertanda (signed). Data lama (0 ke atas) tidak berubah.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoice_reminder_logs', function (Blueprint $table) {
            $table->smallInteger('days_before')->change();
        });
    }

    public function down(): void
    {
        Schema::table('invoice_reminder_logs', function (Blueprint $table) {
            $table->unsignedSmallInteger('days_before')->change();
        });
    }
};
