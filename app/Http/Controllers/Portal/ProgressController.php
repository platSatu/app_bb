<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Portal\Concerns\InPortal;
use App\Models\ScheduleAttendance;
use App\Models\ScheduleProgress;
use App\Models\ScheduleSession;
use App\Models\ScheduleTeacher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\View\View;

/**
 * Progres murid di portal.
 *  - Pengajar: isi & lihat progres murid yang ia ajar sendiri (per Grade yang progresnya aktif). Bulan berjalan &
 *    bulan lalu saja (batas isi tanggal 5); murid & Grade selalu dicek dari sesi miliknya.
 *  - Murid / orang tua: hanya melihat & mencetak riwayat anaknya sendiri, Grade yang diizinkan tampil.
 */
class ProgressController extends Controller
{
    use InPortal;

    public function index(Request $request): View
    {
        $month = $this->month($request);
        [$rows, $filled] = self::toFill($this->activeTeacherIds($request), $month);

        return view('portal.progress.index', [
            'groups' => $rows->groupBy(fn ($a) => $a->session->grade->label()),
            'filled' => $filled,
            'month' => $month,
            'months' => $this->months(),
        ]);
    }

    public function edit(Request $request, string $grade, string $student): View
    {
        $month = $this->month($request);
        $attendances = $this->forStudent($request, $month, $grade, $student);

        return view('portal.progress.edit', [
            'grade' => $attendances->first()->session->grade,
            'student' => $attendances->first()->student,
            'attendances' => $attendances,
            'report' => ScheduleProgress::findFor($grade, $student, $month),
            'history' => ScheduleProgress::history([$student], false, $grade),
            'month' => $month,
        ]);
    }

    public function save(Request $request, string $grade, string $student): RedirectResponse
    {
        $month = $this->month($request);
        $session = $this->forStudent($request, $month, $grade, $student)->first()->session;
        ScheduleProgress::record($session->grade, $student, $month, $request->all(), $session->teacher_id, $request->user());

        return redirect()->route('portal.progress', ['bulan' => $month->format('Y-m')])
            ->with('success', 'Progres '.$month->translatedFormat('F').' tersimpan.');
    }

    /** Murid / orang tua: lihat & cetak (?cetak=1) riwayat progres per anak. */
    public function children(Request $request): View
    {
        $students = $this->students($request->user());
        $tabs = $this->tabs($students, fn ($s) => $s->name.($students->where('name', $s->name)->count() > 1 ? ' · '.$s->branch?->name : ''));
        $active = $this->selected($request, 'anak', $tabs);
        $groups = ScheduleProgress::history($active ? [$active] : $students->modelKeys(), true, $request->query('grade'));

        return view($request->boolean('cetak') ? 'schedule.students.progress-print' : 'portal.progress.children', [
            'groups' => $groups,
            'tabs' => $tabs,
            'active' => $active,
            'hasStudents' => $students->isNotEmpty(),
            'printUrl' => fn ($report) => route('portal.growth', array_filter(['anak' => $report->student_id, 'grade' => $report->grade_id, 'cetak' => 1])),
        ]);
    }

    /**
     * Murid yang perlu dinilai pengajar ini pada bulan tersebut (satu baris per murid per Grade aktif-progres) dan
     * yang sudah diisi ["murid|grade" => ...]. Dipakai halaman ini & kartu dashboard pengajar.
     */
    public static function toFill(array $teacherIds, Carbon $month): array
    {
        $rows = self::taught($teacherIds, $month)->get()
            ->filter(fn ($a) => $a->session?->grade?->progressOn())
            ->unique(fn ($a) => $a->student_id.'|'.$a->session->grade_id)
            ->sortBy(fn ($a) => $a->session->grade->label().'|'.$a->student?->name)
            ->values();

        $filled = ScheduleProgress::whereIn('student_id', $rows->pluck('student_id'))->whereDate('period', $month->toDateString())
            ->get(['student_id', 'grade_id'])->map(fn ($r) => $r->student_id.'|'.$r->grade_id)->flip();

        return [$rows, $filled];
    }

    /** Bulan yang dinilai bila tidak dipilih: sampai tanggal 5 masih bulan lalu. */
    public static function defaultMonth(): Carbon
    {
        return today()->day <= 5 ? today()->subMonthNoOverflow()->startOfMonth() : today()->startOfMonth();
    }

    private function activeTeacherIds(Request $request): array
    {
        return $this->teachers($request->user())->where('status', ScheduleTeacher::STATUS_ACTIVE)->modelKeys();
    }

    /** Absensi murid di sesi pengajar-pengajar ini pada bulan tersebut (bukan sesi batal). */
    private static function taught(array $ids, Carbon $month): Builder
    {
        return ScheduleAttendance::whereHas('session', fn ($q) => $q->whereIn('teacher_id', $ids)
            ->where('status', '!=', ScheduleSession::STATUS_CANCELLED)
            ->whereBetween('start_at', [$month, $month->copy()->endOfMonth()]))
            ->with(['student:id,name', 'session:id,branch_id,teacher_id,grade_id,start_at,status',
                'session.grade:id,name,category_id,branch_id,progress', 'session.grade.category:id,name,subject_id', 'session.grade.category.subject:id,name']);
    }

    /** Murid ini harus diajar pengajar ini di Grade ini bulan itu, dan progres Grade-nya aktif; selain itu 404. */
    private function forStudent(Request $request, Carbon $month, string $grade, string $student): Collection
    {
        $attendances = self::taught($this->activeTeacherIds($request), $month)->where('student_id', $student)
            ->whereHas('session', fn ($q) => $q->where('grade_id', $grade))
            ->get()
            ->sortBy(fn ($a) => $a->session->start_at)
            ->values();

        abort_if($attendances->isEmpty() || ! $attendances->first()->session->grade?->progressOn(), 404);

        return $attendances;
    }

    /** Bulan berjalan atau bulan lalu. Tanpa pilihan: sampai tanggal 5 masih bulan lalu. */
    private function month(Request $request): Carbon
    {
        $wanted = (string) ($request->query('bulan') ?? $request->input('bulan'));

        return collect($this->months())->first(fn ($m) => $m->format('Y-m') === $wanted)
            ?? self::defaultMonth();
    }

    private function months(): array
    {
        return [today()->subMonthNoOverflow()->startOfMonth(), today()->startOfMonth()];
    }
}
