<?php

use App\Models\ScheduleGrade;
use App\Models\ScheduleProgress;
use App\Models\ScheduleTeacher;
use App\Models\WaScheduleConversation;
use App\Services\WhatsApp\WaGateway;
use App\Services\WhatsApp\Schedule\ProgressBot;
use Illuminate\Support\Carbon;

/**
 * Isi progres murid lewat WhatsApp: ajakan H-3 akhir bulan, nilai "3 2" + kesimpulan per murid, tersimpan ke data progres
 * yang sama dengan portal. Hanya nomor pengajar itu & murid yang ia ajar. Helper bersama di ScheduleBotHelpers.php.
 */
require_once __DIR__.'/ScheduleBotHelpers.php';

const SPW_TEACHER = '6281300000777';

beforeEach(function () {
    $this->sent = [];
    $this->mock(WaGateway::class, function ($mock) {
        $mock->shouldReceive('sendText')->andReturnUsing(function (string $branchId, array $data) {
            $this->sent[] = $data;

            return ['success' => true];
        });
    });
});

/** 28 Des = H-3 akhir bulan. Dua murid di sesi besok (29 Des), Grade dengan 2 aspek, skala Belum/Sedang/Sudah. */
function spwSetup(): array
{
    test()->travelTo(Carbon::parse('2026-12-28 16:30'));
    $s = swbSetup(2);
    $grade = ScheduleGrade::findOrFail($s['session']->grade_id);
    $grade->forceFill(['progress' => ['enabled' => true, 'scale' => 'level', 'levels' => ['Belum', 'Sedang', 'Sudah'], 'parent' => true,
        'aspects' => [['key' => 'tek', 'name' => 'Teknik'], ['key' => 'rit', 'name' => 'Ritme']]]])->save();
    ScheduleTeacher::whereKey($s['session']->teacher_id)->update(['phone' => SPW_TEACHER]);
    $device = App\Models\WaDevice::where('branch_id', $s['branch']->id)->firstOrFail();

    return $s + ['grade' => $grade, 'teacherChat' => swbChat($device, ['phone' => SPW_TEACHER, 'name' => 'Bu Sari'])];
}

test('pengajar mengisi nilai & kesimpulan lewat WhatsApp, tersimpan ke progres yang sama dengan portal', function () {
    $s = spwSetup();

    expect(ProgressBot::dueMonth()?->format('Y-m'))->toBe('2026-12')
        ->and(app(ProgressBot::class)->invite($s['branch']->id, ProgressBot::dueMonth()))->toBe(1)
        ->and(collect($this->sent)->pluck('text')->implode(' '))->toContain('2 murid');

    expect(swbSay($s['teacherChat'], '1'))->toContain('1/2')->toContain('Teknik · Ritme');
    expect(swbSay($s['teacherChat'], '3 5'))->toContain('2 nilai');           // di luar skala: diminta ulang
    expect(swbSay($s['teacherChat'], '3 2'))->toContain('Kesimpulan');
    expect(swbSay($s['teacherChat'], 'Kemajuan bagus'))->toContain('2/2');

    $first = ScheduleProgress::sole();
    expect($first->scores)->toBe(['tek' => 3, 'rit' => 2])
        ->and($first->summary)->toBe('Kemajuan bagus')
        ->and($first->teacher_id)->toBe($s['session']->teacher_id)
        ->and($first->period->format('Y-m'))->toBe('2026-12');

    expect(swbSay($s['teacherChat'], '22'))->toContain('Kesimpulan');        // skala bertingkat boleh rapat
    expect(swbSay($s['teacherChat'], '-'))->toContain('sudah lengkap');
    expect(ScheduleProgress::count())->toBe(2)
        ->and(ScheduleProgress::whereNull('summary')->count())->toBe(1) // "-" = tanpa kesimpulan (waktu tes dibekukan, jadi tidak diurutkan per waktu)
        ->and(WaScheduleConversation::count())->toBe(0);

    // Semua sudah dinilai: tidak diajak lagi.
    Illuminate\Support\Facades\Cache::flush();
    expect(app(ProgressBot::class)->invite($s['branch']->id, ProgressBot::dueMonth()))->toBe(0);
});

test('nomor lain tidak bisa mengisi, dan nomor pengajar yang diganti menutup percakapan', function () {
    $s = spwSetup();
    app(ProgressBot::class)->invite($s['branch']->id, ProgressBot::dueMonth());

    // Orang tua membalas "1": bukan percakapan progres miliknya, tidak menyentuh data progres.
    swbSay($s['parentChat'], '1');
    expect(ScheduleProgress::count())->toBe(0);

    swbSay($s['teacherChat'], '1');
    ScheduleTeacher::whereKey($s['session']->teacher_id)->update(['phone' => '6281399999999']);
    swbSay($s['teacherChat'], '3 3');
    swbSay($s['teacherChat'], 'oke');

    expect(ScheduleProgress::count())->toBe(0)
        ->and(WaScheduleConversation::where('phone', SPW_TEACHER)->exists())->toBeFalse();
});

test('lewati & stop, dan di luar H-3 / tanggal 1 tidak ada ajakan', function () {
    $s = spwSetup();
    app(ProgressBot::class)->invite($s['branch']->id, ProgressBot::dueMonth());

    swbSay($s['teacherChat'], '1');
    expect(swbSay($s['teacherChat'], 'lewati'))->toContain('2/2');
    expect(swbSay($s['teacherChat'], 'stop'))->toContain('dihentikan');
    expect(ScheduleProgress::count())->toBe(0);

    $this->travelTo(Carbon::parse('2026-12-20 16:30'));
    expect(ProgressBot::dueMonth())->toBeNull();
    $this->travelTo(Carbon::parse('2027-01-01 16:30'));
    expect(ProgressBot::dueMonth()?->format('Y-m'))->toBe('2026-12');
});
