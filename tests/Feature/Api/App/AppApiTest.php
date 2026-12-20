<?php

use App\Models\BranchSubscription;
use App\Models\ReferralCode;
use App\Models\ScheduleSession;
use App\Models\ScheduleStudent;
use App\Models\ScheduleTeacher;
use App\Models\User;
use Illuminate\Support\Facades\Http;

/**
 * API aplikasi Android bizbos (/api/v1/app): satu login untuk pemilik/admin, pengajar, dan murid/orang tua.
 * Peran & menu harus sama dengan sidebar web (ikut langganan), dan link masuk web hanya sekali pakai.
 * Data uji memakai helper chatbot Jadwal: branch berpaket Jadwal + WhatsApp, Natan, dan pengajar Bu Sari.
 */
require_once __DIR__.'/../../Schedule/ScheduleBotHelpers.php';

/** Pemilik branch, orang tua Natan, dan akun Bu Sari (pengajar). Semua berpassword "password". */
function aapSetup(): array
{
    $s = swbSetup();
    $parent = User::factory()->create(['email' => 'mom.natan@mail.test']);
    ScheduleStudent::whereKey($s['attendance']->student_id)->update(['user_id' => $parent->id]);
    $teacher = User::factory()->create(['email' => 'bu.sari@mail.test']);
    ScheduleTeacher::whereKey(ScheduleSession::findOrFail($s['attendance']->session_id)->teacher_id)->update(['user_id' => $teacher->id]);

    return [...$s, 'owner' => User::findOrFail($s['branch']->user_id), 'parent' => $parent, 'teacher' => $teacher];
}

function aapLogin($test, User $user): array
{
    return $test->postJson('/api/v1/app/login', ['email' => $user->email, 'password' => 'password', 'device' => 'Pixel 8'])
        ->assertOk()->assertJsonPath('success', true)->json('data');
}

it('pemilik masuk dengan menu yang sama seperti sidebar web: hanya layanan yang paketnya aktif', function () {
    $s = aapSetup();

    $data = aapLogin($this, $s['owner']);

    expect(collect($data['roles'])->pluck('key')->all())->toBe(['owner'])
        ->and(collect($data['menus']['owner'])->pluck('key')->all())->toBe(['main', 'schedules', 'whatsapp'])
        ->and($data['menus']['owner'][0]['items'][0]['path'])->toBe('/dashboard')
        ->and(collect($data['menus']['owner'][1]['items'])->pluck('path'))->toContain(route('schedules.students.index', [], false))
        // Submenu (mis. WhatsApp › Settings) diratakan dengan nama submenunya.
        ->and(collect($data['menus']['owner'][2]['items'])->firstWhere('key', 'whatsapp.messages')['sub'])->toBe('Settings')
        ->and($data['menus']['teacher'])->toBe([]);

    $token = $s['owner']->tokens()->sole();
    expect($token->abilities)->toBe(['app', 'murid'])->and($token->name)->toBe('app:Pixel 8');

    // Paket WhatsApp habis: menunya hilang saat aplikasi dibuka lagi.
    BranchSubscription::where('branch_id', $s['branch']->id)->where('app_key', 'whatsapp')->update(['ends_at' => now()->subMinute()]);
    // Seperti request baru di server: simpanan AppAccess (scoped) & user login dari request sebelumnya dibuang.
    $this->app->forgetScopedInstances();
    $this->app['auth']->forgetGuards();
    $this->withToken($data['token'])->getJson('/api/v1/app/saya')->assertOk()
        ->assertJsonPath('data.menus.owner.1.key', 'schedules')
        ->assertJsonCount(2, 'data.menus.owner');
});

it('murid/orang tua dan pengajar masuk lewat login yang sama dengan peran masing-masing', function () {
    $s = aapSetup();

    $parent = aapLogin($this, $s['parent']);
    expect(collect($parent['roles'])->pluck('key')->all())->toBe(['student'])
        ->and($parent['students'][0]['name'])->toBe('Natan')
        ->and($parent['menus']['owner'])->toBe([]);

    // Token aplikasi juga bisa membuka API murid.
    $this->withToken($parent['token'])->getJson('/api/v1/murid/beranda')->assertOk()->assertJsonPath('success', true);
    $this->app['auth']->forgetGuards();

    $teacher = aapLogin($this, $s['teacher']);
    expect(collect($teacher['roles'])->pluck('key')->all())->toBe(['teacher'])
        ->and(collect($teacher['menus']['teacher'][1]['items'])->pluck('label')->all())->toBe(['Jadwal Mengajar', 'Scan Absen', 'Absen Murid', 'Progres Murid'])
        ->and($teacher['menus']['teacher'][1]['items'][0]['path'])->toBe(route('portal.teaching', [], false));
});

