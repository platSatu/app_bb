<?php

use App\Models\Prospect;
use App\Models\SocialInboxSetting;
use App\Models\WaMessage;
use App\Services\Agent\BizbosBrain;
use App\Services\Agent\ProspectGreeter;
use App\Services\Agent\WhatsAppAgent;
use Illuminate\Support\Str;

/*
| Agent 1 · responsif sampai ke pengelola: nomor di kartu kontak terbaca, nomor pengelola yang diberikan admin/staf
| masuk antrean sebagai prospek rujukan dan disapa lebih dulu, dan Agent 1 tidak lagi bertanya "harus ke siapa".
*/

function referralSource(array $attributes = []): Prospect
{
    return tap((new Prospect())->forceFill($attributes + [
        'source' => 'import', 'external_id' => 'import:'.Str::random(10), 'name' => "Pingu's English", 'segment' => 'Kursus bahasa',
        'city' => 'Jakarta Utara', 'status' => 'contacted', 'is_closed' => false, 'score' => 80,
        'wa_number' => '62812'.random_int(10000000, 99999999), 'wa_status' => 'replied',
    ]))->save();
}

it('nomor HP di kartu kontak terbaca dari vCard maupun waid', function (array $meta, ?string $expected) {
    $card = (new WaMessage())->forceFill(['type' => 'contact', 'body' => 'Bu Winda', 'meta' => $meta]);

    expect(WhatsAppAgent::contactNumber($card))->toBe($expected);
})->with([
    'vcard TEL' => [['vcard' => "BEGIN:VCARD\nFN:Bu Winda\nTEL;type=CELL:+62 813-1536-4778\nEND:VCARD"], '6281315364778'],
    'waid' => [['contacts' => [['vcard' => 'TEL;waid=6281315364778:+62 813-1536-4778']]], '6281315364778'],
    'nomor 08 biasa' => [['phone' => '081315364778'], '6281315364778'],
    'tanpa nomor' => [['displayName' => 'Bu Winda'], null],
]);

it('nomor pengelola masuk antrean sebagai rujukan, sekali saja, dan disapa sebelum antrean biasa', function () {
    $greeter = app(ProspectGreeter::class);
    $from = referralSource();
    $regular = tap((new Prospect())->forceFill([
        'source' => 'import', 'external_id' => 'import:'.Str::random(10), 'name' => 'Bimbel Biasa', 'segment' => 'Bimbel',
        'status' => 'new', 'is_closed' => false, 'score' => 99, 'whatsapp' => '628121111222',
    ]))->save();
    $greeter->queue([$regular->getKey()]);

    $referral = $greeter->queueReferral($from, 'Bu Winda, Team Leader, 081315364778', '6281315364778');

    expect($referral)->not->toBeNull()
        ->and($referral->source)->toBe('referral')
        ->and($referral->owner_name)->toBe('Bu Winda')
        ->and($referral->wa_status)->toBe('queued')
        ->and($referral->name)->toBe("Pingu's English")
        ->and($greeter->queueReferral($from, 'Bu Winda', '6281315364778'))->toBeNull() // tidak dobel
        ->and($greeter->queueReferral($from, 'diri sendiri', $from->wa_number))->toBeNull();

    $next = (fn () => $this->nextCandidate(SocialInboxSetting::current()))->call($greeter);

    expect($next[0]->getKey())->toBe($referral->getKey())->and($next[1])->toBeFalse();
});

it('Agent 1 tahu sedang bicara dengan pengelola rujukan, jadi tidak bertanya lagi harus ke siapa', function () {
    $prompt = app(BizbosBrain::class)->dynamic(SocialInboxSetting::current(), ['prospect' => [
        'name' => "Pingu's English", 'referral' => true, 'source' => "diberikan oleh admin/staf Pingu's English", 'owner' => 'Bu Winda',
    ]]);

    expect($prompt)->toContain('PENGELOLA yang ditunjuk', 'Bu Winda', "admin/staf Pingu's English");
});

it('orang yang chat duluan dilayani sebagai CS, bukan ditanya siapa pemiliknya', function () {
    $brain = app(BizbosBrain::class);
    $setting = SocialInboxSetting::current();

    $customer = $brain->dynamic($setting, ['channel' => 'WhatsApp', 'kind' => 'dm']);
    $prospect = $brain->dynamic($setting, ['channel' => 'WhatsApp', 'kind' => 'dm', 'prospect' => ['name' => 'Bimbel Cerdas']]);

    expect($customer)->toContain('berperan sebagai CS', 'apakah ada yang bisa kami bantu')
        ->and($prospect)->not->toContain('berperan sebagai CS')
        ->and($prospect)->toContain('calon pelanggan');
});

