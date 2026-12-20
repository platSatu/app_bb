<?php

namespace App\Http\Controllers\Api\App;

use App\Http\Controllers\Api\Concerns\ChecksCredentials;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Masuk / keluar aplikasi bizbos dengan token Sanctum (90 hari; tim bizbos 30 hari). Satu login untuk semua peran,
 * termasuk tim bizbos (superadmin/staff platform). Daftar & Google: RegisterController, GoogleController.
 */
class AuthController extends BaseController
{
    use ChecksCredentials;

    public function login(Request $request): JsonResponse
    {
        [$user, $data] = $this->checkCredentials($request, 'Aplikasi bizbos');

        return $this->issue($user, $data['device'] ?? null);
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
        return $this->ok($this->account($this->appUser($request)));
    }
}
