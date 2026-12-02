<?php

use App\Models\ProspectAgentSetting;

/*
| Agent 3 · Cari pelanggan: area Jabodetabek diutamakan (2 dari setiap 3 giliran), kota lain tetap kebagian,
| dan setiap pasangan kata kunci × area tetap muncul tepat sekali.
*/

function prospectSettingWith(array $cities): ProspectAgentSetting
{
    return (new ProspectAgentSetting)->forceFill([
        'segments' => [
            ['name' => 'Kursus musik', 'keywords' => ['kursus musik', 'les musik']],
            ['name' => 'Bimbel', 'keywords' => ['bimbel']],
        ],
        'cities' => $cities,
    ]);
}

it('mengenali seluruh area Jabodetabek sebagai prioritas', function (string $city, bool $priority) {
    expect(ProspectAgentSetting::isPriorityArea($city))->toBe($priority);
})->with([
    ['Jakarta Barat', true],
    ['Tebet, Jakarta Selatan', true],
    ['Tangerang Selatan', true],
    ['Cikarang, Bekasi', true],
    ['DEPOK', true],
    ['Bogor', true],
    ['Bandung', false],
    ['Surabaya', false],
    ['Medan', false],
]);

it('memberi 2 dari setiap 3 giliran ke Jabodetabek', function () {
    $tasks = prospectSettingWith(['Jakarta Barat', 'Bandung', 'Tangerang', 'Surabaya', 'Bekasi', 'Depok', 'Bogor'])->tasks();
    $first = array_slice($tasks, 0, 9);

    foreach (array_chunk($first, 3) as $group) {
        expect(ProspectAgentSetting::isPriorityArea($group[0]['city']))->toBeTrue()
            ->and(ProspectAgentSetting::isPriorityArea($group[1]['city']))->toBeTrue()
            ->and(ProspectAgentSetting::isPriorityArea($group[2]['city']))->toBeFalse();
    }
});

it('tetap memuat setiap pasangan kata kunci × area tepat sekali', function () {
    $cities = ['Jakarta Barat', 'Bandung', 'Tangerang', 'Surabaya', 'Bekasi'];
    $tasks = prospectSettingWith($cities)->tasks();
    $pairs = array_map(fn ($t) => $t['keyword'].'|'.$t['city'], $tasks);

    expect($tasks)->toHaveCount(3 * count($cities))
        ->and(array_unique($pairs))->toHaveCount(count($pairs));
});

it('tetap berjalan kalau semua area prioritas atau tidak ada yang prioritas', function () {
    expect(prospectSettingWith(['Jakarta Barat', 'Depok'])->tasks())->toHaveCount(6)
        ->and(prospectSettingWith(['Bandung', 'Medan'])->tasks())->toHaveCount(6);
});
