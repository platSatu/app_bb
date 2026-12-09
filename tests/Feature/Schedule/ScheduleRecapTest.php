<?php

use App\Models\ScheduleAttendance;
use App\Models\ScheduleRoutine;
use App\Models\ScheduleSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Laporan Jadwal bulanan: tampil per pengajar › Grade › jadwal, tab pengajar menyaring tampilan & Excel.
 * Angka (honor, tagihan) tetap dihitung seperti sebelumnya. Helper bersama di ScheduleBotHelpers.php.
 */
require_once __DIR__.'/ScheduleBotHelpers.php';

/** Satu jadwal bulan ini dengan satu sesi selesai (murid hadir, honor tercatat). */
function srcRoutine(array $master, string $branchId, string $teacherId, string $student, int $day): void
{
    $routine = tap((new ScheduleRoutine())->forceFill([...$master, 'teacher_id' => $teacherId, 'branch_id' => $branchId, 'day_of_week' => $day,
        'start_time' => '13:00:00', 'end_time' => '13:30:00', 'duration_minutes' => 30, 'capacity' => 1,
        'starts_on' => today()->startOfMonth(), 'ends_on' => today()->endOfMonth(), 'status' => 'active']))->save();
    $routine->participants()->attach($student, ['joined_on' => null, 'left_on' => null]);

    $start = today()->startOfMonth()->setTime(13, 0);
    $session = tap((new ScheduleSession())->forceFill([...$master, 'teacher_id' => $teacherId, 'routine_id' => $routine->id, 'branch_id' => $branchId,
        'period' => today()->format('Y-m'), 'date' => $start->toDateString(), 'start_at' => $start, 'end_at' => $start->copy()->addMinutes(30), 'status' => ScheduleSession::STATUS_DONE]))->save();
    (new ScheduleAttendance())->forceFill(['session_id' => $session->id, 'student_id' => $student, 'status' => ScheduleAttendance::STATUS_PRESENT, 'teacher_fee' => 50000])->save();
}

test('laporan dikelompokkan per pengajar & Grade (Grade sama cukup sekali), tab pengajar menyaring tampilan & Excel', function () {
    $branch = swbBranch(['schedules']);
    $master = swbMaster($branch);
    $other = (string) Str::uuid();
    DB::table('schedule_teachers')->insert(['id' => $other, 'branch_id' => $branch->id, 'name' => 'Pak Natan', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
    $student = (string) Str::uuid();
    DB::table('schedule_students')->insert(['id' => $student, 'branch_id' => $branch->id, 'name' => 'Murid Bass', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);

    // Bu Sari mengajar Grade A dua kali seminggu (Senin & Selasa), Pak Natan sekali.
    srcRoutine($master, $branch->id, $master['teacher_id'], $student, 1);
    srcRoutine($master, $branch->id, $master['teacher_id'], $student, 2);
    srcRoutine($master, $branch->id, $other, $student, 3);

    $url = route('schedules.routines.recap', ['month' => today()->format('Y-m')]);
    $page = $this->actingAs($branch->user)->get($url)->assertOk()->assertSee('Bu Sari')->assertSee('Pak Natan')->assertSee('Rp 100.000');
    expect(substr_count($page->getContent(), 'Piano › Pop › Grade A</div>'))->toBe(2);

    $this->get($url.'&pengajar='.$other)->assertOk()->assertSee('Pak Natan')->assertSee('Unduh Excel Pak Natan')->assertDontSee('Selasa 13:00');
    $this->get($url.'&pengajar='.$other.'&export=1')->assertOk()->assertDownload();
});
