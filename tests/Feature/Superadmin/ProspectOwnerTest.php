<?php

use App\Models\Prospect;
use App\Models\SocialAccount;
use App\Services\Marketing\InstagramLookup;
use App\Services\Marketing\OwnerFinder;
use App\Services\Marketing\ProspectAgent;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/*
| Agent 3 · Pemilik tempat les: nama & akun IG pemilik dari website / halaman "Tentang Kami" / bio Instagram usaha.
| Prospek lama dicari sekali, isian manual tidak tertimpa.
*/

function ownerProspect(array $attributes = []): Prospect
{
    return tap((new Prospect())->forceFill($attributes + [
        'source' => 'agent', 'external_id' => 'open:'.Str::random(10), 'name' => 'Les Piano Nada', 'segment' => 'Kursus musik',
        'status' => 'new', 'is_closed' => false, 'score' => 80,
    ]))->save();
}

function ownerIgConnected(string $bio): void
{
    tap((new SocialAccount())->forceFill(['platform' => 'instagram', 'external_id' => '1789', 'name' => 'bizbos', 'access_token' => 'tok', 'status' => 'connected']))->save();
    Http::fake(['graph.facebook.com/*' => Http::response(['business_discovery' => ['followers_count' => 300, 'media_count' => 12, 'biography' => $bio]])]);
}

it('mengenali nama pemilik dari teks website, melewati kata nama usaha', function (string $html, ?string $name) {
    expect(OwnerFinder::name(OwnerFinder::text($html), 'Les Musik Nada'))->toBe($name);
})->with([
    ['<p>Founder: <b>Andreas Wijaya</b></p>', 'Andreas Wijaya'],
    ['<h3>Pendiri Les Musik Nada</h3><p>Ibu Maria Santoso</p>', 'Maria Santoso'],
    ['Kursus ini didirikan oleh Bapak Hendra Gunawan pada tahun 2010.', 'Bapak Hendra Gunawan'],
    ['Owner &amp; Founder - Sarah Tan', 'Sarah Tan'],
    ['Hubungi owner kami lewat WhatsApp', null],
    ['Pendiri Kursus Bahasa Mandarin Indonesia', null],
]);

it('mengenali akun IG pemilik dan link halaman Tentang Kami di situs yang sama', function () {
    expect(OwnerFinder::instagram('Les piano anak. Owner: @Maria.Piano.'))->toBe('maria.piano')
        ->and(OwnerFinder::aboutLink('<a href="/tentang-kami">Tentang Kami</a>', 'https://nada.id'))->toBe('https://nada.id/tentang-kami')
        ->and(OwnerFinder::aboutLink('<a href="https://facebook.com/about">About</a>', 'https://nada.id'))->toBeNull();
});

it('prospek lama: pemilik diambil dari bio Instagram usaha, tiap prospek dicari sekali', function () {
    ownerIgConnected('Les piano anak. Owner: @maria.piano | Ibu Maria Santoso');
    $prospect = ownerProspect(['instagram' => 'nadapiano']);

    app(ProspectAgent::class)->findOwners();
    $prospect->refresh();

    expect($prospect->owner_name)->toBe('Ibu Maria Santoso')
        ->and($prospect->owner_instagram)->toBe('maria.piano')
        ->and($prospect->owner_source)->toBe('instagram')
        ->and($prospect->instagram_followers)->toBe(300)
        ->and($prospect->owner_checked_at)->not->toBeNull();

    app(ProspectAgent::class)->findOwners();
    Http::assertSentCount(1);
});

it('tidak menimpa nama pemilik yang diisi manual', function () {
    ownerIgConnected('Owner: @maria.piano | Ibu Maria Santoso');
    $prospect = ownerProspect(['instagram' => 'nadapiano', 'owner_name' => 'Pak Yohanes', 'owner_source' => 'manual']);

    app(ProspectAgent::class)->findOwners();
    $prospect->refresh();

    expect($prospect->owner_name)->toBe('Pak Yohanes')
        ->and($prospect->owner_instagram)->toBe('maria.piano')
        ->and($prospect->owner_checked_at)->not->toBeNull();
});

it('menebak akun IG dari nama usaha dan hanya menerima yang kotanya cocok', function () {
    tap((new SocialAccount())->forceFill(['platform' => 'instagram', 'external_id' => '1789', 'name' => 'bizbos', 'access_token' => 'tok', 'status' => 'connected']))->save();
    Http::fake(fn ($request) => str_contains($request->url(), 'username%28sekolah_musik_y2k%29')
        ? Http::response(['business_discovery' => ['followers_count' => 640, 'media_count' => 80, 'biography' => 'Les piano & gitar di Bekasi', 'name' => 'Sekolah Musik Y2K']])
        : Http::response(['error' => ['message' => 'Invalid user id']], 400));
    $lookup = app(InstagramLookup::class);

    expect($lookup->guess('Sekolah Musik Y2K', 'Bekasi Kota', null))->toBe('sekolah_musik_y2k')
        ->and($lookup->guess('Sekolah Musik Y2K', 'Bandung', null))->toBeNull();
});

it('website yang berupa link Instagram langsung dipakai sebagai akun IG, tanpa membuka instagram.com', function () {
    ownerIgConnected('English course di Jakarta Utara');
    $prospect = ownerProspect(['website' => 'https://www.instagram.com/elevate.advancedenglish/', 'city' => 'Jakarta Utara']);

    app(ProspectAgent::class)->findOwners();

    expect($prospect->fresh()->instagram)->toBe('elevate.advancedenglish')
        ->and($prospect->fresh()->instagram_followers)->toBe(300);
    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'instagram.com'));
});
