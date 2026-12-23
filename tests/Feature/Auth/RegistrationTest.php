<?php

use App\Models\User;

// Syarat & Ketentuan dicek terpisah di RegisterTermsTest.
beforeEach(fn () => config(['services.turnstile.secret_key' => null]));

it('halaman daftar bisa dibuka', function () {
    $this->get(route('register'))->assertOk();
});

it('user baru bisa daftar, nomor WhatsApp dirapikan, lalu langsung masuk ke dashboard', function () {
    $this->post(route('register'), [
        'name' => 'Test User', 'email' => 'test@example.com', 'handphone' => '081234567890',
        'password' => 'Rahasia#2026', 'password_confirmation' => 'Rahasia#2026', 'terms' => '1',
    ])->assertSessionHasNoErrors()->assertRedirect(route('dashboard', absolute: false));

    $this->assertAuthenticated();
    expect(User::where('email', 'test@example.com')->value('handphone'))->toBe('6281234567890');
});

it('password baru wajib 8 karakter, huruf besar, huruf kecil, dan angka; ceklisnya tampil di form daftar', function () {
    $this->get(route('register'))->assertOk()->assertSee('password-rules', false)->assertSee('Huruf besar (A-Z)');

    foreach (['Abc1234', 'abcdefg1', 'ABCDEFG1', 'Abcdefgh'] as $weak) {
        $this->post(route('register'), [
            'name' => 'Lemah', 'email' => 'lemah@example.com', 'handphone' => '081234567891',
            'password' => $weak, 'password_confirmation' => $weak, 'terms' => '1',
        ])->assertSessionHasErrors('password');
    }

    $this->assertGuest();
    expect(User::where('email', 'lemah@example.com')->exists())->toBeFalse();
});
