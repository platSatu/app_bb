<?php

use App\Models\ContentPost;
use App\Models\SocialAccount;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/*
| Posting Baru (Tools › Konten): unggah konten sendiri sekali, lalu dijadwalkan ke beberapa akun sosmed.
| Pengirimannya sendiri tetap lewat content:publish; di sini yang diuji konten, media & jadwalnya.
*/

beforeEach(function () {
    Storage::fake('local');
    $this->superadmin = User::factory()->create(['user_type' => User::TYPE_SUPERADMIN]);
    $account = fn (string $platform) => tap((new SocialAccount())->forceFill([
        'platform' => $platform, 'external_id' => $platform.'-1', 'name' => 'bizbos', 'access_token' => 'tok', 'status' => 'connected',
    ]))->save();
    $this->instagram = $account('instagram');
    $this->facebook = $account('facebook');
    $this->youtube = $account('youtube');
});

it('carousel sendiri langsung dijadwalkan ke semua akun yang dicentang', function () {
    $this->actingAs($this->superadmin)->post(route('superadmin.tools.content.store'), [
        'format' => 'carousel',
        'files' => [UploadedFile::fake()->image('1.png', 1080, 1350), UploadedFile::fake()->image('2.png', 1080, 1350)],
        'caption' => "Banyak yang tanya, sedikit yang daftar?\nIni 2 tipsnya.",
        'hashtags' => '#bizbos #tipskursus',
        'when' => 'now',
        'accounts' => [$this->instagram->id, $this->facebook->id],
    ])->assertRedirect()->assertSessionHas('success');

    $post = ContentPost::sole();
    expect($post->status)->toBe('scheduled')
        ->and($post->title)->toBe('Banyak yang tanya, sedikit yang daftar?')
        ->and($post->hashtags)->toBe('#bizbos #tipskursus')
        ->and($post->mediaFiles())->toHaveCount(2)
        ->and($post->scheduled_at->lte(now()))->toBeTrue()
        ->and($post->publications()->pluck('platform')->sort()->values()->all())->toBe(['facebook', 'instagram']);
});

it('bisa dijadwalkan untuk nanti', function () {
    $at = now()->addDay()->setTime(19, 0);

    $this->actingAs($this->superadmin)->post(route('superadmin.tools.content.store'), [
        'format' => 'image',
        'files' => [UploadedFile::fake()->image('1.jpg', 1080, 1350)],
        'when' => 'later',
        'publish_at' => $at->format('Y-m-d\TH:i'),
        'accounts' => [$this->instagram->id],
    ])->assertRedirect()->assertSessionHas('success');

    expect(ContentPost::sole()->scheduled_at->format('Y-m-d H:i'))->toBe($at->format('Y-m-d H:i'));
});

it('akun yang tidak menerima formatnya ditolak dan tidak meninggalkan konten', function () {
    $this->actingAs($this->superadmin)->post(route('superadmin.tools.content.store'), [
        'format' => 'image',
        'files' => [UploadedFile::fake()->image('1.jpg', 1080, 1350)],
        'when' => 'now',
        'accounts' => [$this->youtube->id],
    ])->assertRedirect()->assertSessionHas('error');

    expect(ContentPost::count())->toBe(0)
        ->and(Storage::disk('local')->allFiles())->toBe([]);
});

it('halaman Posting Baru terbuka', function () {
    $this->actingAs($this->superadmin)->get(route('superadmin.tools.content.create'))
        ->assertOk()->assertSee('Pilih foto atau video')->assertSee('Posting ke');
});
