<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\WebTermCondition;
use App\Rules\Turnstile;
use App\Services\Auth\Registration;
use App\Services\Referral\ReferralService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class RegisteredUserController extends Controller
{
    public function __construct(private readonly ReferralService $referrals, private readonly Registration $registration)
    {
    }

    public function create(Request $request): View
    {
        // Kode dari link ?ref= disimpan di sesi supaya tetap terbawa walau form gagal validasi atau daftar lewat Google.
        // Hanya kode yang benar-benar aktif yang disimpan, jadi link lain/rusak tidak menimpa kode yang sah.
        if ($request->filled('ref') && ($code = $this->referrals->findActiveCode((string) $request->query('ref')))) {
            $request->session()->put('referral_code', $code->code);
        }

        return view('auth.register', [
            'terms' => WebTermCondition::current(),
            'referralCode' => $this->referrals->findActiveCode($request->session()->get('referral_code')),
        ]);
    }

    /**
     * Handle an incoming registration request.
     *
     * @throws ValidationException
     */
    public function store(Request $request): RedirectResponse
    {
        $request->merge(['handphone' => User::normalizePhone($request->input('handphone'))]);

        $data = $request->validate([
            ...Registration::rules(),
            'cf-turnstile-response' => [new Turnstile()],
        ], Registration::messages());

        $user = $this->registration->create($data, $request->session()->pull('referral_code'));

        Auth::login($user);
        // Dikirim ke Meta Pixel sekali di halaman berikutnya (layouts.partials.meta-pixel).
        $request->session()->put('meta_pixel_event', 'CompleteRegistration');

        return redirect(route('dashboard', absolute: false));
    }
}
