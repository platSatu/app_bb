<?php

namespace App\Http\Controllers\Api\Murid;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Masuk / keluar aplikasi murid dengan token Sanctum (berlaku 90 hari, kemampuan "murid" saja).
 * Batas salah password sama dengan login web (kunci yang sama, jadi web & aplikasi saling menghitung):
 * 5x per akun+IP -> tunggu 15 menit, 20x per akun dari IP mana pun -> tunggu 30 menit.
 */
class AuthController extends BaseController
{
    private const TOKEN_DAYS = 90;

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:255'],
            'device' => ['nullable', 'string', 'max:100'],
        ]);

        $email = Str::lower($data['email']);
        $limits = [Str::transliterate($email.'|'.$request->ip()) => [5, 900], 'login-account:'.sha1($email) => [20, 1800]];

        foreach ($limits as $key => [$max]) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                Log::warning('[LOGIN] Aplikasi murid: terlalu banyak password salah', ['email' => Str::mask($email, '*', 2, -6), 'ip' => $request->ip()]);

                return $this->fail(trans('auth.throttle', ['seconds' => RateLimiter::availableIn($key)]), 429);
            }
        }

        $user = User::where('email', $data['email'])->first();

        if (! $user || ! Hash::check($data['password'], $user->password)) {
            foreach ($limits as $key => [, $decay]) {
                RateLimiter::hit($key, $decay);
            }

            return $this->fail(trans('auth.failed'), 422, ['email' => [trans('auth.failed')]]);
        }

        foreach (array_keys($limits) as $key) {
            RateLimiter::clear($key);
        }

        if (! $user->isActive()) {
            return $this->fail(User::INACTIVE_MESSAGE, 403);
        }

        $students = $this->students($user);

        if ($students->isEmpty()) {
            return $this->fail(self::notLinkedMessage(), 403);
        }

        $token = $user->createToken('murid:'.Str::limit($data['device'] ?? 'android', 60, ''), [self::ABILITY], now()->addDays(self::TOKEN_DAYS));

        return $this->ok([
            'token' => $token->plainTextToken,
            'expires_at' => $token->accessToken->expires_at?->toIso8601String(),
            ...$this->profile($user, $students),
        ]);
    }

    /** Keluar: token yang sedang dipakai langsung dihapus. */
    public function logout(Request $request): JsonResponse
    {
        $token = $request->user()->currentAccessToken();

        if ($token instanceof PersonalAccessToken) {
            $token->delete();
        }

        return $this->ok([]);
    }

    public function me(Request $request): JsonResponse
    {
        return $this->ok($this->profile($request->user(), $this->myStudents($request)));
    }

    private function profile(User $user, Collection $students): array
    {
        return [
            'user' => ['name' => $user->name, 'email' => $user->email],
            'students' => $students->map(fn ($student) => self::student($student))->values()->all(),
        ];
    }
}