it('masalah saldo: minta maaf dan minta data dulu, tetap diserahkan ke admin', function () {
    $client = Mockery::mock(\App\Services\Ai\AiClient::class);
    $client->shouldReceive('chatCached')->andReturn(
        'Mohon maaf atas kendalanya, Kak 🙏 Biasanya saldo masuk otomatis beberapa menit setelah pembayaran berhasil. '
        .'Boleh dibantu kirimkan email akun, nominal, waktu bayar, dan bukti bayarnya? [ADMIN]'
    );
    $brain = Mockery::mock(BizbosBrain::class, [app(\App\Services\Agent\BizbosKnowledge::class)])->makePartial();
    $brain->shouldReceive('client')->andReturn($client);

    $result = $brain->answer([['role' => 'user', 'content' => 'saldo saya kenapa belum masuk']], ['channel' => 'WhatsApp', 'kind' => 'dm']);

    expect($result['handoff'])->toBeTrue()
        ->and($result['text'])->toStartWith('Mohon maaf atas kendalanya')
        ->and($result['text'])->not->toContain('[ADMIN]');
});

it('penanda admin tanpa teks tetap memakai kalimat baku', function () {
    $client = Mockery::mock(\App\Services\Ai\AiClient::class);
    $client->shouldReceive('chatCached')->andReturn('[ADMIN]');
    $brain = Mockery::mock(BizbosBrain::class, [app(\App\Services\Agent\BizbosKnowledge::class)])->makePartial();
    $brain->shouldReceive('client')->andReturn($client);

    $result = $brain->answer([['role' => 'user', 'content' => 'saya mau bicara dengan orang']], ['channel' => 'WhatsApp', 'kind' => 'dm']);

    expect($result['handoff'])->toBeTrue()->and($result['text'])->toBeNull();
});

it('tidak menyebut AI tanpa ditanya, dan orang yang mencari seseorang diberi jalan ke admin', function () {
    $brain = app(BizbosBrain::class);
    $setting = SocialInboxSetting::current();

    expect($brain->stable($setting))->toContain('Kalau tidak ditanya, jangan menyebut dirimu AI')
        ->and($brain->dynamic($setting, ['channel' => 'WhatsApp', 'kind' => 'dm']))->toContain('mencari orang tertentu', '[ADMIN]');
});

it('sapaan prospek prioritas: perkenalan hangat, tanpa mengaku pernah berkunjung', function () {
    $greeter = app(ProspectGreeter::class);
    $prospect = referralSource(['wa_priority' => true, 'owner_name' => 'Pak Irwan']);

    // Tanpa penyedia AI di test, kalimat cadangan yang dipakai.
    $text = (fn () => $this->compose($prospect, false))->call($greeter);

    expect($text)->toContain('Pak Irwan, perkenalkan saya dari aplikasi bizbos')
        ->not->toContain('mampir')->not->toContain('berkunjung')->not->toContain('?');
});

it('"nanti saya pertimbangkan": penanda dibaca, tanggal tindak lanjut 3 hari kerja pukul 10.00, masukan ikut terbaca', function () {
    $client = Mockery::mock(\App\Services\Ai\AiClient::class);
    $client->shouldReceive('chatCached')->andReturn('Baik Pak, terima kasih atas masukannya 🙏 [MASUKAN: biaya belum masuk anggaran] [MENOLAK]',
        'Baik Pak, silakan dipertimbangkan. Beberapa hari lagi saya hubungi kembali 🙏 [PERTIMBANGKAN: 2027-01-20]');
    $brain = Mockery::mock(BizbosBrain::class, [app(\App\Services\Agent\BizbosKnowledge::class)])->makePartial();
    $brain->shouldReceive('client')->andReturn($client);
    $context = ['channel' => 'WhatsApp', 'kind' => 'dm', 'prospect' => ['name' => 'Bimbel Cerdas']];

    $survey = $brain->answer([['role' => 'user', 'content' => 'biayanya belum masuk anggaran']], $context);
    $later = $brain->answer([['role' => 'user', 'content' => 'nanti saya pertimbangkan dulu ya, minggu depan saja']], $context);

    expect($survey['feedback'])->toBe('biaya belum masuk anggaran')->and($survey['declined'])->toBeTrue()
        ->and($survey['text'])->not->toContain('[MASUKAN')
        ->and($later['consider'])->toBeTrue()->and($later['recheck_on'])->toBe('2027-01-20')
        ->and($later['text'])->not->toContain('[PERTIMBANGKAN');

    $this->travelTo(\Illuminate\Support\Carbon::parse('2027-01-08 14:00')); // Jumat
    $at = (fn () => $this->recheckAt(null))->call(app(WhatsAppAgent::class));

    expect($at->format('Y-m-d H:i'))->toBe('2027-01-13 10:00'); // Rabu: 3 hari kerja, lewati Sabtu-Minggu
});

