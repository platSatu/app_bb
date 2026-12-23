<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Auth\PhoneVerification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use RuntimeException;

/**
 * Halaman verifikasi nomor WhatsApp (OTP) setelah daftar. Daftar manual: dibuka setelah klik link verifikasi email,
 * kode langsung dikirim ke nomor yang diisi saat daftar. Daftar Google: isi nomor dulu, lalu kode dikirim.
 */
class PhoneVerificationController extends Controller
{
    public function __construct(private readonly PhoneVerification $otp)
    {
    }

    public function show(Request $request): View|RedirectResponse
    {
        $user = $request->user();

        if (! $user->needsPhoneVerification()) {
            return redirect()->intended(route('dashboard', absolute: false));
        }

        // Nomor dari form daftar: kirim otomatis sekali (bukan saat refresh/Back, karena masih ada kode yang berlaku).
        if ($user->handphone && ! $this->otp->pending($user) && ! $request->session()->has('errors')) {
            try {
                $this->otp->send($user, $user->handphone, $request->ip());
            } catch (RuntimeException $e) {
                $request->session()->now('error', $e->getMessage());
            }
        }

        return view('auth.verify-phone', [
            'user' => $user,
            'pending' => $this->otp->pending($user),
            'resendIn' => $this->otp->resendIn($user),
            'ttl' => PhoneVerification::TTL,
        ]);
    }

    /** Kirim / kirim ulang kode, juga untuk ganti nomor sebelum terverifikasi. */
    public function send(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->needsPhoneVerification(), 403);

        $phone = User::normalizePhone($request->input('handphone', $user->handphone));

        try {
            $this->otp->send($user, $phone, $request->ip());
        } catch (RuntimeException $e) {
            return back()->withInput()->withErrors(['handphone' => $e->getMessage()]);
        }

        return redirect()->route('phone.verify')->with('success', 'Kode verifikasi sudah dikirim ke WhatsApp +'.$phone.'.');
    }

    public function verify(Request $request): RedirectResponse
    {
        $user = $request->user();

        if (! $user->needsPhoneVerification()) {
            return redirect()->intended(route('dashboard', absolute: false));
        }

        $code = preg_replace('/\D/', '', (string) $request->input('code'));

        try {
            $this->otp->verify($user, $code);
        } catch (RuntimeException $e) {
            return back()->withErrors(['code' => $e->getMessage()]);
        }

        $request->session()->regenerate();

        return redirect()->intended(route('dashboard', absolute: false))->with('success', 'Nomor WhatsApp terverifikasi. Selamat datang di bizbos!');
    }
}
