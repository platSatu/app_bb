<?php

use App\Models\User;
use Illuminate\Auth\Events\Verified;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\URL;

it('halaman verifikasi email bisa dibuka', function () {
    $this->actingAs(User::factory()->unverified()->create())->get(route('verification.notice'))->assertOk();
});

it('email terverifikasi lewat link yang benar', function () {
    $user = User::factory()->unverified()->create();
    Event::fake();

    $link = URL::temporarySignedRoute('verification.verify', now()->addMinutes(60), ['id' => $user->id, 'hash' => sha1($user->email)]);

    $this->actingAs($user)->get($link)->assertRedirect(route('dashboard', absolute: false).'?verified=1');

    Event::assertDispatched(Verified::class);
    expect($user->fresh()->hasVerifiedEmail())->toBeTrue();
});

it('link dengan hash salah tidak memverifikasi email', function () {
    $user = User::factory()->unverified()->create();

    $link = URL::temporarySignedRoute('verification.verify', now()->addMinutes(60), ['id' => $user->id, 'hash' => sha1('email-lain')]);

    $this->actingAs($user)->get($link);

    expect($user->fresh()->hasVerifiedEmail())->toBeFalse();
});

it('link verifikasi bisa dibuka tanpa login (dari aplikasi terbuka di browser HP), tapi tidak memasukkan siapa pun ke akun', function () {
    $user = User::factory()->unverified()->create();
    $link = URL::temporarySignedRoute('verification.verify', now()->addMinutes(60), ['id' => $user->id, 'hash' => sha1($user->email)]);

    $this->get($link)->assertRedirect(route('login'))->assertSessionHas('status');

    expect($user->fresh()->hasVerifiedEmail())->toBeTrue();
    $this->assertGuest();
});

it('link tanpa tanda tangan, kedaluwarsa, atau hash salah ditolak tanpa login maupun dengan login', function () {
    $user = User::factory()->unverified()->create();
    $params = ['id' => $user->id, 'hash' => sha1($user->email)];

    $this->get(route('verification.verify', $params))->assertForbidden();
    $this->get(URL::temporarySignedRoute('verification.verify', now()->subMinute(), $params))->assertForbidden();
    $this->get(URL::temporarySignedRoute('verification.verify', now()->addHour(), ['id' => $user->id, 'hash' => sha1('lain@mail.test')]))->assertForbidden();

    expect($user->fresh()->hasVerifiedEmail())->toBeFalse();
});

it('tombol Lanjutkan di halaman Cek email: belum verifikasi tetap di sini dengan pesan, sudah verifikasi langsung lanjut', function () {
    $user = User::factory()->unverified()->create();

    $this->actingAs($user)->get(route('verification.notice', ['cek' => 1]))->assertOk()->assertSee('Email belum terverifikasi');

    $user->markEmailAsVerified();
    $this->actingAs($user->fresh())->get(route('verification.notice', ['cek' => 1]))->assertRedirect(route('dashboard', absolute: false));
});

