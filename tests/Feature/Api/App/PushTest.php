<?php

use App\Jobs\SendPush;
use App\Jobs\SendWaNotification;
use App\Mail\SubscriptionReminderMail;
use App\Models\PushToken;
use App\Models\User;
use App\Services\Push\PushNotifier;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * Push notifikasi aplikasi Android: kembaran notifikasi WhatsApp & email, hanya ke akun yang terhubung, bukan tim bizbos,
 * dan berhenti begitu keluar dari aplikasi. Data uji: aapSetup() dari AppApiTest (pemilik, orang tua Natan, Bu Sari).
 */
require_once __DIR__.'/AppHelpers.php';

const PUSH_TOKEN = 'ExponentPushToken[abc123XYZ]';

function pushFake(): void
{
    Http::fake([
        'exp.host/*' => Http::response(['data' => [['status' => 'ok', 'id' => 'x']]]),
        '*' => Http::response(['success' => true]),
    ]);
}

/** Login aplikasi lalu daftarkan HP untuk push; mengembalikan token login. */
function pushRegister($test, User $user, string $push = PUSH_TOKEN): string
{
    $token = aapLogin($test, $user)['token'];
    app('auth')->forgetGuards();
    $test->withToken($token)->postJson('/api/v1/app/push-token', ['token' => $push])->assertOk();

    return $token;
}

function pushSent(): \Illuminate\Support\Collection
{
    return collect(Http::recorded())->map(fn ($pair) => $pair[0])->filter(fn (Request $r) => $r->url() === SendPush::URL)->values();
}

it('mendaftarkan HP, menolak token yang bukan token Expo, dan menghapusnya saat keluar', function () {
    $s = aapSetup();
    $this->withToken(aapLogin($this, $s['parent'])['token'])->postJson('/api/v1/app/push-token', ['token' => 'bukan-token'])->assertUnprocessable();

    $token = pushRegister($this, $s['parent']);
    expect(PushToken::where('user_id', $s['parent']->id)->count())->toBe(1);

    $this->app['auth']->forgetGuards();
    $this->withToken($token)->postJson('/api/v1/app/logout')->assertOk();
    expect(PushToken::count())->toBe(0);
});

it('notifikasi WhatsApp ke nomor orang tua ikut jadi push di HP orang tua, sekali saja walau dikirim ulang', function () {
    pushFake();
    $s = aapSetup();
    pushRegister($this, $s['parent']);

    SendWaNotification::queue($s['branch']->id, 'schedule', SWB_PARENT, "Halo, besok les jam 16.00.\nhttps://app.test/kartu/1");
    SendWaNotification::queue($s['branch']->id, 'schedule', SWB_PARENT, "Halo, besok les jam 16.00.\nhttps://app.test/kartu/1");

    $sent = pushSent();
    expect($sent)->toHaveCount(1)
        ->and($sent[0][0]['to'])->toBe(PUSH_TOKEN)
        ->and($sent[0][0]['data']['url'])->toBe('https://app.test/kartu/1');
});

it('tidak mengirim push kalau sakelar notifikasinya mati', function () {
    pushFake();
    $s = aapSetup();
    pushRegister($this, $s['parent']);

    SendWaNotification::queue($s['branch']->id, 'invoice', SWB_PARENT, 'Tagihan baru');

    expect(pushSent())->toHaveCount(0);
});

it('nomor yang sama di akun lain yang tidak terhubung ke branch tidak menerima push', function () {
    pushFake();
    $s = aapSetup();
    $stranger = User::factory()->create(['handphone' => SWB_PARENT]);
    pushRegister($this, $stranger);

    SendWaNotification::queue($s['branch']->id, 'schedule', SWB_PARENT, 'Halo, besok les.');

    expect(pushSent())->toHaveCount(0);
});

it('email otomatis jadi push untuk akun dengan email yang sama, tapi tidak untuk tim bizbos', function () {
    pushFake();
    $s = aapSetup();
    pushRegister($this, $s['owner']);
    $this->app['auth']->forgetGuards();
    $admin = User::factory()->create(['user_type' => User::TYPE_SUPERADMIN]);
    pushRegister($this, $admin, 'ExponentPushToken[superadmin1]');

    PushNotifier::mail($s['owner']->email, new SubscriptionReminderMail($s['owner']->id, 1, []), 'https://app.test/paket');
    PushNotifier::mail($admin->email, new SubscriptionReminderMail($admin->id, 1, []));

    $sent = pushSent();
    expect($sent)->toHaveCount(1)
        ->and($sent[0][0]['to'])->toBe(PUSH_TOKEN)
        ->and($sent[0][0]['title'])->toBe('Paket Anda berakhir besok');
});

it('HP yang aplikasinya sudah dihapus dibuang dari daftar', function () {
    Http::fake(['exp.host/*' => Http::response(['data' => [['status' => 'error', 'details' => ['error' => 'DeviceNotRegistered']]]])]);
    $s = aapSetup();
    pushRegister($this, $s['parent']);

    (new SendPush([$s['parent']->id], 'Judul', 'Isi'))->handle();

    expect(PushToken::count())->toBe(0);
});
