<?php

use App\Models\SocialInboxSetting;
use App\Services\Agent\BizbosBrain;
use App\Services\Agent\WhatsAppAgent;

/*
| Agent 1 · pesan otomatis dari tempat kursus (evaluasi 11/12): janji "akan segera kami balas / di jam operasional"
| ditunggu sampai orangnya membalas, sambutan yang mengundang tetap dibalas perkenalan, dan pesan orang biasa tetap dijawab.
| "Kami tanyakan ke bagian keuangan dulu" = sedang menimbang, jadi ikut ditindaklanjuti sekali.
*/

it('membedakan pesan otomatis, sambutan yang mengundang, dan pesan orangnya', function (string $text, bool $automated, bool $welcome) {
    expect(WhatsAppAgent::looksAutomated($text))->toBe($automated)
        ->and(WhatsAppAgent::looksWelcome($text))->toBe($welcome);
})->with([
    'janji dibalas tim (Mentari)' => ['Hello! Terima kasih telah menghubungi Mentari Academy. Tim kami akan segera menanggapi pesan Anda.', true, false],
    'dibalas di jam operasional' => ['Terimakasih telah menghubungi Fantastic Genius. Chat kamu akan segera kami respon di jam operasional les 🙏🏻', true, false],
    'akan segera membalas + formulir' => ['Halo, salam hangat dari Privat Nusantara👋 Kami akan segera membalas pesan ini, Boleh dibantu untuk informasi berikut : -', true, false],
    'sambutan mengundang' => ['Terima kasih telah menghubungi Fantastic Genius Nurkim, silakan beri tahu apa yang bisa kami bantu 🙏', true, true],
    'orangnya: tanya keuangan dulu' => ['Kami tanyakan kebagian keuangan kami dulu ya kak🙏🏻', false, false],
    'orangnya: membenarkan' => ['iya betul kak', false, false],
    'orangnya: jam buka' => ['Kami buka jam kerja 09.00 sampai 17.00 kak', false, false],
]);

it('menunggu persetujuan pihak lain ditandai sedang menimbang, jadi ditindaklanjuti sekali', function () {
    expect(app(BizbosBrain::class)->stable(SocialInboxSetting::current()))
        ->toContain('[PERTIMBANGKAN]', 'persetujuan pihak lain (pemilik, bagian keuangan, kantor pusat)');
});

it('penutup "sama-sama" dianggap selesai tanpa AI, pertanyaan tetap dijawab', function (string $text, bool $closing) {
    expect(WhatsAppAgent::isClosingAck($text))->toBe($closing);
})->with([
    'LIA 11/12' => ['Baik, sama-sama kak🙏', true],
    'sama-sama' => ['sama-sama kak', true],
    'sama2' => ['sama2 ya kak', true],
    'terima kasih kembali' => ['terima kasih kembali kak 🙏', true],
    'gabungan' => ['ok siap kak', true],
    'bukan penutup' => ['sama saja kak', false],
    'masih berlanjut' => ['baik, nanti saya kabari', false],
]);
