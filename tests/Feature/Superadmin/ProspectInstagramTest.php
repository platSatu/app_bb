<?php

use App\Models\Prospect;
use App\Models\ProspectAgentSetting;
use App\Models\SocialAccount;
use App\Models\User;
use App\Services\Marketing\InstagramLookup;
use App\Services\Marketing\ProspectAgent;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/*
| Agent 3 · Instagram: handle dari website, data publik lewat Business Discovery, daftar follow harian (manual),
| dan pilihan email pembuka langsung dikirim tanpa persetujuan satu per satu.
*/

function pigProspect(array $attributes = []): Prospect
{
    return tap((new Prospect())->forceFill($attributes + [
        'source' => 'agent', 'external_id' => 'open:'.Str::random(10), 'name' => 'Les Musik Nada', 'segment' => 'Kursus musik',
        'status' => 'new', 'is_closed' => false, 'score' => 80,
    ]))->save();
}

it('mengambil handle Instagram dari website dan melewati link bukan akun', function () {
    expect(InstagramLookup::handle('<a href="https://www.instagram.com/p/Cx1">post</a> <a href="https://instagram.com/Les_Musik.ID/">IG</a>'))->toBe('les_musik.id')
        ->and(InstagramLookup::handle('<a href="https://instagram.com/explore">x</a>'))->toBeNull()
        ->and(InstagramLookup::handle('tanpa instagram'))->toBeNull();
});

it('membaca pengikut & email bio lewat Business Discovery memakai akun IG bizbos', function () {
    tap((new SocialAccount())->forceFill(['platform' => 'instagram', 'external_id' => '1789', 'name' => 'bizbos', 'access_token' => 'tok', 'status' => 'connected']))->save();
    Http::fake(['graph.facebook.com/*' => Http::response(['business_discovery' => [
        'followers_count' => 820, 'media_count' => 45, 'biography' => 'Les piano & gitar. Info: Admin@NadaMusik.id',
    ], 'id' => '1789'])]);

    expect(app(InstagramLookup::class)->profile('nadamusik'))->toBe(['followers' => 820, 'media' => 45, 'email' => 'admin@nadamusik.id', 'bio' => 'Les piano & gitar. Info: Admin@NadaMusik.id', 'name' => '', 'website' => null]);
    Http::assertSent(fn ($request) => str_contains($request->url(), '/1789') && str_contains($request->url(), 'business_discovery.username%28nadamusik%29'));
});

it('tidak memanggil Meta kalau akun IG bizbos belum tersambung', function () {
    Http::fake();

    expect(app(InstagramLookup::class)->profile('nadamusik'))->toBeNull();
    Http::assertNothingSent();
});

it('daftar follow hari ini: punya IG, belum di-follow, masih Baru/Dihubungi, skor tertinggi dulu, maks 5', function () {
    pigProspect(['instagram' => 'rendah', 'score' => 50]);
    pigProspect(['instagram' => 'tinggi', 'score' => 90]);
    pigProspect(['instagram' => 'sudah', 'instagram_followed_at' => now()]);
    pigProspect(['instagram' => 'pelanggan', 'status' => 'customer']);
    pigProspect(['instagram' => null]);
    foreach (range(1, 5) as $i) {
        pigProspect(['instagram' => "lain{$i}", 'score' => 60]);
    }

    $list = Prospect::followToday();

    expect($list)->toHaveCount(5)
        ->and($list->first()->instagram)->toBe('tinggi')
        ->and($list->pluck('instagram')->all())->not->toContain('sudah', 'pelanggan', 'rendah');
});

it('email pembuka langsung disetujui kalau "kirim tanpa persetujuan" aktif', function (bool $auto, string $status) {
    $setting = ProspectAgentSetting::current();
    $setting->forceFill(['auto_approve_agent' => $auto, 'min_score' => 50])->save();
    $prospect = pigProspect(['email' => 'halo@nadamusik.id']);

    app(ProspectAgent::class)->draft($setting->fresh());

    expect($prospect->fresh()->outreach_status)->toBe($status);
})->with([[true, 'approved'], [false, 'draft']]);

it('superadmin bisa mengisi akun IG manual dan menandai sudah di-follow', function () {
    $admin = User::factory()->create(['user_type' => User::TYPE_SUPERADMIN]);
    $prospect = pigProspect();

    $this->actingAs($admin)->put(route('superadmin.tools.prospects.update', $prospect), [
        'status' => 'new', 'instagram' => 'https://www.instagram.com/NadaMusik/',
    ])->assertSessionHasNoErrors();
    expect($prospect->fresh()->instagram)->toBe('nadamusik');

    $this->actingAs($admin)->put(route('superadmin.tools.prospects.update', $prospect), ['status' => 'new', 'instagram' => 'bukan akun!'])
        ->assertSessionHasErrors('instagram');

    $this->actingAs($admin)->post(route('superadmin.tools.prospects.followed', $prospect))->assertRedirect();
    expect($prospect->fresh()->instagram_followed_at)->not->toBeNull()
        ->and(Prospect::followToday())->toHaveCount(0);
});
