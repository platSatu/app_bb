<?php

use App\Models\ScheduleAttendance;
use App\Models\ScheduleSession;
use App\Models\ScheduleTeacher;
use App\Models\User;
use App\Models\WaDevice;
use App\Models\WaScheduleConversation;
use App\Services\Schedule\ScheduleSessionService;
use App\Services\WhatsApp\Schedule\TeacherBot;
use App\Services\WhatsApp\WaGateway;

/**
 * Chatbot WhatsApp Jadwal: tindak lanjut kalau tidak dijawab. Murid diam (pengingat kedua, tanda di rekap, daftar
 * untuk admin, kabar alpa), pengajar lupa absen (link lokasi, tangga pengingat maks 3x, admin dikabari, persetujuan
 * admin), dan satu aturan absen untuk portal. Helper bersama di ScheduleBotHelpers.php.
 * Titik lokasi branch: Monas (-6.1753924, 106.8271528).
 */
const SWF_TEACHER = '6281300000005';
const SWF_LAT = -6.1753924;
const SWF_LNG = 106.8271528;

require_once __DIR__.'/ScheduleBotHelpers.php';

beforeEach(function () {
    $this->sent = [];
    $this->mock(WaGateway::class, function ($mock) {
        $mock->shouldReceive('sendText')->andReturnUsing(function (string $branchId, array $data) {
            $this->sent[] = $data;

            return ['success' => true];
        });
    });
});

/** swbSetup + pengajar punya nomor WA & akun portal, branch punya titik lokasi. */
function swfSetup(int $students = 1): array
{
    $s = swbSetup($students);
    $teacherUser = User::factory()->create();
    ScheduleTeacher::whereKey($s['session']->teacher_id)->update(['phone' => SWF_TEACHER, 'user_id' => $teacherUser->id]);
    $s['branch']->forceFill(['latitude' => SWF_LAT, 'longitude' => SWF_LNG])->save();

    return [...$s, 'teacherUser' => $teacherUser, 'teacherChat' => swbChat(WaDevice::first(), ['phone' => SWF_TEACHER, 'name' => 'Bu Sari'])];
}

function swfTo(string $phone): \Illuminate\Support\Collection
{
    return collect(test()->sent)->where('to', $phone)->values();
}

function swfLink(array $s, string $route = 'portal.arrival'): string
{
    return TeacherBot::arrivalLink($s['session']->refresh(), $route);
}

// ------------------------------------------------------------------ Murid tidak menjawab

it('pengingat sebelum les menggantikan pengingat H-1 yang didiamkan dan tetap bisa dijawab', function () {
    $s = swfSetup();
    $s['branch']->forceFill(['wa_notify' => [...$s['branch']->wa_notify, 'schedule_soon' => true, 'schedule_soon_minutes' => 60]])->save();

    $this->artisan('schedules:remind')->assertSuccessful();
    expect(WaScheduleConversation::where('phone', SWB_PARENT)->first()->context('soon'))->toBeFalse();

    $this->travelTo($s['session']->start_at->copy()->subMinutes(30));
    $this->artisan('schedules:remind')->assertSuccessful();

    expect(swfTo(SWB_PARENT)->last()['text'])->toContain('Balas *1*')
        ->and(WaScheduleConversation::where('phone', SWB_PARENT)->first()->context('soon'))->toBeTrue();

    // Pengingat sebelum les: berhalangan langsung dicatat izin, tanpa tawaran ganti hari.
    swbSay($s['parentChat'], '2');
    expect(swbSay($s['parentChat'], 'Demam'))->not->toContain('ganti hari');
    expect($s['attendance']->refresh()->status)->toBe(ScheduleAttendance::STATUS_EXCUSED);
});

it('yang sudah konfirmasi tetap diingatkan sebelum les, tapi tanpa pertanyaan', function () {
    $s = swfSetup();
    $s['branch']->forceFill(['wa_notify' => [...$s['branch']->wa_notify, 'schedule_soon' => true, 'schedule_soon_minutes' => 60]])->save();
    swbOpenReminder($s);
    swbSay($s['parentChat'], '1');

    $this->travelTo($s['session']->start_at->copy()->subMinutes(30));
    $this->artisan('schedules:remind')->assertSuccessful();

    expect(swfTo(SWB_PARENT)->last()['text'])->not->toContain('Balas *1*')
        ->and(WaScheduleConversation::where('phone', SWB_PARENT)->exists())->toBeFalse();
});

