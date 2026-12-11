<?php

use App\Models\Prospect;
use App\Models\SocialInboxSetting;
use App\Services\Agent\BizbosBrain;
use App\Services\Agent\ProspectGreeter;
use Illuminate\Support\Str;

/*
| Agent 1 · kenalan (prioritas) disapa paling dulu dengan sapaan akrab; hanya tempat kursus yang disapa; konteks prospek
| berisi data & penanda saja (gaya dan alur dari Arahan gaya admin).
*/

function greetProspect(array $attributes = []): Prospect
{
    return tap((new Prospect())->forceFill($attributes + [
        'source' => 'import', 'external_id' => 'import:'.Str::random(10), 'name' => 'Les Piano Nada', 'segment' => 'Kursus musik',
        'status' => 'new', 'is_closed' => false, 'score' => 50, 'whatsapp' => '62812'.random_int(10000000, 99999999),
    ]))->save();
}

it('kenalan yang ditandai prioritas berada paling atas antrean sapa', function () {
    $greeter = app(ProspectGreeter::class);
    $high = greetProspect(['score' => 95]);
    $known = greetProspect(['score' => 10]);

    $greeter->queue([$high->getKey()]);
    $result = $greeter->queue([$known->getKey()], priority: true);

    expect($result['queued'])->toBe(1)
        ->and($known->fresh()->wa_priority)->toBeTrue()
        ->and($greeter->plan(SocialInboxSetting::current())['queued']->first()->getKey())->toBe($known->getKey());
});

it('prospek yang sudah di antrean biasa bisa dinaikkan jadi prioritas', function () {
    $greeter = app(ProspectGreeter::class);
    $prospect = greetProspect();
    $greeter->queue([$prospect->getKey()]);

    expect($greeter->queue([$prospect->getKey()], priority: true)['queued'])->toBe(1)
        ->and($prospect->fresh()->wa_priority)->toBeTrue();
});

it('konteks prospek hanya data & penanda; gaya dan alur ikut Arahan gaya admin', function () {
    $brain = app(BizbosBrain::class);
    $setting = SocialInboxSetting::current();
    $stranger = $brain->dynamic($setting, ['prospect' => ['name' => 'Les Piano Nada', 'segment' => 'Kursus musik', 'category' => 'Sekolah musik',
        'source' => 'Google Maps', 'owner' => 'Bu Rina']]);
    $known = $brain->dynamic($setting, ['prospect' => ['name' => 'Les Piano Nada', 'segment' => 'Kursus musik', 'known' => true]]);

    // Data prospek per percakapan; aturan penanda & tawaran ada di bagian tetap (stable) supaya ikut di-cache.
    expect($stranger)->toContain('ARAHAN GAYA DARI ADMIN', 'Sekolah musik', 'Google Maps', 'Bu Rina', 'ATURAN PROSPEK')
        ->not->toContain('Balasan kedua', 'SETIAP balasan harus diakhiri')
        ->and($brain->stable($setting))->toContain('[PJ:', BizbosBrain::INTERESTED, BizbosBrain::DECLINED, 'kartu kontak')
        ->and($known)->toContain('PRIORITAS')->not->toContain('pernah berkunjung ke usahanya')
        ->and($stranger)->not->toContain('PRIORITAS')
        // Aturan diam berlaku untuk semua chat (juga prospek yang sudah menolak), bukan hanya konteks prospek.
        ->and($brain->stable($setting))->toContain(BizbosBrain::SILENT, 'baik kak');
});

it('antrean sapa hanya tempat kursus; prospek segmen Mitra tetap di antrean tapi tidak disapa', function () {
    $greeter = app(ProspectGreeter::class);
    $course = greetProspect(['score' => 10]);
    $partner = greetProspect(['score' => 99, 'name' => 'Toko Musik Nada', 'segment' => 'Mitra Toko alat musik']);
    $greeter->queue([$course->getKey(), $partner->getKey()]);

    $queued = $greeter->plan(SocialInboxSetting::current())['queued']->map->getKey()->all();

    expect($queued)->toContain($course->getKey())->not->toContain($partner->getKey())
        ->and($partner->fresh()->wa_status)->toBe('queued');
});

it('formulir otomatis dari bot tempat les tidak dijawab agent', function () {
    $form = "Halo, selamat datang 😊\nMohon terlebih dahulu untuk mengisi catatan kunjungan dengan lengkap dan tidak merubah format.\n\nNama Orang Tua :\nNama Anak :\nKelas :";

    expect(App\Services\Agent\WhatsAppAgent::looksAutomated($form))->toBeTrue()
        ->and(App\Services\Agent\WhatsAppAgent::looksAutomated("Nama Orang Tua :\nNama Anak :\nAsal Sekolah :\nKelas :"))->toBeTrue()
        ->and(App\Services\Agent\WhatsAppAgent::looksAutomated('Iya betul kak, ini Bimbel Monggo. Ada apa ya?'))->toBeFalse();
});

it('sambutan otomatis "ada yang bisa kami bantu" dijawab, menu & formulir tidak', function () {
    $agent = App\Services\Agent\WhatsAppAgent::class;

    expect($agent::looksWelcome('Terima kasih telah menghubungi Bimbel Smart Learning Jatiluhur. Silakan beri tahu apa yang dapat kami bantu.'))->toBeTrue()
        ->and($agent::looksWelcome("Terima kasih telah menghubungi kami. Ketik angka:\n1. Info\n2. Biaya\n3. Admin"))->toBeFalse()
        ->and($agent::looksWelcome("Terima kasih telah menghubungi kami, mohon mengisi:\nNama :\nKelas :\nAlamat :"))->toBeFalse();
});
