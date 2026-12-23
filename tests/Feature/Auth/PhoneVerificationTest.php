<?php

use App\Models\User;
use App\Models\WaDevice;
use App\Services\Agent\ProspectGreeter;
use App\Services\Auth\GoogleAccount;
use App\Services\Auth\PhoneVerification;
use App\Services\WhatsApp\WaGateway;

/**
 * Verifikasi nomor WhatsApp pendaftar lewat OTP (PhoneVerification + RequireVerifiedPhone).
 * WhatsApp Official & gateway dipalsukan; pesan terkirim ditampung di $this->sent untuk mengambil kodenya.
 */
beforeEach(function () {
    config(['services.turnstile.secret_key' => null]);
    $this->sent = [];
    $this->gatewayOk = true;
    $this->noOfficial = false;
    $device = (new WaDevice())->forceFill(['id' => 'dev-official', 'branch_id' => 'branch-official', 'status' => 'connected']);

    $this->mock(ProspectGreeter::class, fn ($mock) => $mock->shouldReceive('officialDevice')->andReturnUsing(fn () => $this->noOfficial ? null : $device));
    $this->mock(WaGateway::class, fn ($mock) => $mock->shouldReceive('sendText')->andReturnUsing(function ($branch, $data) {
        if (! $this->gatewayOk) {
            return ['success' => false, 'message' => 'gagal'];
        }
        $this->sent[] = $data;

        return ['success' => true];
    }));
});

function otpCode(array $sent): string
{
    preg_match('/\*(\d{6})\*/', end($sent)['text'], $m);

    return $m[1];
}

function otpUser(array $attributes = []): User
{
    $user = new User(['name' => 'Pendaftar', 'email' => 'baru'.uniqid().'@example.com', 'handphone' => $attributes['handphone'] ?? '6281234567890', 'password' => 'x']);
    $user->mustVerifyPhone = true;
    $user->forceFill(['email_verified_at' => now()])->save();

    // Dibaca ulang supaya nilai bawaan database (status aktif) ikut terisi, seperti saat request sungguhan.
    return $user->fresh();
}

it('daftar manual: verifikasi email dulu, lalu kode OTP otomatis terkirim ke nomor yang didaftarkan, benar = masuk', function () {
    $this->post(route('register'), [
        'name' => 'Budi', 'email' => 'budi@example.com', 'handphone' => '081234567890',
        'password' => 'Rahasia#2026', 'password_confirmation' => 'Rahasia#2026', 'terms' => '1',
    ])->assertRedirect(route('dashboard', absolute: false));
    $user = User::where('email', 'budi@example.com')->sole();
    expect($user->needsPhoneVerification())->toBeTrue();

    // Email belum diverifikasi: halaman OTP pun belum bisa dibuka.
    $this->actingAs($user)->get(route('profile.edit'))->assertRedirect(route('verification.notice'));
    $this->get(route('phone.verify'))->assertRedirect(route('verification.notice'));

    $user->markEmailAsVerified();
    $this->actingAs($user->fresh())->get(route('profile.edit'))->assertRedirect(route('phone.verify'));
    $this->get(route('phone.verify'))->assertOk()->assertSee('+62 812****7890');
    $this->get(route('phone.verify'))->assertOk(); // refresh / Back: tidak mengirim kode lagi
    expect($this->sent)->toHaveCount(1)->and($this->sent[0]['to'])->toBe('6281234567890')->and($this->sent[0]['device_id'])->toBe('dev-official');

    $this->post(route('phone.check'), ['code' => otpCode($this->sent)])->assertRedirect(route('dashboard', absolute: false));
    expect($user->fresh()->phone_verified_at)->not->toBeNull();
    $this->get(route('profile.edit'))->assertOk();
    $this->get(route('phone.verify'))->assertRedirect(route('dashboard', absolute: false)); // Back ke halaman OTP
});

it('daftar Google: isi nomor WhatsApp dulu, kode dikirim ke nomor itu, nomor baru tersimpan setelah kodenya benar', function () {
    [$user] = app(GoogleAccount::class)->resolve('g-1', 'sari@gmail.com', 'Sari', null);
    expect($user->needsPhoneVerification())->toBeTrue()->and($user->handphone)->toBeNull();

    $this->actingAs($user)->get(route('profile.edit'))->assertRedirect(route('phone.verify'));
    $this->get(route('phone.verify'))->assertOk()->assertSee('Kirim kode');
    expect($this->sent)->toBeEmpty();

    $this->post(route('phone.send'), ['handphone' => '0812 9999 8888'])->assertRedirect(route('phone.verify'));
    expect($this->sent[0]['to'])->toBe('6281299998888')->and($user->fresh()->handphone)->toBeNull();

    $this->post(route('phone.check'), ['code' => otpCode($this->sent)])->assertRedirect(route('dashboard', absolute: false));
    expect($user->fresh())->handphone->toBe('6281299998888')->phone_verified_at->not->toBeNull();
});

