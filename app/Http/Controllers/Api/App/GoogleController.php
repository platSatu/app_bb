<?php

namespace App\Http\Controllers\Api\App;

use App\Models\User;
use App\Services\Auth\GoogleAccount;
use App\Services\Referral\ReferralService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Masuk / daftar dengan Google dari aplikasi (Google Sign-In native di HP). Aplikasi mengirim ID token Google;
 * token dicek ke Google (tokeninfo): harus untuk client web bizbos (GOOGLE_CLIENT_ID), dari Google, dan emailnya terverifikasi.
 * Akun dicari / ditautkan / dibuat dengan aturan yang sama seperti login Google web (Services\Auth\GoogleAccount).
 */
class GoogleController extends BaseController
{
    private const ISSUERS = ['accounts.google.com', 'https://accounts.google.com'];

    public function __construct(private readonly GoogleAccount $accounts, private readonly ReferralService $referrals)
    {
    }

    public function __invoke(Request $request): JsonResponse
    {
        $clientId = config('services.google.client_id');
        abort_unless($clientId, 404);

        $data = $request->validate([
            'id_token' => ['required', 'string', 'max:4096'],
            'referral' => ['nullable', 'string', 'max:50'],
            'device' => ['nullable', 'string', 'max:100'],
        ]);

        try {
            $info = Http::timeout(10)->get('https://oauth2.googleapis.com/tokeninfo', ['id_token' => $data['id_token']]);
        } catch (Throwable $e) {
            report($e);

            return $this->fail('Google sedang tidak bisa dihubungi. Coba lagi sebentar ya.', 503);
        }

        $email = (string) $info->json('email');
        $valid = $info->successful() && $info->json('aud') === $clientId && in_array($info->json('iss'), self::ISSUERS, true)
            && $info->json('sub') && $email !== '';

        if (! $valid) {
            return $this->fail('Masuk dengan Google gagal. Silakan coba lagi.', 422);
        }

        if (! in_array($info->json('email_verified'), [true, 'true'], true)) {
            return $this->fail('Email akun Google Anda belum terverifikasi oleh Google.', 422);
        }

        [$user] = $this->accounts->resolve((string) $info->json('sub'), $email, $info->json('name'), $this->referrals->findActiveCode($data['referral'] ?? null)?->code);

        if (! $user) {
            return $this->fail(GoogleAccount::LINKED_ELSEWHERE, 409);
        }

        if (! $user->isActive()) {
            return $this->fail(User::INACTIVE_MESSAGE, 403);
        }

        return $this->issue($user, $data['device'] ?? null);
    }
}
