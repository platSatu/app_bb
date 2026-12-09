<?php

use App\Models\ScheduleAttendance;
use App\Models\ScheduleGrade;
use App\Models\ScheduleProgress;
use App\Models\ScheduleSession;
use App\Models\ScheduleStudent;
use App\Models\ScheduleTeacher;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Progres murid per Grade: pengaturan bebas (aspek, cara menilai), isian pengajar (hanya muridnya sendiri),
 * isian & riwayat admin (semua murid), murid / orang tua hanya melihat & mencetak. Helper di ScheduleBotHelpers.php.
 */
require_once __DIR__.'/ScheduleBotHelpers.php';

/** Branch + Grade A, satu sesi selesai bulan ini oleh Bu Sari untuk Natan, akun pengajar & orang tua terhubung. */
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

    return ['branch' => $branch, 'grade' => ScheduleGrade::findOrFail($master['grade_id']), 'student' => ScheduleStudent::findOrFail($student),
        'teacherUser' => $teacherUser, 'parentUser' => $parentUser, 'month' => today()->format('Y-m')];
}

/** Isian form Edit Grade (data grade tetap) + pengaturan progres. */
function sptSettings(array $s, array $overrides = []): array
{
    $g = $s['grade'];

    return [
        'parent_id' => $g->category_id, 'name' => $g->name, 'status' => 'active', 'billing' => 'monthly', 'price' => 400000,
        'meetings_per_month' => 4, 'duration_minutes' => 30, 'teacher_percent' => 50,
        'progress_enabled' => 1, 'progress_parent' => 1, 'progress_scale' => 'level',
        'aspects' => [['key' => '', 'name' => 'Speaking', 'hint' => 'Pengucapan'], ['key' => '', 'name' => 'Vocabulary']],
        'levels' => ['Belum', 'Sedang', 'Sudah', '', ''],
        ...$overrides,
    ];
}

function sptEnable(array $s): ScheduleGrade
{
    test()->actingAs($s['branch']->user)->put(route('schedules.grades.update', $s['grade']), sptSettings($s))->assertSessionHasNoErrors();

    return $s['grade']->refresh();
}

function sptKeep(ScheduleGrade $grade): array
{
    return collect($grade->progress['aspects'])->map(fn ($a) => ['key' => $a['key'], 'name' => $a['name']])->all();
}

test('admin mengatur aspek & label nilai sendiri per Grade, nama aspek bisa diganti tanpa mengubah kuncinya', function () {
    $s = sptSetup();
    $grade = sptEnable($s);

    expect($grade->progressOn())->toBeTrue()
        ->and(array_values($grade->progressAspects()))->toBe(['Speaking', 'Vocabulary'])
        ->and($grade->progressLevels())->toBe([1 => 'Belum', 2 => 'Sedang', 3 => 'Sudah'])
        ->and($grade->progressLabel(3))->toBe('3 · Sudah');

    $keys = array_keys($grade->progressAspects());
    $this->put(route('schedules.grades.update', $grade), sptSettings($s, ['aspects' => [['key' => $keys[0], 'name' => 'Speaking & pronunciation'], ['key' => $keys[1], 'name' => 'Vocabulary']]]));

    expect($grade->refresh()->progressAspects())->toBe([$keys[0] => 'Speaking & pronunciation', $keys[1] => 'Vocabulary']);
});

test('aktif tanpa aspek atau skala kurang dari 2 label ditolak', function () {
    $s = sptSetup();
    $this->actingAs($s['branch']->user);

    $this->put(route('schedules.grades.update', $s['grade']), sptSettings($s, ['aspects' => []]))->assertSessionHasErrors('aspects');
    $this->put(route('schedules.grades.update', $s['grade']), sptSettings($s, ['levels' => ['Sudah']]))->assertSessionHasErrors('levels');
    expect($s['grade']->refresh()->progress)->toBeNull();
});