it('rekap pengajar menandai jawaban murid: konfirmasi, belum menjawab, izin', function () {
    $s = swfSetup(students: 3);
    $attendances = ScheduleAttendance::where('session_id', $s['session']->id)->with('student')->get()->keyBy('student.name');
    $attendances['Natan']->forceFill(['response' => ScheduleAttendance::RESPONSE_CONFIRMED])->save();
    $attendances['Murid 3']->forceFill(['status' => ScheduleAttendance::STATUS_EXCUSED, 'response' => ScheduleAttendance::RESPONSE_EXCUSED])->save();
    $s['branch']->forceFill(['wa_notify' => [...$s['branch']->wa_notify, 'schedule' => false, 'teacher_recap' => true, 'teacher_recap_at' => '00:00']])->save();

    $this->artisan('schedules:remind')->assertSuccessful();

    expect(swfTo(SWF_TEACHER)->first()['text'])->toContain('Natan ✅')->toContain('Murid 2 ❓')->toContain('Murid 3 ❌');
});

it('admin dikirimi daftar murid yang belum konfirmasi les besok, sekali sehari', function () {
    $s = swfSetup(students: 2);
    ScheduleAttendance::where('session_id', $s['session']->id)->whereHas('student', fn ($q) => $q->where('name', 'Natan'))
        ->update(['response' => ScheduleAttendance::RESPONSE_CONFIRMED]);

    $this->travelTo(today()->setTime(20, 5));
    $this->artisan('schedules:remind')->assertSuccessful();
    $this->artisan('schedules:remind')->assertSuccessful();

    $lists = swfTo(SWB_OWNER)->filter(fn ($m) => str_contains($m['text'], 'Belum konfirmasi'));
    expect($lists)->toHaveCount(1)
        ->and($lists->first()['text'])->toContain('Murid 2')->not->toContain('Natan');
});

it('murid dicatat alpa: orang tua dikabari sekali (kalau sakelarnya nyala)', function () {
    $s = swfSetup();
    $s['branch']->forceFill(['wa_notify' => [...$s['branch']->wa_notify, 'schedule_absent' => true]])->save();
    $this->travelTo($s['session']->start_at->copy()->addMinutes(40));
    $student = $s['attendance']->student_id;

    app(ScheduleSessionService::class)->complete($s['session'], [$student => ScheduleAttendance::STATUS_ABSENT], null, null);
    app(ScheduleSessionService::class)->complete($s['session'], [$student => ScheduleAttendance::STATUS_ABSENT], null, null);

    expect(swfTo(SWB_PARENT)->filter(fn ($m) => str_contains($m['text'], 'tercatat tidak hadir')))->toHaveCount(1);
});

// ------------------------------------------------------------------ Pengajar lupa absen

it('tangga pengingat: link absen datang saat mulai, maks 3 pesan ke pengajar, lalu admin dikabari sekali', function () {
    $s = swfSetup();
    $session = $s['session'];
    $run = function ($at) {
        $this->travelTo($at);
        $this->artisan('schedules:wa-attendance')->assertSuccessful();
        $this->artisan('schedules:wa-attendance')->assertSuccessful();
    };

    $run($session->start_at->copy()->addMinute());
    expect(swfTo(SWF_TEACHER))->toHaveCount(1)
        ->and(swfTo(SWF_TEACHER)->last()['text'])->toContain('Kirim lokasi saya')->toContain('/absen-datang/'.$session->id);

    $run($session->end_at->copy()->subMinutes(10));
    $run($session->end_at->copy()->addMinute());
    expect(swfTo(SWF_TEACHER))->toHaveCount(3)
        ->and(swfTo(SWF_TEACHER)->last()['text'])->toContain('Pengingat absen')->toContain('minta persetujuan admin')
        ->and(swfTo(SWB_OWNER))->toHaveCount(0);

    $run($session->end_at->copy()->addMinutes(20));
    $run($session->end_at->copy()->addMinutes(40));
    expect(swfTo(SWF_TEACHER))->toHaveCount(3)
        ->and(swfTo(SWB_OWNER))->toHaveCount(1)
        ->and(swfTo(SWB_OWNER)->first()['text'])->toContain('Absen belum diisi')->toContain('belum absen datang');
});

