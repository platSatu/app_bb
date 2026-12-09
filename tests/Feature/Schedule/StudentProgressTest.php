<?php

use App\Models\ScheduleAttendance;
use App\Models\ScheduleProgress;
use App\Models\ScheduleSession;
use App\Models\ScheduleStudent;
use App\Models\ScheduleSubject;
use App\Models\ScheduleTeacher;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Progres murid: pengaturan bebas per Bidang (aspek, cara menilai), isian akhir bulan dari portal pengajar,
 * riwayat di halaman admin & portal orang tua. Helper bersama di ScheduleBotHelpers.php.
 */
require_once __DIR__.'/ScheduleBotHelpers.php';

/** Branch + Piano, satu sesi selesai bulan ini oleh Bu Sari untuk Natan, akun pengajar & orang tua terhubung. */
function sptSetup(): array
{
    $branch = swbBranch(['schedules']);
    $master = swbMaster($branch);
    $teacherUser = User::factory()->create();
    $parentUser = User::factory()->create();
    ScheduleTeacher::whereKey($master['teacher_id'])->update(['user_id' => $teacherUser->id]);

    $student = (string) Str::uuid();
    DB::table('schedule_students')->insert(['id' => $student, 'branch_id' => $branch->id, 'name' => 'Natan', 'user_id' => $parentUser->id,
        'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);

    $start = today()->startOfMonth()->setTime(10, 0);
    $session = tap((new ScheduleSession())->forceFill([...$master, 'branch_id' => $branch->id, 'date' => $start->toDateString(), 'start_at' => $start,
        'end_at' => $start->copy()->addMinutes(30), 'status' => ScheduleSession::STATUS_DONE]))->save();
    (new ScheduleAttendance())->forceFill(['session_id' => $session->id, 'student_id' => $student, 'status' => ScheduleAttendance::STATUS_PRESENT, 'notes' => 'Tangga nada C lancar'])->save();

    return ['branch' => $branch, 'room' => $master['room_id'], 'subject' => ScheduleSubject::firstOrFail(), 'student' => ScheduleStudent::findOrFail($student),
        'teacherUser' => $teacherUser, 'parentUser' => $parentUser, 'month' => today()->format('Y-m')];
}

function sptSettings(array $s, array $overrides = []): array
{
    return [
        'parent_id' => $s['room'], 'name' => 'Piano', 'status' => 'active',
        'progress_enabled' => 1, 'progress_parent' => 1, 'progress_scale' => 'level',
        'aspects' => [['key' => '', 'name' => 'Teknik', 'hint' => 'Posisi jari'], ['key' => '', 'name' => 'Ritme']],
        'levels' => ['Belum', 'Sedang', 'Sudah', '', ''],
        ...$overrides,
    ];
}

test('admin mengatur aspek & label nilai sendiri, nama aspek bisa diganti tanpa mengubah kuncinya', function () {
    $s = sptSetup();
    $this->actingAs($s['branch']->user)->put(route('schedules.subjects.update', $s['subject']), sptSettings($s))->assertRedirect();

    $subject = $s['subject']->refresh();
    expect($subject->progressOn())->toBeTrue()
        ->and(array_values($subject->progressAspects()))->toBe(['Teknik', 'Ritme'])
        ->and($subject->progressLevels())->toBe([1 => 'Belum', 2 => 'Sedang', 3 => 'Sudah'])
        ->and($subject->progressLabel(3))->toBe('3 · Sudah');

    $keys = array_keys($subject->progressAspects());
    $this->put(route('schedules.subjects.update', $subject), sptSettings($s, ['aspects' => [['key' => $keys[0], 'name' => 'Teknik jari'], ['key' => $keys[1], 'name' => 'Ritme']]]))->assertRedirect();

    expect($subject->refresh()->progressAspects())->toBe([$keys[0] => 'Teknik jari', $keys[1] => 'Ritme']);
});

test('aktif tanpa aspek atau skala kurang dari 2 label ditolak', function () {
    $s = sptSetup();
    $this->actingAs($s['branch']->user);

    $this->put(route('schedules.subjects.update', $s['subject']), sptSettings($s, ['aspects' => []]))->assertSessionHasErrors('aspects');
    $this->put(route('schedules.subjects.update', $s['subject']), sptSettings($s, ['levels' => ['Sudah']]))->assertSessionHasErrors('levels');
    expect($s['subject']->refresh()->progress)->toBeNull();
});

test('pengajar mengisi progres murid yang diajarnya bulan ini; nilai di luar skala & murid lain ditolak', function () {
    $s = sptSetup();
    $this->actingAs($s['branch']->user)->put(route('schedules.subjects.update', $s['subject']), sptSettings($s));
    [$teknik, $ritme] = array_keys($s['subject']->refresh()->progressAspects());
    $params = ['subject' => $s['subject']->id, 'student' => $s['student']->id];

    $this->actingAs($s['teacherUser'])->get(route('portal.progress', ['bulan' => $s['month']]))->assertOk()->assertSee('Natan')->assertSee('Belum diisi');
    $this->get(route('portal.progress.edit', [...$params, 'bulan' => $s['month']]))->assertOk()->assertSee('Tangga nada C lancar')->assertSee('Sedang');

    $this->put(route('portal.progress.save', $params), ['bulan' => $s['month'], 'scores' => [$teknik => 4, $ritme => 2]])->assertSessionHasErrors("scores.{$teknik}");

    $this->put(route('portal.progress.save', $params), ['bulan' => $s['month'], 'scores' => [$teknik => 3, $ritme => 2], 'summary' => 'Kemajuan bagus'])
        ->assertRedirect(route('portal.progress', ['bulan' => $s['month']]));
    $this->put(route('portal.progress.save', $params), ['bulan' => $s['month'], 'scores' => [$teknik => 3, $ritme => 3]])->assertRedirect();

    $report = ScheduleProgress::sole();
    expect($report->scores)->toBe([$teknik => 3, $ritme => 3])
        ->and($report->period->toDateString())->toBe(today()->startOfMonth()->toDateString());

    $other = User::factory()->create();
    $this->actingAs($other)->get(route('portal.progress.edit', [...$params, 'bulan' => $s['month']]))->assertNotFound();
});

test('setelah ada nilai, jumlah tingkat dikunci tapi labelnya tetap bisa diganti', function () {
    $s = sptSetup();
    $this->actingAs($s['branch']->user)->put(route('schedules.subjects.update', $s['subject']), sptSettings($s));
    $subject = $s['subject']->refresh();
    (new ScheduleProgress())->forceFill(['branch_id' => $s['branch']->id, 'student_id' => $s['student']->id, 'subject_id' => $subject->id,
        'period' => today()->startOfMonth()->toDateString(), 'scores' => [array_key_first($subject->progressAspects()) => 2]])->save();
    $keep = collect($subject->progress['aspects'])->map(fn ($a) => ['key' => $a['key'], 'name' => $a['name']])->all();

    $this->put(route('schedules.subjects.update', $subject), sptSettings($s, ['aspects' => $keep, 'levels' => ['Belum', 'Sudah', '', '', '']]))->assertSessionHasErrors('levels');
    $this->put(route('schedules.subjects.update', $subject), sptSettings($s, ['aspects' => $keep, 'progress_scale' => 'number', 'levels' => ['Kurang', 'Cukup', 'Bagus', '', '']]))->assertRedirect();

    expect($subject->refresh()->progressIsNumber())->toBeFalse()
        ->and($subject->progressLabel(2))->toBe('2 · Cukup');
});

test('riwayat tampil di halaman admin dan portal orang tua, kecuali Bidang tidak diizinkan tampil', function () {
    $s = sptSetup();
    $this->actingAs($s['branch']->user)->put(route('schedules.subjects.update', $s['subject']), sptSettings($s));
    $subject = $s['subject']->refresh();
    (new ScheduleProgress())->forceFill(['branch_id' => $s['branch']->id, 'student_id' => $s['student']->id, 'subject_id' => $subject->id,
        'period' => today()->startOfMonth()->toDateString(), 'scores' => array_fill_keys(array_keys($subject->progressAspects()), 3), 'summary' => 'Siap naik grade'])->save();

    $this->get(route('schedules.students.progress', $s['student']))->assertOk()->assertSee('Siap naik grade')->assertSee('100%');
    $this->actingAs($s['parentUser'])->get(route('portal.growth'))->assertOk()->assertSee('Siap naik grade');

    $this->actingAs($s['branch']->user)->put(route('schedules.subjects.update', $subject), sptSettings($s, [
        'progress_parent' => 0, 'aspects' => collect($subject->progress['aspects'])->map(fn ($a) => ['key' => $a['key'], 'name' => $a['name']])->all(),
    ]));
    $this->actingAs($s['parentUser'])->get(route('portal.growth'))->assertOk()->assertDontSee('Siap naik grade');

    $stranger = User::factory()->create();
    expect($this->actingAs($stranger)->get(route('schedules.students.progress', $s['student']))->status())->not->toBe(200);
});
