<?php

namespace App\Http\Controllers\Api\Concerns;

use App\Models\User;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Cek email & password untuk login aplikasi Android. Batas salah password sama dengan login web
 * (kunci yang sama, jadi web & aplikasi saling menghitung): 5x per akun+IP -> tunggu 15 menit,
 * 20x per akun dari IP mana pun -> tunggu 30 menit. Akun nonaktif ditolak.
 */
trait ChecksCredentials
{
    use Responds;

    /** @return array{0: User, 1: array} user yang cocok dan data form yang sudah divalidasi. */
    protected function checkCredentials(Request $request, string $channel): array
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
                Log::warning("[LOGIN] {$channel}: terlalu banyak password salah", ['email' => Str::mask($email, '*', 2, -6), 'ip' => $request->ip()]);

                throw new HttpResponseException($this->fail(trans('auth.throttle', ['seconds' => RateLimiter::availableIn($key)]), 429));
            }
        }

        $user = User::where('email', $data['email'])->first();

        if (! $user || ! Hash::check($data['password'], $user->password)) {
            foreach ($limits as $key => [, $decay]) {
                RateLimiter::hit($key, $decay);
            }

            throw new HttpResponseException($this->fail(trans('auth.failed'), 422, ['email' => [trans('auth.failed')]]));
        }

        foreach (array_keys($limits) as $key) {
            RateLimiter::clear($key);
        }

        if (! $user->isActive()) {
            throw new HttpResponseException($this->fail(User::INACTIVE_MESSAGE, 403));
        }

        return [$user, $data];
    }

    /** Nama token: "<awalan>:<nama HP>". */
    protected static function tokenName(string $prefix, ?string $device): string
    {
        return $prefix.':'.Str::limit($device ?? 'android', 60, '');
    }
}