it('penyaring kata: hanya keamanan & hukum yang langsung ke admin', function (string $text, bool $toAdmin) {
    expect(WhatsAppAgent::isSensitive($text))->toBe($toAdmin);
})->with([
    'raport / laporan perkembangan' => ['boleh dijelaskan laporan perkembangan belajar murid?', false],
    'batal les' => ['kalau batal les bagaimana ya kak', false],
    'kursus hukum' => ['ini les privat hukum', false],
    'kecewa' => ['saya agak kecewa, tagihannya belum terkirim', false],
    'lapor polisi' => ['saya mau lapor polisi', true],
    'melaporkan' => ['akan saya laporkan', true],
    'refund' => ['saya minta refund', true],
    'otp' => ['kode OTP nya berapa', true],
    'rekening' => ['ini nomor rekening saya', true],
]);

it('info yang belum ada: tetap dijawab dan dicatat untuk dikonfirmasi, tidak diserahkan ke admin', function () {
    $client = Mockery::mock(\App\Services\Ai\AiClient::class);
    $client->shouldReceive('chatCached')->andReturn(
        'Bisa, Kak, kelas privat dan grup bisa diatur. Untuk raport izin saya konfirmasikan dulu ke tim kami ya 🙏 [KONFIRMASI: fitur raport murid]'
    );
    $brain = Mockery::mock(BizbosBrain::class, [app(\App\Services\Agent\BizbosKnowledge::class)])->makePartial();
    $brain->shouldReceive('client')->andReturn($client);

    $result = $brain->answer([['role' => 'user', 'content' => 'ada kelas privat dan raport?']], ['channel' => 'WhatsApp', 'kind' => 'dm']);

    expect($result['handoff'])->toBeFalse()
        ->and($result['confirm'])->toBe('fitur raport murid')
        ->and($result['text'])->toStartWith('Bisa, Kak')->not->toContain('[KONFIRMASI')
        ->and($brain->stable(SocialInboxSetting::current()))->toContain('11. JAWAB JUJUR', 'jangan menjanjikan fitur atau tanggal rilis');
});

it('balasan penutup pendek tidak perlu dikirim ke AI', function (string $text, bool $closing) {
    expect(WhatsAppAgent::isClosingAck($text))->toBe($closing);
})->with([
    ['Ok', true], ['oke kak 🙏', true], ['terima kasih banyak kak', true], ['👍', true], ['Siap', true],
    ['ok tapi harganya berapa', false], ['boleh', false], ['kak', false], ['Ok ka. Ini di.install ya', false],
]);

it('nomor pengelola dengan spasi setelah +62 tetap terbaca', function () {
    $prospect = referralSource();
    $number = (fn () => $this->picNumber(new \App\Models\WaChat(), $prospect, 'Bapak Kris, pengelola, +62 817-7911-0011'))->call(app(WhatsAppAgent::class));

    expect($number)->toBe('6281779110011');
});

it('aturan prospek yang tetap ikut di-cache, data prospek tetap per percakapan', function () {
    $brain = app(BizbosBrain::class);
    $setting = SocialInboxSetting::current();
    $dynamic = $brain->dynamic($setting, ['channel' => 'WhatsApp', 'kind' => 'dm', 'prospect' => ['name' => 'Bimbel Cerdas']]);

    expect($brain->stable($setting))->toContain('ATURAN PROSPEK', '[PERTIMBANGKAN]', 'TINDAK LANJUT')
        ->and($dynamic)->toContain('Bimbel Cerdas', 'calon pelanggan')->not->toContain('TINDAK LANJUT');
});
