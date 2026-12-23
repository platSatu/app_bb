<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProfileUpdateRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ProfileController extends Controller
{
    public function edit(Request $request): View
    {
        return view('profile.edit', ['user' => $request->user()]);
    }

    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        $user = $request->user()->fill($request->safe()->only(['name', 'handphone']));
        // Ganti nomor WhatsApp = harus dibuktikan lagi lewat OTP ke nomor baru (RequireVerifiedPhone).
        $changedPhone = $user->isDirty('handphone');
        if ($changedPhone) {
            $user->phone_verified_at = null;
        }
        $user->save();

        return $changedPhone
            ? redirect()->route('phone.verify')
            : redirect()->route('profile.edit')->with('success', 'Profil Anda berhasil diperbarui.');
    }
}