it('seperti di web, akun tanpa paket tetap bisa masuk sebagai pemilik dengan Beranda saja; token murid lama ditolak', function () {
    $s = aapSetup();

    // Paket Jadwal & WhatsApp habis: pemilik tetap masuk, menunya tinggal Dashboard.
    BranchSubscription::where('branch_id', $s['branch']->id)->update(['ends_at' => now()->subMinute()]);
    $owner = aapLogin($this, $s['owner']);
    expect(collect($owner['roles'])->pluck('key')->all())->toBe(['owner'])
        ->and(collect($owner['menus']['owner'])->pluck('key')->all())->toBe(['main']);

    // Akun baru tanpa branch, tanpa murid & pengajar: pemilik (belum berlangganan).
    $fresh = aapLogin($this, User::factory()->create());
    expect(collect($fresh['roles'])->pluck('key')->all())->toBe(['owner']);

    $this->postJson('/api/v1/app/login', ['email' => 'mom.natan@mail.test', 'password' => 'salah'])->assertStatus(422)->assertJsonPath('success', false);

    // Token dari aplikasi murid lama (kemampuan "murid" saja) tidak bisa membuka API aplikasi.
    $this->app['auth']->forgetGuards();
    $this->withToken($s['parent']->createToken('murid:lama', ['murid'])->plainTextToken)->getJson('/api/v1/app/saya')->assertUnauthorized();
});

it('link masuk web membuka halaman yang diminta sekali saja, hanya path di app.bizbos sendiri', function () {
    $s = aapSetup();
    $token = aapLogin($this, $s['owner'])['token'];

    foreach (['//evil.test/x', 'https://evil.test', '/\\evil.test', 'dashboard'] as $bad) {
        $this->withToken($token)->postJson('/api/v1/app/web', ['path' => $bad])->assertStatus(422);
    }

    $url = $this->withToken($token)->postJson('/api/v1/app/web', ['path' => '/schedules/students?q=Natan'])
        ->assertOk()->assertJsonPath('data.expires_in', 60)->json('data.url');
    $this->app['auth']->forgetGuards();

    $this->get($url)->assertRedirect(url('/schedules/students?q=Natan'));
    $this->assertAuthenticatedAs($s['owner'], 'web');

    // Dipakai lagi: tidak berlaku, kembali ke halaman login.
    auth('web')->logout();
    $this->get($url)->assertRedirect(route('login'));
    $this->assertGuest('web');
});

it('sidebar portal web tetap sama setelah daftarnya dipindah ke PortalMenu', function () {
    $s = aapSetup();

    $this->actingAs($s['teacher'])->get('/dashboard')->assertOk()
        ->assertSeeInOrder(['Pengajar', 'Jadwal Mengajar', 'Scan Absen', 'Absen Murid', 'Progres Murid'])
        ->assertDontSee('Riwayat Kehadiran');
});

it('halaman Akun aplikasi berisi isi dropdown profil web: referral, saldo, dan menu profil yang sama', function () {
    $s = aapSetup();

    $data = aapLogin($this, $s['owner']);

    expect(collect($data['profile_menu'])->pluck('label')->all())->toBe(['My Account', 'Beli Paket', 'Redeem Voucher', 'History', 'Settings', 'Panduan & Tutorial'])
        ->and($data['profile_menu'][0]['path'])->toBe(route('profile.edit', [], false))
        ->and($data['referral']['code'])->toBe($s['owner']->referralCode()->value('code'))
        ->and($data['balance'])->toBe(0)
        ->and($data['deposit_path'])->toBe(route('account.deposits.create', [], false));

    // Header web memakai daftar yang sama.
    $this->actingAs($s['owner'])->get('/dashboard')->assertOk()
        ->assertSeeInOrder(['My Account', 'Beli Paket', 'Redeem Voucher', 'History', 'Settings', 'Panduan &amp; Tutorial'], false);
});

it('halaman web yang dibuka dari aplikasi memakai tampilan khusus aplikasi (header & menu tetap ada), di browser biasa tetap seperti biasa', function () {
    $s = aapSetup();

    $this->actingAs($s['owner'])->withHeader('User-Agent', 'Mozilla/5.0 (Linux; Android 15) bizbosApp')->get('/dashboard')
        ->assertOk()->assertSee('<body class="in-app">', false)->assertSee('pe-app-sidebar', false)->assertSee('My Account');
    $this->actingAs($s['owner'])->withHeader('User-Agent', 'Mozilla/5.0 (Linux; Android 15) Chrome/140')->get('/dashboard')
        ->assertOk()->assertDontSee('in-app', false);
});

