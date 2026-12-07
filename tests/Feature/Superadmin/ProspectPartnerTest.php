<?php

use App\Models\ProspectAgentSetting;
use App\Models\SocialInboxSetting;
use App\Services\Agent\BizbosBrain;

/*
| Agent 3 & Agent 1 · fokus tempat kursus: segmen bernama "Mitra ..." tidak dicari dan tidak disapa lagi (prospek lama
| tetap tersimpan, template email mitra tetap ada untuk data lama).
*/

it('mengenali segmen mitra dari awalan namanya', function () {
    expect(ProspectAgentSetting::isPartner('Mitra Toko alat musik'))->toBeTrue()
        ->and(ProspectAgentSetting::isPartner('mitra studio musik'))->toBeTrue()
        ->and(ProspectAgentSetting::isPartner('Kursus musik'))->toBeFalse()
        ->and(ProspectAgentSetting::isPartner(null))->toBeFalse();
});

it('segmen mitra tidak dicari lagi: fokus tempat kursus', function () {
    $setting = ProspectAgentSetting::current();
    $setting->forceFill(['cities' => ['Jakarta Selatan'], 'segments' => [
        ['name' => 'Kursus musik', 'keywords' => ['les piano', 'les gitar']],
        ['name' => 'Bimbel', 'keywords' => ['bimbel']],
        ['name' => 'Mitra Toko alat musik', 'keywords' => ['toko alat musik', 'toko piano']],
        ['name' => 'Mitra Studio musik', 'keywords' => ['studio musik']],
    ]])->save();

    $segments = collect($setting->fresh()->tasks())->pluck('segment')->unique()->sort()->values()->all();

    expect($segments)->toBe(['Bimbel', 'Kursus musik'])
        ->and(collect(ProspectAgentSetting::DEFAULT_SEGMENTS)->pluck('name')->filter(fn ($n) => ProspectAgentSetting::isPartner($n))->all())->toBe([]);
});

it('segmen mitra tanpa template memakai template ajakan kerja sama', function () {
    $setting = ProspectAgentSetting::current();

    expect($setting->template('Mitra Toko alat musik'))->toBe(ProspectAgentSetting::DEFAULT_PARTNER_TEMPLATE)
        ->and($setting->template('Kursus musik'))->toBe(ProspectAgentSetting::DEFAULT_TEMPLATE)
        ->and(ProspectAgentSetting::DEFAULT_PARTNER_TEMPLATE['body'])->toContain(ProspectAgentSetting::PARTNER_COMMISSION.'%');
});

it('Agent 1 tidak lagi memakai naskah ajakan mitra', function () {
    $prompt = app(BizbosBrain::class)->dynamic(SocialInboxSetting::current(), ['prospect' => ['name' => 'Toko Musik Nada', 'segment' => 'Mitra Studio musik']]);

    expect($prompt)->not->toContain('calon MITRA', '@bizbos.id');
});

it('Agent 3 hanya menyimpan tempat kursus: toko, studio, kampus, sekolah formal & kegiatan keagamaan dibuang', function (string $name, ?string $category, bool $dropped) {
    expect(ProspectAgentSetting::notCourse($name, $category))->toBe($dropped);
})->with([
    ['Toko Musik Nada', 'Musical instrument store', true],
    ['Pro Musik Studio', 'Recording studio', true],
    ['AlbumBaru.Com | Info Musik Terbaru', 'Media company', true],
    ['Digital Musik Audio Manufacturing Indonesia', 'Manufacturer', true],
    ['Prodi Pendidikan Bahasa Inggris FKIP Unismuh Makassar', 'College university', true],
    ['SMK IPTEK Jakarta', 'Tutoring service', true],
    ["Majlis ta'lim maslakul iman", 'Tutoring service', true],
    ['Studio Mandarin', 'Tutoring service', false],
    ['Les matematika SD SMP SMA', 'Tutoring service', false],
    ['Lembaga Bimbingan Belajar Nurul Fikri', 'College university', false],
    ['Yamaha Music School', 'Music school', false],
    ['Purwacaraka Tomang', 'Campus building', false],
    ['Purwacaraka Music Studio', 'Music venue', false],
    ['Studio Musik Staircaze', 'Music production', true],
    ['Nuansa Musik', 'Musical instrument store', true],
]);