it('link absen datang: lokasi di tempat les tercatat, daftar murid dikirim; dari luar ditolak; membuka link tidak mengubah apa pun', function () {
    $s = swfSetup();
    $this->travelTo($s['session']->start_at->copy()->addMinutes(2));

    $this->get(swfLink($s))->assertOk()->assertSee('Kirim lokasi saya');
    expect($s['session']->refresh()->teacher_checked_in_at)->toBeNull();

    $this->post(swfLink($s, 'portal.arrival.store'), ['lat' => SWF_LAT + 0.05, 'lng' => SWF_LNG, 'accuracy' => 20])->assertRedirect();
    expect($s['session']->refresh()->teacher_checked_in_at)->toBeNull();

    $this->post(swfLink($s, 'portal.arrival.store'), ['lat' => SWF_LAT + 0.0003, 'lng' => SWF_LNG, 'accuracy' => 20])->assertRedirect();
    $session = $s['session']->refresh();
    expect($session->teacher_checked_in_at)->not->toBeNull()
        ->and($session->teacher_checkin_via)->toBe('link')
        ->and(swfTo(SWF_TEACHER)->last()['text'])->toContain('Yang belum diabsen');

    // Link tanpa tanda tangan / diubah ditolak.
    $this->post(route('portal.arrival.store', $session), ['lat' => SWF_LAT, 'lng' => SWF_LNG, 'accuracy' => 20])->assertForbidden();

    // Daftar murid belum dijawab: diingatkan lagi 15 menit sebelum selesai, menggantikan pertanyaan yang lama.
    $this->travelTo($session->end_at->copy()->subMinutes(10));
    $this->artisan('schedules:wa-attendance')->assertSuccessful();
    expect(swfTo(SWF_TEACHER)->last()['text'])->toContain('Pengingat absen')->toContain('Yang belum diabsen');
    expect(swbSay($s['teacherChat'], '1'))->toContain('absen sudah tersimpan');
});

it('lokasi bermasalah: pengajar minta persetujuan, admin menyetujui dari link, lalu absen lewat WhatsApp terbuka', function () {
    $s = swfSetup();
    $this->travelTo($s['session']->start_at->copy()->addMinutes(5));

    $this->post(swfLink($s, 'portal.arrival.ask'))->assertRedirect();
    $this->post(swfLink($s, 'portal.arrival.ask'))->assertRedirect();
    $requests = swfTo(SWB_OWNER)->filter(fn ($m) => str_contains($m['text'], 'Minta persetujuan absen datang'));
    expect($requests)->toHaveCount(1)->and($requests->first()['text'])->toContain('/absen-datang/'.$s['session']->id.'/setujui');

    // Halaman persetujuan (GET) tidak menyetujui; tombolnya (POST) yang menyetujui.
    $this->get(swfLink($s, 'portal.arrival.review'))->assertOk()->assertSee('Setujui absen datang');
    expect($s['session']->refresh()->teacher_checked_in_at)->toBeNull();

    $this->post(swfLink($s, 'portal.arrival.approve'))->assertRedirect();
    expect($s['session']->refresh()->teacher_checkin_via)->toBe('admin')
        ->and(swfTo(SWF_TEACHER)->pluck('text')->join("\n"))->toContain('disetujui admin')->toContain('Yang belum diabsen');

    expect(swbSay($s['teacherChat'], '1'))->toContain('absen sudah tersimpan');
});

it('portal pengajar: absen murid baru bisa diisi setelah absen datang di branch yang punya titik lokasi', function () {
    $s = swfSetup();
    $this->travelTo($s['session']->start_at->copy()->addMinutes(5));
    $payload = ['statuses' => [$s['attendance']->student_id => ScheduleAttendance::STATUS_PRESENT]];

    $this->actingAs($s['teacherUser'])->get(route('portal.absen.show', $s['session']))->assertOk()->assertSee('Absen datang dulu');
    $this->actingAs($s['teacherUser'])->put(route('portal.absen.save', $s['session']), $payload)->assertForbidden();

    $s['session']->forceFill(['teacher_checked_in_at' => now(), 'teacher_checkin_via' => 'qr'])->save();
    $this->actingAs($s['teacherUser'])->put(route('portal.absen.save', $s['session']), $payload)->assertRedirect(route('portal.absen'));
    expect($s['session']->refresh()->status)->toBe(ScheduleSession::STATUS_DONE);
});

it('halaman notifikasi memperingatkan nomor admin yang sama dengan nomor WhatsApp branch', function () {
    $s = swfSetup();
    $owner = User::find($s['branch']->user_id);
    WaDevice::first()->forceFill(['phone' => SWB_OWNER])->save();

    $this->actingAs($owner)->get(route('schedules.notifications.index'))->assertOk()->assertSee('sama</strong> dengan nomor WhatsApp branch', false);
});
