<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Nomor WhatsApp terverifikasi lewat kode OTP (App\Services\Auth\PhoneVerification).
 * Wajib hanya untuk pendaftaran mandiri (form daftar & Google) mulai sekarang; akun yang sudah ada dianggap
 * terverifikasi supaya pelanggan aktif tidak terganggu. Kosong = harus verifikasi dulu (RequireVerifiedPhone).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('phone_verified_at')->nullable()->after('email_verified_at');
        });

        DB::table('users')->whereNull('phone_verified_at')->update(['phone_verified_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('phone_verified_at'));
    }
};
