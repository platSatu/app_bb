<?php

namespace App\Services\Auth;

use App\Models\User;
use App\Models\WebTermCondition;
use App\Services\Referral\ReferralService;
use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/**
 * Daftar akun baru dengan email & password. Dipakai form daftar web (Auth\RegisteredUserController)
 * dan aplikasi Android (Api\App\RegisterController), jadi aturan & isi akunnya selalu sama.
 */
class Registration
{
    public function __construct(private readonly ReferralService $referrals)
    {
    }

    /** Aturan validasi; nomor WhatsApp dirapikan dulu dengan User::normalizePhone sebelum divalidasi. */
    public static function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', Rule::unique(User::class)],
            'handphone' => ['required', 'regex:/^62[1-9][0-9]{8,12}$/', Rule::unique(User::class)],
            'password' => ['required', 'confirmed', Password::defaults()],
            'terms' => ['accepted'],
        ];
    }

    public static function messages(): array
    {
        return [
            'terms.accepted' => 'Centang persetujuan Syarat & Ketentuan dan Kebijakan Privasi untuk melanjutkan.',
            'handphone.regex' => 'Nomor WhatsApp belum benar. Isi 9–13 digit tanpa awalan 0, contoh: 81234567890.',
            'handphone.unique' => 'Nomor WhatsApp ini sudah terdaftar. Silakan masuk atau pakai nomor lain.',
        ];
    }

    /** Buat akun dari data yang sudah divalidasi, catat S&K yang disetujui & kode referral, lalu kirim email verifikasi (nomor WhatsApp diverifikasi setelahnya lewat OTP). */
    public function create(array $data, ?string $referralCode): User
    {
        $user = DB::transaction(function () use ($data, $referralCode) {
            $user = new User([
                'name' => $data['name'],
                'email' => $data['email'],
                'handphone' => $data['handphone'],
                'password' => Hash::make($data['password']),
            ]);
            // Nomor WhatsApp wajib dibuktikan lewat OTP setelah email terverifikasi (RequireVerifiedPhone).
            $user->mustVerifyPhone = true;
            $user->save();
            $user->forceFill(['terms_accepted_at' => now(), 'terms_id' => WebTermCondition::current()?->getKey()])->save();

            $this->referrals->recordSignup($user, $referralCode);

            return $user;
        });

        event(new Registered($user));

        return $user;
    }
}