test('pengajar mengisi & melihat progres murid yang diajarnya saja; nilai di luar skala ditolak', function () {
    $s = sptSetup();
    [$speaking, $vocab] = array_keys(sptEnable($s)->progressAspects());
    $params = ['grade' => $s['grade']->id, 'student' => $s['student']->id];

    $this->actingAs($s['teacherUser'])->get(route('portal.progress', ['bulan' => $s['month']]))->assertOk()->assertSee('Natan')->assertSee('Belum diisi');
    $this->get(route('portal.progress.edit', [...$params, 'bulan' => $s['month']]))->assertOk()->assertSee('Tangga nada C lancar')->assertSee('Sedang');

    $this->put(route('portal.progress.save', $params), ['bulan' => $s['month'], 'scores' => [$speaking => 4, $vocab => 2]])->assertSessionHasErrors("scores.{$speaking}");
    $this->put(route('portal.progress.save', $params), ['bulan' => $s['month'], 'scores' => [$speaking => 3, $vocab => 2], 'summary' => 'Kemajuan bagus'])
        ->assertRedirect(route('portal.progress', ['bulan' => $s['month']]));

    expect(ScheduleProgress::sole()->scores)->toBe([$speaking => 3, $vocab => 2]);
    $this->get(route('portal.progress.edit', [...$params, 'bulan' => $s['month']]))->assertSee('Kemajuan bagus');

    // Pengajar lain / akun yang tidak mengajar murid ini tidak bisa membuka maupun mengisi.
    $this->actingAs(User::factory()->create())->get(route('portal.progress.edit', [...$params, 'bulan' => $s['month']]))->assertNotFound();
    $this->put(route('portal.progress.save', $params), ['bulan' => $s['month'], 'scores' => [$speaking => 1, $vocab => 1]])->assertNotFound();
    expect(ScheduleProgress::sole()->scores)->toBe([$speaking => 3, $vocab => 2]);
});

test('admin mengisi & mengubah nilai murid mana pun di branch-nya, lalu bisa mencetak', function () {
    $s = sptSetup();
    [$speaking, $vocab] = array_keys(sptEnable($s)->progressAspects());
    $url = route('schedules.students.progress', $s['student']);

    $this->get($url.'?grade='.$s['grade']->id)->assertOk()->assertSee('Isi / ubah nilai')->assertSee('Speaking');
    $this->put(route('schedules.students.progress.save', $s['student']), ['grade' => $s['grade']->id, 'bulan' => $s['month'], 'scores' => [$speaking => 3, $vocab => 3], 'summary' => 'Siap naik level'])
        ->assertRedirect();

    $this->get($url)->assertOk()->assertSee('Siap naik level')->assertSee('100%')->assertSee('Cetak');
    $this->get($url.'?cetak=1&grade='.$s['grade']->id)->assertOk()->assertSee('Raport Perkembangan')->assertSee('Natan')->assertSee('window.print()', false);

    // Akun lain tidak bisa melihat maupun mengubah murid branch ini.
    $this->actingAs(User::factory()->create());
    expect($this->get($url)->status())->not->toBe(200);
    $this->put(route('schedules.students.progress.save', $s['student']), ['grade' => $s['grade']->id, 'bulan' => $s['month'], 'scores' => [$speaking => 1, $vocab => 1]]);
    expect(ScheduleProgress::sole()->scores)->toBe([$speaking => 3, $vocab => 3]);
});

