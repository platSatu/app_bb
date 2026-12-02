<?php

use App\Models\ProspectAgentSetting;
use App\Models\SocialInboxSetting;
use App\Services\Agent\BizbosBrain;

/*
| Agent 3 & Agent 1 · calon MITRA: segmen bernama "Mitra ..." dicari dalam satu giliran bersama (calon pelanggan tetap
| mayoritas), punya template email sendiri, dan Agent 1 mengajak kerja sama referral, bukan menawarkan bizbos.
*/

it('mengenali segmen mitra dari awalan namanya', function () {
    expect(ProspectAgentSetting::isPartner('Mitra Toko alat musik'))->toBeTrue()
        ->and(ProspectAgentSetting::isPartner('mitra studio musik'))->toBeTrue()
        ->and(ProspectAgentSetting::isPartner('Kursus musik'))->toBeFalse()
        ->and(ProspectAgentSetting::isPartner(null))->toBeFalse();
});

it('semua segmen mitra berbagi satu giliran pencarian', function () {
    $setting = ProspectAgentSetting::current();
    $setting->forceFill(['cities' => ['Jakarta Selatan'], 'segments' => [
        ['name' => 'Kursus musik', 'keywords' => ['les piano', 'les gitar']],
        ['name' => 'Bimbel', 'keywords' => ['bimbel', 'bimbingan belajar']],
        ['name' => 'Kursus bahasa', 'keywords' => ['kursus inggris', 'kursus mandarin']],
        ['name' => 'Mitra Toko alat musik', 'keywords' => ['toko alat musik', 'toko piano']],
        ['name' => 'Mitra Studio musik', 'keywords' => ['studio musik', 'rental studio band']],
    ]])->save();

    $first = collect($setting->fresh()->tasks())->take(8)->pluck('segment');

    expect($first->filter(fn ($s) => ProspectAgentSetting::isPartner($s))->count())->toBe(2)
        ->and($first->take(4)->filter(fn ($s) => ProspectAgentSetting::isPartner($s))->values()->all())->toBe(['Mitra Toko alat musik'])
        ->and($first->slice(4, 4)->filter(fn ($s) => ProspectAgentSetting::isPartner($s))->values()->all())->toBe(['Mitra Studio musik']);
});

it('segmen mitra tanpa template memakai template ajakan kerja sama', function () {
    $setting = ProspectAgentSetting::current();

    expect($setting->template('Mitra Toko alat musik'))->toBe(ProspectAgentSetting::DEFAULT_PARTNER_TEMPLATE)
        ->and($setting->template('Kursus musik'))->toBe(ProspectAgentSetting::DEFAULT_TEMPLATE)
        ->and(ProspectAgentSetting::DEFAULT_PARTNER_TEMPLATE['body'])->toContain(ProspectAgentSetting::PARTNER_COMMISSION.'%');
});

it('Agent 1 mengajak kerja sama referral ke calon mitra, menawarkan bizbos ke calon pelanggan', function () {
    $brain = app(BizbosBrain::class);
    $setting = SocialInboxSetting::current();
    $partner = $brain->dynamic($setting, ['prospect' => ['name' => 'Toko Musik Nada', 'segment' => 'Mitra Studio musik']]);
    $customer = $brain->dynamic($setting, ['prospect' => ['name' => 'Les Piano Nada', 'segment' => 'Kursus musik']]);

    expect($partner)->toContain('calon MITRA', ProspectAgentSetting::PARTNER_COMMISSION.'%', '@bizbos.id', 'booking')
        ->and($customer)->toContain('calon pengguna')->not->toContain('calon MITRA');
});
