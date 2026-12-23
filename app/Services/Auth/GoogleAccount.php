<?php

namespace App\Services\Auth;

use App\Models\User;
use App\Models\WebTermCondition;
use App\Services\Referral\ReferralService;
use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Akun untuk login Google (email sudah diverifikasi Google). Dipakai login Google web (Auth\GoogleController)
 * dan aplikasi Android (Api\App\GoogleController), jadi aturan menautkan & membuat akun selalu sama.
 */
class GoogleAccount
{
    public const LINKED_ELSEWHERE = 'Email ini sudah terhubung dengan akun Google lain. Silakan masuk dengan email dan password.';

    public function __construct(private readonly ReferralService $referrals)
    {
    }

    /**
     * Akun milik id Google ini, atau akun dengan email yang sama (lalu ditautkan), atau akun baru.
     * Null kalau email itu sudah tertaut ke akun Google lain.
     *
     * @return array{0: ?User, 1: bool} [akun, baru dibuat?]
     */
    public function resolve(string $googleId, string $email, ?string $name, ?string $referralCode): array
    {
        $email = Str::lower($email);
        $isNew = false;

        $user = DB::transaction(function () use ($googleId, $email, $name, $referralCode, &$isNew) {
            $user = User::where('google_id', $googleId)->lockForUpdate()->first()
                ?? User::where('email', $email)->lockForUpdate()->first();

            if (! $user) {
                $isNew = true;
                $user = new User([
                    'name' => Str::limit($name ?: Str::before($email, '@'), 255, ''),
                    'email' => $email,
                    'password' => Str::random(40),
                ]);
                // Email dijamin Google; nomor WhatsApp tetap wajib dibuktikan lewat OTP (RequireVerifiedPhone).
                $user->mustVerifyPhone = true;
                $user->save();
                // Daftar lewat Google = menyetujui S&K (tertulis di bawah tombol Google).
                $user->forceFill(['google_id' => $googleId, 'status' => User::STATUS_ACTIVE, 'email_verified_at' => now(), 'terms_accepted_at' => now(), 'terms_id' => WebTermCondition::current()?->getKey()])->save();
                $this->referrals->recordSignup($user, $referralCode);

                return $user;
            }

            // Email sama tapi sudah tertaut ke akun Google lain: jangan ditimpa.
            if ($user->google_id && $user->google_id !== $googleId) {
                return null;
            }

            $fill = ['google_id' => $googleId];
            // Belum pernah verifikasi email: Google membuktikan pemiliknya. Akun ini bisa saja dibuat orang lain yang
            // mendaftar duluan memakai email korban, jadi semua jejaknya dilepas: password diganti, nomor WhatsApp-nya
            // dikosongkan (pemilik asli memverifikasi nomornya sendiri lewat OTP), dan semua sesi web & token aplikasi
            // diputus. Akun yang emailnya sudah terverifikasi (termasuk superadmin) tidak tersentuh.
            $claimed = ! $user->email_verified_at;
            if ($claimed) {
                $fill += ['email_verified_at' => now(), 'password' => Str::random(40), 'handphone' => null, 'phone_verified_at' => null];
            }
            $user->forceFill($fill)->save();

            if ($claimed) {
                $user->logoutEverywhere();
            }

            return $user;
        });

        if ($user && $isNew) {
            event(new Registered($user));
        }

        return [$user, $isNew];
    }
}