it('kode kedaluwarsa setelah 5 menit benar-benar ditolak, walau isinya benar', function () {
    $user = otpUser();
    app(PhoneVerification::class)->send($user, $user->handphone, '1.1.1.1');
    $code = otpCode($this->sent);

    $this->travel(PhoneVerification::TTL + 1)->seconds();

    $this->actingAs($user)->post(route('phone.check'), ['code' => $code])->assertSessionHasErrors(['code' => 'Kode sudah kedaluwarsa atau belum diminta. Minta kode baru ya.']);
    expect($user->fresh()->needsPhoneVerification())->toBeTrue();
});

it('salah 5 kali: kode hangus dan kode yang benar pun tidak berlaku lagi', function () {
    $user = otpUser();
    app(PhoneVerification::class)->send($user, $user->handphone, '1.1.1.1');
    $code = otpCode($this->sent);
    $wrong = $code === '000000' ? '111111' : '000000';

    foreach (range(1, 4) as $i) {
        $this->actingAs($user)->post(route('phone.check'), ['code' => $wrong])->assertSessionHasErrors(['code' => 'Kode salah. Sisa '.(5 - $i).' kesempatan.']);
    }
    $this->post(route('phone.check'), ['code' => $wrong])->assertSessionHasErrors(['code' => 'Kode salah terlalu banyak. Minta kode baru ya.']);
    $this->post(route('phone.check'), ['code' => $code])->assertSessionHasErrors('code');

    expect($user->fresh()->needsPhoneVerification())->toBeTrue();
});

it('kirim ulang baru boleh setelah 60 detik, maksimal 5 kode per jam, dan kode lama tidak berlaku setelah kirim ulang', function () {
    $user = otpUser();
    $otp = app(PhoneVerification::class);

    $otp->send($user, $user->handphone, '1.1.1.1');
    $first = otpCode($this->sent);
    expect(fn () => $otp->send($user, $user->handphone, '1.1.1.1'))->toThrow(RuntimeException::class, 'Tunggu')
        ->and($otp->resendIn($user))->toBeGreaterThan(55)->toBeLessThanOrEqual(60);

    foreach (range(2, PhoneVerification::HOURLY) as $i) {
        $this->travel(PhoneVerification::COOLDOWN + 1)->seconds();
        $otp->send($user, $user->handphone, '1.1.1.1');
    }
    expect($this->sent)->toHaveCount(PhoneVerification::HOURLY);

    $this->travel(PhoneVerification::COOLDOWN + 1)->seconds();
    expect(fn () => $otp->send($user, $user->handphone, '1.1.1.1'))->toThrow(RuntimeException::class, 'Terlalu banyak permintaan kode');

    // Kode pertama sudah diganti kode terbaru.
    if ($first !== otpCode($this->sent)) {
        expect(fn () => $otp->verify($user, $first))->toThrow(RuntimeException::class, 'Kode salah');
    }
    $otp->verify($user, otpCode($this->sent));
    expect($user->fresh()->needsPhoneVerification())->toBeFalse();
});

it('nomor yang dipakai akun lain ditolak, dan pengiriman gagal tidak menyimpan kode maupun menghabiskan jatah', function () {
    $other = User::factory()->create(['handphone' => '6281111111111']);
    $user = otpUser(['handphone' => '6282222222222']);
    $otp = app(PhoneVerification::class);

    expect(fn () => $otp->send($user, $other->handphone, '1.1.1.1'))->toThrow(RuntimeException::class, 'sudah dipakai akun lain');

    $this->gatewayOk = false;
    expect(fn () => $otp->send($user, $user->handphone, '1.1.1.1'))->toThrow(RuntimeException::class, 'belum bisa dikirim');
    expect($otp->pending($user))->toBeNull()->and($otp->resendIn($user))->toBe(0);

    $this->noOfficial = true;
    $this->gatewayOk = true;
    expect(fn () => $otp->send($user, $user->handphone, '1.1.1.1'))->toThrow(RuntimeException::class, 'sedang gangguan');
});

it('kode satu akun tidak bisa dipakai akun lain, dan akun lama / buatan admin tidak diminta OTP', function () {
    $a = otpUser(['handphone' => '6283333333333']);
    $b = otpUser(['handphone' => '6284444444444']);
    app(PhoneVerification::class)->send($a, $a->handphone, '1.1.1.1');

    $this->actingAs($b)->post(route('phone.check'), ['code' => otpCode($this->sent)])->assertSessionHasErrors('code');
    expect($b->fresh()->needsPhoneVerification())->toBeTrue();

    $old = User::factory()->create();
    expect($old->needsPhoneVerification())->toBeFalse();
    $this->actingAs($old)->get(route('profile.edit'))->assertOk();
});

it('belum verifikasi: semua halaman login diarahkan ke OTP (JSON 409), keluar tetap bisa', function () {
    $user = otpUser();

    $this->actingAs($user)->get(route('profile.edit'))->assertRedirect(route('phone.verify'));
    $this->getJson(route('profile.edit'))->assertStatus(409);
    $this->post(route('logout'))->assertRedirect();
    $this->assertGuest();
});