it('daftar dari aplikasi: aturan sama dengan web, langsung masuk sebagai pemilik, dan dibatasi per IP', function () {
    ReferralCode::forceCreate(['user_id' => User::factory()->create()->id, 'code' => 'TEMAN1']);
    $form = ['name' => 'Kursus Baru', 'email' => 'baru@mail.test', 'handphone' => '081234567890', 'password' => 'Rahasia#2026',
        'password_confirmation' => 'Rahasia#2026', 'terms' => true, 'referral' => 'teman1', 'device' => 'Pixel 8'];

    $this->getJson('/api/v1/app/syarat')->assertOk()->assertJsonStructure(['data' => ['name', 'html']]);

    $this->postJson('/api/v1/app/daftar', [...$form, 'terms' => false])->assertStatus(422)->assertJsonValidationErrors('terms');

    $data = $this->postJson('/api/v1/app/daftar', $form)->assertCreated()->json('data');
    $user = User::where('email', 'baru@mail.test')->firstOrFail();
    expect($user->handphone)->toBe('6281234567890')
        ->and($user->terms_accepted_at)->not->toBeNull()
        ->and($data['token'])->not->toBeEmpty()
        ->and(collect($data['roles'])->pluck('key')->all())->toBe(['owner'])
        ->and(\App\Models\Referral::where('referred_user_id', $user->id)->exists())->toBeTrue();

    // Email & nomor yang sama ditolak seperti di web.
    $this->postJson('/api/v1/app/daftar', $form)->assertStatus(422)->assertJsonValidationErrors(['email', 'handphone']);

    // Paling banyak 20 akun baru per IP per hari.
    \Illuminate\Support\Facades\RateLimiter::increment('app-register:127.0.0.1', 86400, 20);
    $this->postJson('/api/v1/app/daftar', [...$form, 'email' => 'lain@mail.test', 'handphone' => '081234567891'])->assertStatus(429);
});

it('masuk Google dari aplikasi: token dicek ke Google, akun dibuat / ditautkan dengan aturan yang sama seperti web', function () {
    config(['services.google.client_id' => 'web-client.apps.googleusercontent.com']);
    $claims = [];
    Http::preventStrayRequests();
    Http::fake(['oauth2.googleapis.com/*' => function () use (&$claims) {
        return Http::response([
            'aud' => 'web-client.apps.googleusercontent.com', 'iss' => 'https://accounts.google.com', 'sub' => 'g-123',
            'email' => 'Siswa@Gmail.com', 'email_verified' => 'true', 'name' => 'Siswa Baru', ...$claims,
        ]);
    }]);

    // Token untuk aplikasi lain ditolak.
    $claims = ['aud' => 'aplikasi-lain'];
    $this->postJson('/api/v1/app/google', ['id_token' => 'x'])->assertStatus(422);
    expect(User::where('email', 'siswa@gmail.com')->exists())->toBeFalse();

    $claims = [];
    $data = $this->postJson('/api/v1/app/google', ['id_token' => 'x', 'device' => 'Pixel 8'])->assertOk()->json('data');
    $user = User::where('email', 'siswa@gmail.com')->firstOrFail();
    expect($user->google_id)->toBe('g-123')->and($user->email_verified_at)->not->toBeNull()
        ->and($data['user']['name'])->toBe('Siswa Baru')
        ->and(collect($data['roles'])->pluck('key')->all())->toBe(['owner']);

    // Email yang sudah tertaut ke akun Google lain tidak ditimpa.
    $claims = ['sub' => 'g-999', 'email' => 'siswa@gmail.com', 'email_verified' => true];
    $this->postJson('/api/v1/app/google', ['id_token' => 'y'])->assertStatus(409);
    expect($user->fresh()->google_id)->toBe('g-123');
});

it('tim bizbos masuk aplikasi dengan menu sidebar web sesuai izinnya, login 30 hari, dan bisa membuka halaman superadmin', function () {
    $admin = User::factory()->create(['user_type' => User::TYPE_SUPERADMIN]);

    $data = aapLogin($this, $admin);
    $menu = collect($data['menus']['platform']);
    expect(collect($data['roles'])->pluck('key')->all())->toBe(['platform'])
        ->and($menu->first()['key'])->toBe('main')
        ->and($menu->firstWhere('key', 'data-user')['items'][0]['path'])->toBe(route('superadmin.users.index', [], false))
        ->and($data['menus']['owner'])->toBe([])
        ->and(now()->diffInDays($admin->tokens()->sole()->expires_at))->toBeGreaterThan(29)->toBeLessThanOrEqual(30);

    $users = route('superadmin.users.index', [], false);
    $url = $this->withToken($data['token'])->postJson('/api/v1/app/web', ['path' => $users])->assertOk()->json('data.url');
    $this->app['auth']->forgetGuards();
    $this->get($url)->assertRedirect(url($users));
    $this->assertAuthenticatedAs($admin, 'web');

    // Staff platform tanpa izin menu apa pun: hanya Dashboard, sama seperti sidebar web-nya.
    auth('web')->logout();
    $this->app['auth']->forgetGuards();
    $staff = aapLogin($this, User::factory()->create(['user_type' => User::TYPE_STAFF]));
    expect(collect($staff['menus']['platform'])->pluck('key')->all())->toBe(['main']);
});
