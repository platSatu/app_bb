<?php

namespace App\Http\Controllers\Api\App;

use App\Http\Controllers\Api\Concerns\ChecksCredentials;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Masuk / keluar aplikasi bizbos dengan token Sanctum (berlaku 90 hari). Satu login untuk semua peran;
 * akun tanpa peran (paket habis, belum terhubung ke murid/pengajar) dan tim platform ditolak dengan pesan jelas.
 */
class AuthController extends BaseController
{
    use ChecksCredentials;

    private const TOKEN_DAYS = 90;

    public function login(Request $request): JsonResponse
    {
        [$user, $data] = $this->checkCredentials($request, 'Aplikasi bizbos');

        if ($user->isPlatformTeam()) {
            return $this->fail(self::PLATFORM_MESSAGE, 403);
        }

        $account = $this->account($user);

        if ($account['roles'] === []) {
            return $this->fail(self::NO_ROLE_MESSAGE, 403);
        }

        $token = $user->createToken(self::tokenName('app', $data['device'] ?? null), self::ABILITIES, now()->addDays(self::TOKEN_DAYS));

        return $this->ok([
            'token' => $token->plainTextToken,
            'expires_at' => $token->accessToken->expires_at?->toIso8601String(),
            ...$account,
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

    /** Data akun terbaru; dipanggil tiap aplikasi dibuka, jadi peran & menu ikut perubahan langganan. */
    public function me(Request $request): JsonResponse
    {
        $account = $this->account($this->appUser($request));

        return $account['roles'] === [] ? $this->fail(self::NO_ROLE_MESSAGE, 403) : $this->ok($account);
    }
}
