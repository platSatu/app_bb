<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Auth\Events\Verified;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class VerifyEmailController extends Controller
{
    /**
     * Link verifikasi dari email. Tidak wajib login, karena dari aplikasi Android link ini terbuka di browser HP yang
     * belum login. Tetap aman: link bertanda tangan & kedaluwarsa (middleware signed) dan memuat hash email, jadi hanya
     * pemilik email yang bisa memakainya. Link ini tidak pernah memasukkan orang ke akun: yang belum login diarahkan
     * ke halaman masuk; di aplikasi cukup ketuk "Lanjutkan" di halaman Cek email.
     */
    public function __invoke(Request $request, string $id, string $hash): RedirectResponse
    {
        // Yang sedang login dan pemilik link: pakai objek akun di sesi, supaya statusnya langsung ikut terbarui.
        $user = $request->user()?->getKey() === $id ? $request->user() : User::find($id);
        abort_unless($user && hash_equals(sha1($user->getEmailForVerification()), $hash), 403);

        if (! $user->hasVerifiedEmail() && $user->markEmailAsVerified()) {
            event(new Verified($user));
        }

        if ($request->user()) {
            return redirect()->intended(route('dashboard', absolute: false).'?verified=1');
        }

        return redirect()->route('login')->with('status', 'Email berhasil diverifikasi. Daftar dari aplikasi bizbos? Kembali ke aplikasi lalu ketuk "Lanjutkan". Daftar dari browser? Silakan masuk untuk lanjut.');
    }
}
