<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Rules\Turnstile;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class PasswordResetLinkController extends Controller
{
    /**
     * Display the password reset link request view.
     */
    public function create(): View
    {
        return view('auth.forgot-password');
    }

    /**
     * Link reset hanya dikirim (ke email) kalau email DAN nomor WhatsApp milik akun yang sama, jadi orang yang hanya
     * tahu email korban tidak bisa membanjiri inbox-nya dengan link reset. Jawaban selalu sama, cocok atau tidak,
     * supaya email / nomor yang terdaftar tidak bisa ditebak. Batas: throttle route per IP + jeda bawaan broker per email.
     *
     * @throws ValidationException
     */
    public function store(Request $request): RedirectResponse
    {
        $request->merge(['handphone' => User::normalizePhone($request->input('handphone'))]);

        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'handphone' => ['required', 'regex:/^62[1-9][0-9]{8,12}$/'],
            'cf-turnstile-response' => [new Turnstile()],
        ], [
            'handphone.required' => 'Isi nomor WhatsApp yang terdaftar di akun Anda.',
            'handphone.regex' => 'Nomor WhatsApp belum benar. Isi 9–13 digit tanpa awalan 0, contoh: 81234567890.',
        ]);

        $email = Str::lower(trim($data['email']));

        if (User::where('email', $email)->where('handphone', $data['handphone'])->exists()) {
            Password::sendResetLink(['email' => $email]);
        }

        return back()->with('status', 'Kalau email dan nomor WhatsApp tersebut terdaftar di akun yang sama, link reset password sudah kami kirim ke email. Silakan cek inbox atau folder spam.');
    }
}
