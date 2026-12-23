<?php

namespace App\Http\Middleware;

use Closure;
use App\Models\User;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pendaftar baru (form daftar & Google) wajib memverifikasi nomor WhatsApp lewat OTP sebelum halaman login mana pun
 * terbuka, sama seperti RequireVerifiedEmail (dipasang setelahnya, jadi email diverifikasi lebih dulu).
 * Dipasang di grup web, bukan per route, supaya tidak ada halaman yang lolos karena lupa dipasangi.
 * Halaman sudah no-store (SecurityHeaders), jadi tombol Back selalu diperiksa ulang di sini.
 */
class RequireVerifiedPhone
{
    public const MESSAGE = 'Verifikasi nomor WhatsApp Anda dulu ya. Masukkan kode yang kami kirim ke WhatsApp.';

    private const ALLOWED = ['verification.*', 'phone.*', 'logout', 'password.confirm', 'password.update'];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user instanceof User && $user->needsPhoneVerification() && $this->needsLogin($request) && ! $request->routeIs(...self::ALLOWED)) {
            return $request->expectsJson()
                ? response()->json(['message' => self::MESSAGE], 409)
                : redirect()->route('phone.verify');
        }

        return $next($request);
    }

    private function needsLogin(Request $request): bool
    {
        $middleware = $request->route()?->gatherMiddleware() ?? [];

        return collect($middleware)->contains(fn ($m) => is_string($m) && ($m === 'auth' || str_starts_with($m, 'auth:')));
    }
}
