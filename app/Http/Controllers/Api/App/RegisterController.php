<?php

namespace App\Http\Controllers\Api\App;

use App\Models\User;
use App\Models\WebTermCondition;
use App\Services\Auth\Registration;
use App\Services\Referral\ReferralService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Daftar akun baru dari aplikasi. Aturan & isi akunnya sama dengan form daftar web (Services\Auth\Registration),
 * termasuk kode referral, persetujuan S&K, dan email verifikasi. Pengganti captcha web: route dibatasi 5x/menit
 * per IP, dan paling banyak 20 akun baru per IP per hari.
 */
class RegisterController extends BaseController
{
    private const DAILY_PER_IP = 20;

    public function __construct(private readonly Registration $registration, private readonly ReferralService $referrals)
    {
    }

    /** Syarat & Ketentuan yang berlaku (ditampilkan sebelum dicentang, sama dengan modal di form daftar web). */
    public function terms(): JsonResponse
    {
        $terms = WebTermCondition::current();

        return $this->ok(['name' => $terms?->name ?? 'Syarat dan Ketentuan', 'html' => $terms?->descriptionsHtml() ?? '']);
    }

    public function store(Request $request): JsonResponse
    {
        $key = 'app-register:'.$request->ip();

        if (RateLimiter::tooManyAttempts($key, self::DAILY_PER_IP)) {
            return $this->fail('Terlalu banyak pendaftaran dari jaringan ini. Coba lagi besok ya.', 429);
        }

        $request->merge(['handphone' => User::normalizePhone($request->input('handphone'))]);
        $data = $request->validate([
            ...Registration::rules(),
            'referral' => ['nullable', 'string', 'max:50'],
            'device' => ['nullable', 'string', 'max:100'],
        ], Registration::messages());

        $user = $this->registration->create($data, $this->referrals->findActiveCode($data['referral'] ?? null)?->code);
        RateLimiter::hit($key, 86400);

        return $this->issue($user, $data['device'] ?? null, 201);
    }
}
