<?php

namespace App\Http\Controllers\Schedule;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Schedule\Concerns\InScheduleArea;
use App\Models\ScheduleAttendance;
use App\Models\ScheduleGrade;
use App\Models\ScheduleProgress;
use App\Models\ScheduleRoutine;
use App\Models\ScheduleSession;
use App\Models\ScheduleStudent;
use App\Support\Menu;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\View\View;

/**
 * Admin: lihat, isi / ubah & cetak progres semua murid di branch-nya. Murid dicari lewat accessibleBy(), Grade hanya
 * yang pernah / sedang diikuti murid itu dan progresnya aktif. Bulan: 12 bulan terakhir.
 */
class ProgressController extends Controller
{
    use InScheduleArea;

    public function show(Request $request, string $student): View
    {
        $item = ScheduleStudent::accessibleBy($request->user())->with('branch:id,name')->findOrFail($student);
        $grades = $this->grades($item);
        $grade = $grades->firstWhere('id', $request->query('grade'));
        $month = $this->month($request);
        $routes = $this->routes($request);

        return view($request->boolean('cetak') ? 'schedule.students.progress-print' : 'schedule.students.progress', [
            'student' => $item,
            'groups' => ScheduleProgress::history([$item->getKey()], false, $request->boolean('cetak') ? $grade?->getKey() : null),
            'grades' => $grades,
            'grade' => $grade,
            'month' => $month,
            'months' => collect(range(0, 11))->map(fn ($i) => today()->startOfMonth()->subMonthsNoOverflow($i)),
            'report' => $grade ? ScheduleProgress::findFor($grade->getKey(), $item->getKey(), $month) : null,
            'canManage' => $this->canManage($request),
            'routes' => $routes,
            'resource' => 'students',
            'isAdmin' => $this->isAdmin($request),
            'printUrl' => fn ($report) => route($routes.'.students.progress', [$report->student_id, 'grade' => $report->grade_id, 'cetak' => 1]),
        ]);
    }

    public function save(Request $request, string $student): RedirectResponse
    {
        $item = ScheduleStudent::accessibleBy($request->user(), Menu::ABILITY_MANAGE)->findOrFail($student);
        $grade = $this->grades($item)->firstWhere('id', $request->input('grade'));
        abort_unless($grade, 404);
        $month = $this->month($request);

        ScheduleProgress::record($grade, $item->getKey(), $month, $request->all(), null, $request->user());

        return redirect()->route($this->routes($request).'.students.progress', [$item, 'grade' => $grade->getKey(), 'bulan' => $month->format('Y-m')])
            ->with('success', "Progres {$item->name} bulan {$month->translatedFormat('F Y')} tersimpan.");
    }

    /** Grade aktif-progres yang pernah diikuti murid: dari sesi yang ia ikuti atau jadwal rutin tempat ia terdaftar. */
    private function grades(ScheduleStudent $student): Collection
    {
        $id = $student->getKey();

        return ScheduleGrade::with(ScheduleGrade::LABEL_WITH)->where('branch_id', $student->branch_id)
            ->where(fn ($q) => $q->whereIn('id', ScheduleSession::select('grade_id')->whereIn('id', ScheduleAttendance::select('session_id')->where('student_id', $id)))
                ->orWhereIn('id', ScheduleRoutine::select('grade_id')->whereHas('participants', fn ($p) => $p->whereKey($id))))
            ->get()
            ->filter(fn (ScheduleGrade $grade) => $grade->progressOn())
            ->sortBy(fn (ScheduleGrade $grade) => $grade->label())
            ->values();
    }

    private function month(Request $request): Carbon
    {
        $wanted = (string) ($request->query('bulan') ?? $request->input('bulan'));

        return preg_match('/^\d{4}-\d{2}$/', $wanted) && ($m = Carbon::createFromFormat('!Y-m', $wanted))->between(today()->startOfMonth()->subMonthsNoOverflow(11), today())
            ? $m
            : today()->startOfMonth();
    }
}
