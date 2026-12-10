<?php

use App\Models\Prospect;
use App\Models\WaChat;
use App\Services\Agent\OwnerAlert;
use App\Services\Agent\ProspectGreeter;
use Illuminate\Support\Str;

/*
| Kabar ke WhatsApp pemilik bizbos: prospek tertarik, error aplikasi (sekali per jam untuk error yang sama),
| dan laporan rutin per jam. Pengiriman (send) dipalsukan; yang diuji isi & kapan kabar dikirim.
*/

function ownerAlertMock(): OwnerAlert|Mockery\MockInterface
{
    return Mockery::mock(OwnerAlert::class, [app(ProspectGreeter::class)])->makePartial();
}

it('error yang sama dikabarkan sekali per jam walau angkanya berbeda', function () {
    $alert = ownerAlertMock();
    $alert->shouldReceive('send')->once()->withArgs(fn (string $text) => str_contains($text, 'bizbos error') && str_contains($text, "Unknown column 'progress'"))->andReturnTrue();

    $alert->error(new RuntimeException("Unknown column 'progress' (id 12)"));
    $alert->error(new RuntimeException("Unknown column 'progress' (id 99)"));
});

it('error yang berbeda tetap dikabarkan masing-masing', function () {
    $alert = ownerAlertMock();
    $alert->shouldReceive('send')->twice()->andReturnTrue();

    $alert->error(new RuntimeException('Gagal A'));
    $alert->error(new LogicException('Gagal B'));
});

it('kabar prospek tertarik berisi nama usaha, pesan mereka, balasan agent & link chat', function () {
    $alert = ownerAlertMock();
    $alert->shouldReceive('send')->once()->withArgs(fn (string $text) => str_contains($text, 'Prospek tertarik: House Of Jneiro (Jepara)')
        && str_contains($text, 'tp ketemunya gmn') && str_contains($text, 'lewat Zoom') && str_contains($text, '?chat='))->andReturnTrue();

    $prospect = (new Prospect())->forceFill(['name' => 'House Of Jneiro', 'city' => 'Jepara']);
    $chat = (new WaChat())->forceFill(['id' => (string) Str::uuid(), 'device_id' => (string) Str::uuid()]);

    expect($alert->interested($prospect, $chat, 'tp ketemunya gmn', 'Kita ngobrol lewat Zoom dulu ya, Kak'))->toBeTrue();
});

it('laporan per jam memuat kondisi sistem dan prospek hari ini', function () {
    $make = fn (array $attributes) => tap((new Prospect())->forceFill($attributes + [
        'source' => 'import', 'external_id' => 'import:'.Str::random(10), 'name' => 'Les Piano Nada', 'segment' => 'Kursus musik',
        'status' => 'new', 'is_closed' => false, 'score' => 50, 'whatsapp' => '62812'.random_int(10000000, 99999999),
    ]))->save();

    $make(['wa_status' => 'greeted', 'wa_greeted_at' => now()]);
    $make(['wa_status' => 'interested', 'wa_greeted_at' => now(), 'wa_replied_at' => now()]);
    $make(['wa_status' => 'rejected', 'wa_greeted_at' => now()->subDays(2), 'wa_replied_at' => now()->subDays(2)]);

    $alert = ownerAlertMock();
    $alert->shouldReceive('send')->once()->withArgs(fn (string $text) => str_contains($text, '*Sistem (1 jam terakhir)*')
        && str_contains($text, "👋 Disapa: 2\n💬 Membalas: 1\n🔥 Tertarik: 1\n🙅 Menolak: 0"))->andReturnTrue();

    expect($alert->hourly())->toBeTrue();
});
