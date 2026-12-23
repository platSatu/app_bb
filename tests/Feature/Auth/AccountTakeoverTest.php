<?php

use App\Models\User;
use App\Services\Auth\GoogleAccount;
use Illuminate\Support\Facades\Hash;

it('Google mengambil alih akun yang emailnya belum terverifikasi: sesi, token aplikasi & nomor WhatsApp pendaftar lama dilepas', function () {
    $squatter = User::factory()->unverified()->create(['email' => 'budi@gmail.com', 'handphone' => '6281234567890']);
    $squatter->createToken('app:hp-penyerang', ['app']);
    $oldRemember = $squatter->remember_token;

    [$user] = app(GoogleAccount::class)->resolve('g-budi', 'budi@gmail.com', 'Budi', null);

    $user->refresh();
    expect($user->id)->toBe($squatter->id)
        ->and($user->google_id)->toBe('g-budi')
        ->and($user->email_verified_at)->not->toBeNull()
        ->and($user->handphone)->toBeNull()
        ->and($user->phone_verified_at)->toBeNull()
        ->and($user->needsPhoneVerification())->toBeTrue()
        ->and($user->remember_token)->not->toBe($oldRemember)
        ->and($user->tokens()->count())->toBe(0)
        ->and(Hash::check('password', $user->password))->toBeFalse();
});

it('akun yang emailnya sudah terverifikasi (mis. superadmin) tidak tersentuh saat ditautkan ke Google', function () {
    $admin = User::factory()->create(['email' => 'admin@bizbos.id', 'handphone' => '6281111111111', 'user_type' => User::TYPE_SUPERADMIN]);
    $admin->createToken('app:hp-admin', ['app']);

    [$user] = app(GoogleAccount::class)->resolve('g-admin', 'admin@bizbos.id', 'Admin', null);

    $user->refresh();
    expect($user->google_id)->toBe('g-admin')
        ->and($user->handphone)->toBe('6281111111111')
        ->and($user->tokens()->count())->toBe(1)
        ->and(Hash::check('password', $user->password))->toBeTrue();
});

it('ganti password mencabut token aplikasi Android di semua HP', function () {
    $user = User::factory()->create();
    $user->createToken('app:hp-lama', ['app']);

    $this->actingAs($user)->from(route('profile.edit'))
        ->put(route('password.update'), ['current_password' => 'password', 'password' => 'Rahasia#2026', 'password_confirmation' => 'Rahasia#2026'])
        ->assertSessionHasNoErrors();

    expect($user->tokens()->count())->toBe(0);
});
