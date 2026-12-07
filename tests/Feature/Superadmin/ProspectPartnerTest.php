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
