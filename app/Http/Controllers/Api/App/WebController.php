<?php

namespace App\Http\Controllers\Api\App;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Membuka halaman web app.bizbos di dalam aplikasi tanpa login ulang.
 * 1. link(): aplikasi (token) meminta link masuk untuk satu halaman -> link acak, berlaku 60 detik, sekali pakai.
 * 2. enter(): link dibuka di WebView -> sesi web dibuat untuk akun yang sama, lalu diarahkan ke halaman itu.
 * Izin halaman tetap dicek web seperti biasa (middleware auth/permission), link ini hanya menggantikan form login.
 */
class WebController extends BaseController
{
    private const TTL = 60;

    public function link(Request $request): JsonResponse
    {
        $user = $this->appUser($request);

        $data = $request->validate([
            // Hanya path di app.bizbos sendiri: diawali satu "/", tanpa "//" atau "\" (mencegah dialihkan ke situs lain).
            'path' => ['required', 'string', 'max:500', 'regex:#^/(?![/\\\\])[^\\\\\s]*$#'],
        ]);

        $key = Str::random(64);
        Cache::put(self::cacheKey($key), ['user' => $user->getKey(), 'path' => $data['path']], self::TTL);

        return $this->ok(['url' => route('api.app.enter', $key), 'expires_in' => self::TTL]);
    }

    public function enter(Request $request, string $key): RedirectResponse
    {
        $data = Cache::pull(self::cacheKey($key));
        $user = $data ? User::find($data['user']) : null;

        if (! $user || ! $user->isActive() || $user->isPlatformTeam()) {
            return redirect()->route('login')->with('warning', 'Link sudah tidak berlaku. Silakan buka lagi dari aplikasi.');
        }

        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        return redirect()->to(url($data['path']));
    }

    private static function cacheKey(string $key): string
    {
        return 'app-web:'.hash('sha256', $key);
    }
}
