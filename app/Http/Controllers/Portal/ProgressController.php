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
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Progres murid di portal.
 *  - Pengajar: isi nilai akhir bulan untuk murid yang ia ajar bulan itu, di Bidang yang progresnya aktif.
 *    Bulan berjalan & bulan lalu saja (batas isi tanggal 5), murid & Bidang selalu dicek dari sesi miliknya.
 *  - Orang tua / murid: riwayat progres anaknya sendiri, hanya Bidang yang diizinkan tampil.
 */
class ProgressController extends Controller
{
    use InPortal;

    public function index(Request $request): View
    {
        $month = $this->month($request);
        $rows = $this->taught($request, $month)->get()
            ->filter(fn ($a) => $a->session?->grade?->category?->subject?->progressOn())
            ->unique(fn ($a) => $a->student_id.'|'.$a->session->grade->category->subject_id)
            ->sortBy(fn ($a) => $a->session->grade->category->subject->name.'|'.$a->student?->name)
            ->values();

        $filled = ScheduleProgress::whereIn('student_id', $rows->pluck('student_id'))->whereDate('period', $month->toDateString())
            ->get(['student_id', 'subject_id'])->map(fn ($r) => $r->student_id.'|'.$r->subject_id)->flip();

        return view('portal.progress.index', [
            'groups' => $rows->groupBy(fn ($a) => $a->session->grade->category->subject->name),
            'filled' => $filled,
            'month' => $month,
            'months' => $this->months(),
        ]);
    }

    public function edit(Request $request, string $subject, string $student): View
    {
        $month = $this->month($request);
        $attendances = $this->forStudent($request, $month, $subject, $student);
        $first = $attendances->first();

        return view('portal.progress.edit', [
            'subject' => $first->session->grade->category->subject,
            'student' => $first->student,
            'attendances' => $attendances,
            'report' => $this->report($subject, $student, $month),
            'month' => $month,
        ]);
    }

    public function save(Request $request, string $subject, string $student): RedirectResponse
    {
        $month = $this->month($request);
        $first = $this->forStudent($request, $month, $subject, $student)->first();
        $model = $first->session->grade->category->subject;
        $value = $model->progressIsNumber() ? ['integer', 'between:0,100'] : ['integer', Rule::in(array_keys($model->progressLevels()))];

        $data = $request->validate([
            'scores' => ['required', 'array'],
            ...collect($model->progressAspects())->mapWithKeys(fn ($name, $key) => ["scores.{$key}" => ['required', ...$value]])->all(),
            'summary' => ['nullable', 'string', 'max:255'],
        ], ['scores.*.required' => 'Beri nilai untuk setiap aspek ya.']);

        $report = $this->report($subject, $student, $month) ?? new ScheduleProgress();
        $report->forceFill([
            'student_id' => $student,
            'subject_id' => $subject,
            'period' => $month->toDateString(),
            'branch_id' => $first->session->branch_id,
            'teacher_id' => $first->session->teacher_id,
            'scores' => collect($data['scores'])->only(array_keys($model->progressAspects()))->map(fn ($v) => (int) $v)->all(),
            'summary' => filled($data['summary'] ?? null) ? trim($data['summary']) : null,
            'filled_by' => $request->user()->getKey(),
        ])->save();

        return redirect()->route('portal.progress', ['bulan' => $month->format('Y-m')])
            ->with('success', "Progres {$first->student?->name} ({$model->name}) bulan {$month->translatedFormat('F')} tersimpan.");
    }

    /** Orang tua / murid: riwayat progres per anak. */
    public function children(Request $request): View
    {
        $students = $this->students($request->user());
        $tabs = $this->tabs($students, fn ($s) => $s->name.($students->where('name', $s->name)->count() > 1 ? ' · '.$s->branch?->name : ''));
        $active = $this->selected($request, 'anak', $tabs);

        return view('portal.progress.children', [
            'groups' => ScheduleProgress::history($active ? [$active] : $students->modelKeys(), true),
            'tabs' => $tabs,
            'active' => $active,
            'hasStudents' => $students->isNotEmpty(),
        ]);
    }

    private function report(string $subject, string $student, Carbon $month): ?ScheduleProgress
    {
        return ScheduleProgress::where(['student_id' => $student, 'subject_id' => $subject])->whereDate('period', $month->toDateString())->first();
    }

    /** Absensi murid di sesi pengajar ini pada bulan tersebut (bukan sesi batal). */
    private function taught(Request $request, Carbon $month): Builder
    {
        $ids = $this->teachers($request->user())->where('status', ScheduleTeacher::STATUS_ACTIVE)->modelKeys();

        return ScheduleAttendance::whereHas('session', fn ($q) => $q->whereIn('teacher_id', $ids)
            ->where('status', '!=', ScheduleSession::STATUS_CANCELLED)
            ->whereBetween('start_at', [$month, $month->copy()->endOfMonth()]))
            ->with(['student:id,name', 'session:id,branch_id,teacher_id,grade_id,start_at,status', 'session.grade:id,name,category_id',
                'session.grade.category:id,subject_id', 'session.grade.category.subject:id,name,progress']);
    }

    /** Murid ini harus diajar pengajar ini di Bidang ini bulan itu, dan progres Bidangnya aktif; selain itu 404. */
    private function forStudent(Request $request, Carbon $month, string $subject, string $student): Collection
    {
        $attendances = $this->taught($request, $month)->where('student_id', $student)
            ->whereHas('session.grade.category', fn ($q) => $q->where('subject_id', $subject))
            ->get()
            ->sortBy(fn ($a) => $a->session->start_at)
            ->values();

        abort_if($attendances->isEmpty() || ! $attendances->first()->session->grade->category->subject->progressOn(), 404);

        return $attendances;
    }

    /** Bulan berjalan atau bulan lalu. Tanpa pilihan: sampai tanggal 5 masih bulan lalu. */
    private function month(Request $request): Carbon
    {
        $wanted = (string) ($request->query('bulan') ?? $request->input('bulan'));

        return collect($this->months())->first(fn ($m) => $m->format('Y-m') === $wanted)
            ?? (today()->day <= 5 ? today()->subMonthNoOverflow()->startOfMonth() : today()->startOfMonth());
    }

    private function months(): array
    {
        return [today()->subMonthNoOverflow()->startOfMonth(), today()->startOfMonth()];
    }
}