test('setelah ada nilai, jumlah tingkat dikunci tapi labelnya tetap bisa diganti; terapkan ke Grade lain melewati yang sudah ada nilai', function () {
    $s = sptSetup();
    $grade = sptEnable($s);
    (new ScheduleProgress())->forceFill(['branch_id' => $s['branch']->id, 'student_id' => $s['student']->id, 'grade_id' => $grade->id,
        'period' => today()->startOfMonth()->toDateString(), 'scores' => [array_key_first($grade->progressAspects()) => 2]])->save();

    $this->put(route('schedules.grades.update', $grade), sptSettings($s, ['aspects' => sptKeep($grade), 'levels' => ['Belum', 'Sudah', '', '', '']]))->assertSessionHasErrors('levels');
    $this->put(route('schedules.grades.update', $grade), sptSettings($s, ['aspects' => sptKeep($grade), 'progress_scale' => 'number', 'levels' => ['Kurang', 'Cukup', 'Bagus', '', '']]));
    expect($grade->refresh()->progressIsNumber())->toBeFalse()->and($grade->progressLabel(2))->toBe('2 · Cukup');

    $sibling = tap($grade->replicate(['progress'])->forceFill(['name' => 'Grade B']))->save();
    $this->put(route('schedules.grades.update', $grade), sptSettings($s, ['aspects' => sptKeep($grade), 'levels' => ['Kurang', 'Cukup', 'Bagus', '', ''], 'progress_apply' => 1]));
    expect($sibling->refresh()->progressOn())->toBeTrue()->and($sibling->progressLevels()[3])->toBe('Bagus');
});

test('murid / orang tua hanya melihat & mencetak, dan hanya Grade yang diizinkan tampil', function () {
    $s = sptSetup();
    $grade = sptEnable($s);
    (new ScheduleProgress())->forceFill(['branch_id' => $s['branch']->id, 'student_id' => $s['student']->id, 'grade_id' => $grade->id,
        'period' => today()->startOfMonth()->toDateString(), 'scores' => array_fill_keys(array_keys($grade->progressAspects()), 3), 'summary' => 'Siap naik level'])->save();

    $this->actingAs($s['parentUser'])->get(route('portal.growth'))->assertOk()->assertSee('Siap naik level')->assertSee('Cetak')->assertDontSee('Simpan Progres');
    $this->get(route('portal.growth', ['cetak' => 1]))->assertOk()->assertSee('Raport Perkembangan');
    $this->get(route('portal.progress', ['bulan' => $s['month']]))->assertOk()->assertDontSee('Natan');
    $this->put(route('schedules.students.progress.save', $s['student']), ['grade' => $grade->id, 'bulan' => $s['month'], 'scores' => array_fill_keys(array_keys($grade->progressAspects()), 1)]);
    expect(ScheduleProgress::sole()->summary)->toBe('Siap naik level')->and(array_values(ScheduleProgress::sole()->scores))->toBe([3, 3]);

    $this->actingAs($s['branch']->user)->put(route('schedules.grades.update', $grade), sptSettings($s, ['progress_parent' => 0, 'aspects' => sptKeep($grade)]));
    $this->actingAs($s['parentUser'])->get(route('portal.growth'))->assertOk()->assertDontSee('Siap naik level');
});

test('dashboard pengajar menampilkan jumlah murid yang sudah dinilai, dashboard murid menampilkan grafik ringkas', function () {
    $s = sptSetup();
    $grade = sptEnable($s);
    $month = App\Http\Controllers\Portal\ProgressController::defaultMonth();

    // Sesi di bulan yang sedang dinilai (sampai tanggal 5 masih bulan lalu).
    $session = ScheduleSession::firstOrFail();
    $session->forceFill(['start_at' => $month->copy()->setTime(10, 0), 'end_at' => $month->copy()->setTime(10, 30), 'date' => $month->toDateString()])->save();

    $this->actingAs($s['parentUser'])->get(route('dashboard'))->assertOk()->assertSee('Belum ada nilai');
    $this->actingAs($s['teacherUser'])->get(route('dashboard'))->assertOk()->assertSee('0 dari 1', false);

    (new ScheduleProgress())->forceFill(['branch_id' => $s['branch']->id, 'student_id' => $s['student']->id, 'grade_id' => $grade->id,
        'period' => $month->toDateString(), 'scores' => array_fill_keys(array_keys($grade->progressAspects()), 3)])->save();

    $this->get(route('dashboard'))->assertOk()->assertSee('1 dari 1', false);
    $this->actingAs($s['parentUser'])->get(route('dashboard'))->assertOk()->assertSee('Perkembangan')->assertSee('100%');
});
