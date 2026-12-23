<?php

use App\Models\User;
use App\Notifications\QueuedResetPassword;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    config(['services.turnstile.secret_key' => null]);
    Notification::fake();
});

it('halaman lupa password bisa dibuka', function () {
    $this->get(route('password.request'))->assertOk();
});

it('link reset dikirim kalau email dan nomor WhatsApp milik akun yang sama (nomor boleh diawali 0, email huruf besar)', function () {
    $user = User::factory()->create(['handphone' => '6281234567890']);

    $this->post(route('password.email'), ['email' => strtoupper($user->email), 'handphone' => '0812-3456-7890'])->assertSessionHas('status');

    Notification::assertSentTo($user, QueuedResetPassword::class);
});

it('email / nomor tidak terdaftar atau milik akun berbeda: pesan sama persis dan tidak ada link terkirim', function () {
    $user = User::factory()->create(['handphone' => '6281234567890']);
    $other = User::factory()->create(['handphone' => '6289999999999']);
    $status = fn ($response) => $response->assertSessionHasNoErrors()->baseResponse->getSession()->get('status');

    $expected = $status($this->post(route('password.email'), ['email' => $user->email, 'handphone' => '6281234567890']));
    Notification::fake();

    foreach ([
        ['email' => 'tidak-ada@mail.test', 'handphone' => '6281234567890'],
        ['email' => $user->email, 'handphone' => '6281111111111'],
        ['email' => $user->email, 'handphone' => $other->handphone],
    ] as $input) {
        expect($status($this->post(route('password.email'), $input)))->toBe($expected);
    }

    Notification::assertNothingSent();
});

it('nomor WhatsApp wajib diisi dengan format yang benar', function () {
    $user = User::factory()->create();

    $this->post(route('password.email'), ['email' => $user->email])->assertSessionHasErrors('handphone');
    $this->post(route('password.email'), ['email' => $user->email, 'handphone' => '123'])->assertSessionHasErrors('handphone');

    Notification::assertNothingSent();
});

it('halaman reset password dari link email bisa dibuka, lalu password baru tersimpan', function () {
    $user = User::factory()->create();
    $this->post(route('password.email'), ['email' => $user->email, 'handphone' => $user->handphone]);

    Notification::assertSentTo($user, QueuedResetPassword::class, function (QueuedResetPassword $notification) use ($user) {
        $this->get(route('password.reset', $notification->token))->assertOk();

        $this->post(route('password.store'), [
            'token' => $notification->token, 'email' => $user->email,
            'password' => 'Rahasia#2026', 'password_confirmation' => 'Rahasia#2026',
        ])->assertSessionHasNoErrors()->assertRedirect(route('login'));

        return true;
    });

    expect(Hash::check('Rahasia#2026', $user->fresh()->password))->toBeTrue();
});
