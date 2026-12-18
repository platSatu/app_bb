<?php

namespace App\Http\Controllers\Api\Murid;

use App\Http\Controllers\Api\Concerns\ChecksCredentials;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Masuk / keluar aplikasi murid dengan token Sanctum (berlaku 90 hari, kemampuan "murid" saja).
 * Batas salah password sama dengan login web, lihat Api\Concerns\ChecksCredentials.
 */
class AuthController extends BaseController
{
    use ChecksCredentials;

    private const TOKEN_DAYS = 90;

    public function login(Request $request): JsonResponse
    {
        [$user, $data] = $this->checkCredentials($request, 'Aplikasi murid');

        $students = $this->students($user);

        if ($students->isEmpty()) {
            return $this->fail(self::notLinkedMessage(), 403);
        }

        $token = $user->createToken(self::tokenName('murid', $data['device'] ?? null), [self::ABILITY], now()->addDays(self::TOKEN_DAYS));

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
