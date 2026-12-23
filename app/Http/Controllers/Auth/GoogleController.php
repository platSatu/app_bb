<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Auth\GoogleAccount;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Laravel\Socialite\Facades\Socialite;
use Throwable;

/**
 * Masuk / daftar dengan Google. State OAuth disimpan di sesi (bukan stateless)
 * supaya callback palsu ditolak dan korban tidak bisa dilogin-kan ke akun penyerang.
 */
class GoogleController extends Controller
{
    public function __construct(private readonly GoogleAccount $accounts)
    {
    }

    public function redirect(): RedirectResponse
    {
        abort_unless(config('services.google.client_id'), 404);

        return Socialite::driver('google')->redirect();
    }

    public function callback(Request $request): RedirectResponse
    {
        abort_unless(config('services.google.client_id'), 404);

        try {
            $google = Socialite::driver('google')->user();
        } catch (Throwable $e) {
            report($e);

            return $this->fail('Masuk dengan Google gagal atau dibatalkan. Silakan coba lagi.');
        }

        $email = Str::lower((string) $google->getEmail());
        if ($email === '' || ! ($google->user['email_verified'] ?? $google->user['verified_email'] ?? false)) {
            return $this->fail('Email akun Google Anda belum terverifikasi oleh Google.');
        }

        [$user, $isNew] = $this->accounts->resolve((string) $google->getId(), $email, $google->getName(), $request->session()->pull('referral_code'));

        if (! $user) {
            return $this->fail(GoogleAccount::LINKED_ELSEWHERE);
        }

        if (! $user->isActive()) {
            return $this->fail(User::INACTIVE_MESSAGE);
        }

        Auth::login($user);
        $request->session()->regenerate();
        if ($isNew) {
            // Dikirim ke Meta Pixel sekali di halaman berikutnya (layouts.partials.meta-pixel).
            $request->session()->put('meta_pixel_event', 'CompleteRegistration');
        }

        // Pendaftar baru: isi & verifikasi nomor WhatsApp lewat OTP dulu sebelum masuk dashboard.
        if ($user->needsPhoneVerification()) {
            return redirect()->route('phone.verify');
        }

        if (! $user->handphone) {
            return redirect()->route('profile.edit')->with('warning', $isNew
                ? 'Akun Anda sudah dibuat. Lengkapi nomor WhatsApp dulu ya supaya notifikasi penting bisa kami kirim.'
                : 'Lengkapi nomor WhatsApp Anda dulu ya supaya notifikasi penting bisa kami kirim.');
        }

        return redirect()->intended(route('dashboard', absolute: false));
    }

    private function fail(string $message): RedirectResponse
    {
        return redirect()->route('login')->withErrors(['email' => $message]);
    }
}
