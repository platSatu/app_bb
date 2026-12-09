<?php

namespace App\Http\Controllers\Schedule;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Schedule\Concerns\InScheduleArea;
use App\Models\Invoice;
use App\Models\ScheduleAttendance;
use App\Models\ScheduleGrade;
use App\Models\ScheduleRoom;
use App\Models\ScheduleRoutine;
use App\Models\ScheduleSession;
use App\Models\ScheduleStudent;
use App\Models\ScheduleTeacher;
use App\Models\UserBranch;
use App\Services\Schedule\ScheduleBillingService;
use App\Services\Schedule\ScheduleRoutineService;
use App\Support\Menu;
use App\Support\XlsxExport;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;
use RuntimeException;

/** Jadwal rutin: bulanan (lanjut lewat Duplikat) atau paket privat berpola. Branch selalu mengikuti grade yang dipilih. */
class RoutineController extends Controller
{
    use InScheduleArea;

    public function __construct(private readonly ScheduleRoutineService $routines)
    {
    }

    public function index(Request $request): View|RedirectResponse
    {
        $user = $request->user();

        if (! $this->isAdmin($request) && ! UserBranch::where('user_id', $user->getKey())->exists()) {
            return $this->branchRequired();
        }

        $search = trim((string) $request->query('search'));
        $month = $this->month($request);

        $routines = ScheduleRoutine::accessibleBy($user)
            // Jadwal yang berlaku di bulan yang dipilih (jadwal lama tanpa tanggal akhir ikut tampil).
            ->whereDate('starts_on', '<=', $month->copy()->endOfMonth())
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', $month))
            ->with(['branch:id,name,company_id', 'branch.company:id,name', 'teacher:id,name', 'room:id,name', 'students:id,name', ...ScheduleRoutine::LABEL_WITH])
            ->withCount(['sessions as upcoming_count' => fn ($q) => $q->where('status', ScheduleSession::STATUS_SCHEDULED)->where('start_at', '>', now()),
                'sessions as done_count' => fn ($q) => $q->where('status', ScheduleSession::STATUS_DONE)])
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w
                ->whereHas('teacher', fn ($t) => $t->where('name', 'like', "%{$search}%"))
                ->orWhereHas('students', fn ($s) => $s->where('name', 'like', "%{$search}%"))
                ->orWhereHas('grade', fn ($g) => $g->where('name', 'like', "%{$search}%"))))
            ->when($request->query('teacher'), fn ($q, $id) => $q->where('teacher_id', $id))
            ->when($request->query('student'), fn ($q, $id) => $q->whereHas('students', fn ($s) => $s->whereKey($id)))
            ->when($request->query('grade'), fn ($q, $id) => $q->where('grade_id', $id))
            ->when($request->query('day'), fn ($q, $day) => $q->where('day_of_week', $day))
            ->when($request->query('status'), fn ($q, $status) => $q->where('status', $status))
            ->orderBy('day_of_week')
            ->orderBy('start_time')
            ->get();

        // Papan mingguan per ruangan: tiap ruangan satu tab, di dalamnya tab Minggu 1-5, isinya
        // kartu yang disusun ke bawah per hari. Kartu diletakkan menurut TANGGAL SESINYA, bukan
        // menurut pola -- jadi pertemuan yang dipindah muncul di hari barunya, lengkap dengan
        // keterangan asalnya. Satu sumber, satu tempat: jadwal sama dilihat dari mana pun.
        // Minggu = minggu kalender Minggu-Sabtu, sama seperti kalender di laptop/HP (19 November 2026; sebelumnya
        // Senin-Minggu). Minggu 1 = minggu yang memuat tanggal 1; tanggal di luar bulan ini tampil tapi nonaktif.
        $firstSunday = $month->copy()->startOfMonth()->startOfWeek(Carbon::SUNDAY);
        // Patokan tempat kursus: Minggu 1 s/d Minggu 5 saja (19 November 2026). Bulan yang butuh baris ke-6
        // (mis. Nov 2026: 1 Nov hari Minggu, 30 Nov hari Senin) tidak dibuatkan tab ke-6; tanggal sisanya tetap ada
        // di menu Sesi & Absensi.
        $weekCount = min(5, (int) ceil(((int) round($firstSunday->diffInDays($month->copy()->endOfMonth()->startOfDay())) + 1) / 7));
        $weekOf = fn (Carbon $date) => intdiv((int) round($firstSunday->diffInDays($date->copy()->startOfDay())), 7) + 1;

        $sessions = ScheduleSession::whereIn('routine_id', $routines->pluck('id'))
            ->whereBetween('date', [$month->copy()->startOfMonth(), $month->copy()->endOfMonth()])
            ->get(['id', 'routine_id', 'date', 'start_at', 'end_at', 'status', 'moved_at'])
            // groupBy, bukan keyBy: satu jadwal bisa punya 2 pertemuan di minggu yang sama (mis. pertemuan
            // minggu 2 dipindah ke minggu 3). Dengan keyBy salah satunya tertimpa dan hilang dari papan.
            ->groupBy(fn ($session) => $session->routine_id.'@'.$weekOf($session->date));

        $board = $routines->groupBy(fn ($routine) => (string) $routine->room_id)
            ->map(function ($rows) use ($sessions, $month, $firstSunday, $weekCount) {
                $weeks = [];

                for ($week = 1; $week <= $weekCount; $week++) {
                    $weekStart = $firstSunday->copy()->addWeeks($week - 1);
                    $days = [];

                    foreach ($rows as $routine) {
                        // Tiap pertemuan di minggu ini jadi satu kartu; tanpa pertemuan = satu kartu pola (null).
                        foreach ($sessions->get($routine->id.'@'.$week)?->all() ?? [null] as $session) {
                            $entry = $this->weekEntry($routine, $session, $weekStart, $month);

                            if ($entry) {
                                $days[$entry['day']][] = $entry;
                            }
                        }
                    }

                    $weeks[$week] = collect($days)->sortKeys()
                        ->map(fn ($list) => collect($list)->sortBy('time')->values());
                }

                return ['room' => $rows->first()->room, 'count' => $rows->count(), 'weeks' => $weeks];
            })
            ->sortBy(fn ($group) => $group['room']?->name ?? '')
            ->values();

        return view('schedule.routines.index', [...$this->shared($request),
            'items' => $routines, 'board' => $board, 'month' => $month, 'copyPending' => $this->copyPending($request, $month),
            'quotaAlerts' => $this->quotaAlerts($request),
            // Tab minggu: Senin awal tiap minggu, dan minggu yang dibuka pertama (minggu ini kalau bulannya bulan ini).
            'weekStarts' => collect(range(1, $weekCount))->mapWithKeys(fn ($week) => [$week => $firstSunday->copy()->addWeeks($week - 1)]),
            'activeWeek' => $month->isSameMonth(today()) ? min($weekCount, $weekOf(today())) : 1]);
    }

    /**
     * Branch yang kuota murid aktifnya hampir penuh / penuh (PlanLimits::WARN_PERCENT), untuk pengingat di atas daftar jadwal.
     * Superadmin tidak diberi pengingat (bukan pembeli paket).
     *
     * @return list<array{branch: string, quota: array}>
     */
    private function quotaAlerts(Request $request): array
    {
        if ($this->isAdmin($request) || ! $this->canManage($request)) {
            return [];
        }

        $limits = app(\App\Services\Subscription\PlanLimits::class);
        $branchIds = ScheduleRoutine::accessibleBy($request->user(), Menu::ABILITY_MANAGE)->distinct()->pluck('branch_id');

        return UserBranch::whereKey($branchIds)->orderBy('name')->get(['id', 'name'])
            ->map(fn (UserBranch $branch) => ['branch' => $branch->name, 'quota' => $limits->studentQuota($branch->getKey())])
            ->filter(fn ($row) => $row['quota'] && $row['quota']['warn'])
            ->values()->all();
    }

    /**
     * Tombol "Salin ke bulan berikutnya": berapa jadwal bulanan aktif di bulan ini yang BELUM punya salinan di bulan
     * berikutnya. Aturan "sudah ada" sama dengan ScheduleRoutineService::duplicate() (branch, grade, pengajar, hari, jam).
     * 0 = sudah disalin semua (atau tidak ada yang bisa disalin), tombolnya dinonaktifkan.
     */
    private function copyPending(Request $request, Carbon $month): int
    {
        $next = $month->copy()->addMonthNoOverflow()->startOfMonth()->toDateString();

        return ScheduleRoutine::accessibleBy($request->user(), Menu::ABILITY_MANAGE)->active()
            ->whereNull('pattern')
            ->whereDate('starts_on', '>=', $month)->whereDate('starts_on', '<=', $month->copy()->endOfMonth())
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('schedule_routines as copies')
                ->whereColumn('copies.branch_id', 'schedule_routines.branch_id')
                ->whereColumn('copies.grade_id', 'schedule_routines.grade_id')
                ->whereColumn('copies.teacher_id', 'schedule_routines.teacher_id')
                ->whereColumn('copies.day_of_week', 'schedule_routines.day_of_week')
                ->whereColumn('copies.start_time', 'schedule_routines.start_time')
                ->whereDate('copies.starts_on', $next))
            ->count();
    }

    /** Salin satu jadwal ke bulan berikutnya (murid yang masih aktif ikut). */
    public function duplicate(Request $request, string $routine): RedirectResponse
    {
        try {
            $copy = $this->routines->duplicate($this->find($request, $routine));
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Jadwal disalin ke '.$copy->monthLabel().' bersama '.$copy->students()->count().' murid aktif.');
    }

    /** Salin semua jadwal aktif di bulan yang dipilih ke bulan berikutnya. Yang sudah ada / bentrok dilewati & dilaporkan. */
    public function duplicateMonth(Request $request): RedirectResponse
    {
        $month = $this->month($request);
        $done = 0;
        $skipped = [];

        ScheduleRoutine::accessibleBy($request->user(), Menu::ABILITY_MANAGE)->active()->with(ScheduleRoutine::LABEL_WITH)
            ->whereNull('pattern') // jadwal paket tidak diduplikat
            ->whereDate('starts_on', '>=', $month)->whereDate('starts_on', '<=', $month->copy()->endOfMonth())
            ->get()->each(function (ScheduleRoutine $routine) use (&$done, &$skipped) {
                try {
                    $this->routines->duplicate($routine);
                    $done++;
                } catch (RuntimeException $e) {
                    $skipped[] = $e->getMessage();
                }
            });

        $next = $month->copy()->addMonthNoOverflow()->translatedFormat('F Y');

        return back()->with($done ? 'success' : 'info', "{$done} jadwal disalin ke {$next}.".($skipped ? ' Dilewati: '.implode(' · ', array_slice($skipped, 0, 5)).(count($skipped) > 5 ? ' …' : '') : ''));
    }

    /**
     * Rekap bulanan per jadwal: peserta (masuk/keluar), kehadiran per tanggal, honor, dan tagihan. Bulanan = prorata
     * (harga grade ÷ pertemuan/bulan × sesi yang diikuti, maksimal harga sebulan); paket = harga penuh di bulan mulainya. ?export=1 = Excel.
     * Ditampilkan per pengajar › Grade › jadwal; ?pengajar=id menyaring tampilan & Excel ke satu pengajar.
     */
    public function recap(Request $request): View|StreamedResponse
    {
        $month = $this->month($request);
        $period = $month->format('Y-m');

        $routines = ScheduleRoutine::accessibleBy($request->user())
            // Grade ditulis lengkap (bukan LABEL_WITH) supaya kolom harga & pertemuan ikut termuat.
            ->withCount(['sessions as done_count' => fn ($q) => $q->where('status', ScheduleSession::STATUS_DONE)])
            ->with(['teacher:id,name', 'grade:id,name,billing,price,meetings_per_month,category_id', 'grade.category:id,name,subject_id', 'grade.category.subject:id,name',
                'participants' => fn ($q) => $q->orderBy('name'),
                'sessions' => fn ($q) => $q->where('period', $period)->orderBy('start_at')->with('attendances:id,session_id,student_id,status,teacher_fee')])
            ->whereHas('sessions', fn ($q) => $q->where('period', $period))
            ->orderBy('day_of_week')->orderBy('start_time')->get();

        $rows = $routines->map(function (ScheduleRoutine $routine) use ($month) {
            $sessions = $routine->sessions->values();
            $price = (int) $routine->grade?->price;
            $meetings = max(1, (int) $routine->grade?->meetings_per_month);
            // Paket: harga penuh, ditagih sekali di bulan mulainya.
            $package = $routine->isPackage() ? ($routine->starts_on->isSameMonth($month) ? $price : 0) : null;

            return ['routine' => $routine, 'sessions' => $sessions, 'students' => $routine->participants->map(function ($student) use ($sessions, $price, $meetings, $package) {
                $marks = $sessions->map(fn ($session) => $session->attendances->firstWhere('student_id', $student->id));
                $followed = $sessions->filter(fn ($session, $i) => $marks[$i] && $session->status !== ScheduleSession::STATUS_CANCELLED)->count();

                return [
                    'student' => $student,
                    'joined_on' => $student->pivot->joined_on,
                    'left_on' => $student->pivot->left_on,
                    'marks' => $marks,
                    'present' => $marks->filter(fn ($a) => $a?->status === ScheduleAttendance::STATUS_PRESENT)->count(),
                    'followed' => $followed,
                    'charge' => $package ?? (int) min($price, round($price / $meetings * $followed)),
                    'teacher_fee' => (int) $marks->sum(fn ($a) => $a?->teacher_fee),
                ];
            })];
        });

        // Status bayar dari tagihan yang dibuat lewat Murid › Buat Tagihan (tanda: external_id invoice).
        $keys = $rows->flatMap(fn ($row) => $row['students']->map(fn ($s) => ScheduleBillingService::key($s['student']->id, $row['routine'], $month)));
        $paid = Invoice::whereIn('external_id', $keys->all() ?: ['-'])->where('status', '!=', Invoice::STATUS_CANCELLED)->pluck('status', 'external_id');
        $rows = $rows->map(fn ($row) => [...$row, 'students' => $row['students']->map(fn ($s) => [...$s,
            'bill' => $paid[ScheduleBillingService::key($s['student']->id, $row['routine'], $month)] ?? null])]);

        // Tampilan per pengajar (tab ?pengajar=id); angka tidak berubah, hanya disaring & dikelompokkan pengajar › Grade.
        $tabs = $rows->map(fn ($row) => $row['routine']->teacher)->filter()->unique('id')->sortBy('name')->mapWithKeys(fn ($t) => [$t->id => $t->name])->all();
        $active = array_key_exists((string) $request->query('pengajar'), $tabs) ? (string) $request->query('pengajar') : null;
        $rows = $active ? $rows->filter(fn ($row) => $row['routine']->teacher_id === $active)->values() : $rows;

        if ($request->boolean('export')) {
            $date = fn ($value, $empty) => $value ? Carbon::parse($value)->format('d/m/Y') : $empty;

            return XlsxExport::download('rekap-jadwal-'.$period.($active ? '-'.\Illuminate\Support\Str::slug($tabs[$active]) : ''), ['Jadwal', 'Pengajar', 'Murid', 'Masuk', 'Keluar', 'Sesi diikuti', 'Hadir', 'Tagihan', 'Status bayar', 'Honor pengajar'],
                $rows->flatMap(fn ($row) => $row['students']->map(fn ($s) => [
                    $row['routine']->label().($row['routine']->isPackage() ? ' · Paket '.$row['routine']->done_count.'/'.$row['routine']->grade?->meetings_per_month : ''), $row['routine']->teacher?->name, $s['student']->name, $date($s['joined_on'], 'awal'), $date($s['left_on'], '-'),
                    $s['followed'], $s['present'], $s['charge'], $s['bill'] ? (Invoice::STATUS_LABELS[$s['bill']] ?? $s['bill']) : 'Belum ditagih', $s['teacher_fee'],
                ])));
        }

        return view('schedule.routines.recap', [...$this->shared($request), 'month' => $month, 'tabs' => $tabs, 'active' => $active, 'rows' => $rows,
            'groups' => $rows->sortBy(fn ($row) => ($row['routine']->teacher?->name ?? '~').'|'.$row['routine']->grade?->label())
                ->groupBy(fn ($row) => (string) $row['routine']->teacher_id)
                ->map(fn ($teacherRows) => $teacherRows->groupBy(fn ($row) => (string) $row['routine']->grade_id))]);
    }


    public function create(Request $request): View|RedirectResponse
    {
        $grade = $request->query('grade')
            ? ScheduleGrade::accessibleBy($request->user(), Menu::ABILITY_MANAGE)->findOrFail($request->query('grade'))
            : null;

        if (! $grade && $this->isAdmin($request)) {
            return redirect()->route('superadmin.schedules.grades.index')->with('info', 'Pilih grade dulu, lalu klik tombol + Jadwal di barisnya.');
        }

        $routine = new ScheduleRoutine([
            'grade_id' => $grade?->getKey(),
            'room_id' => $grade?->category?->subject?->room_id,
            'duration_minutes' => $grade?->duration_minutes ?? 60,
            'capacity' => 1,
            'starts_on' => $this->month($request),
            'status' => ScheduleRoutine::STATUS_ACTIVE,
        ]);

        $options = $this->options($request, $grade?->branch_id);

        if ($options['grades']->isEmpty()) {
            return redirect()->route($this->routes($request).'.grades.index')->with('info', 'Buat grade dulu ya (Ruangan › Bidang › Kategori › Grade), setelah itu jadwal bisa dibuat.');
        }

        return $this->form($request, $routine, $options);
    }

    public function store(Request $request): RedirectResponse
    {
        return $this->save($request, new ScheduleRoutine(), 'Jadwal berhasil dibuat dan sesinya sudah disiapkan sampai akhir bulan depan.');
    }

    /**
     * Isi Murid: pilih satu murid, lalu centang jam mana saja yang dia ambil di grade & bulan ini.
     * Kebalikan dari form jadwal (yang mulai dari jadwal lalu mencari murid), supaya mendaftarkan
     * murid baru tidak perlu membuka jadwal satu per satu.
     */
    public function fill(Request $request): View|RedirectResponse
    {
        $grade = $request->query('grade')
            ? ScheduleGrade::accessibleBy($request->user(), Menu::ABILITY_MANAGE)->find($request->query('grade'))
            : null;

        if (! $grade) {
            return redirect()->route($this->routes($request).'.grades.index')->with('info', 'Pilih grade dulu, lalu klik tombol Murid di barisnya.');
        }

        $month = $this->month($request);

        return view('schedule.routines.fill', [
            ...$this->shared($request),
            'grade' => $grade,
            'month' => $month,
            // Datang dari papan ketersediaan: muridnya sudah ditentukan, jadi langsung dipilihkan.
            'selectedStudent' => (string) $request->query('student', ''),
            'routines' => $this->slotsOf($request, $grade, $month),
            'students' => ScheduleStudent::accessibleBy($request->user())
                ->where('branch_id', $grade->branch_id)
                ->orderBy('name')
                ->get(['id', 'name', 'status']),
        ]);
    }

    /** Simpan isian murid: hanya slot yang berubah yang disentuh, supaya sesi & absensi lain tidak ikut dibongkar. */
    public function storeFill(Request $request): RedirectResponse
    {
        $grade = ScheduleGrade::accessibleBy($request->user(), Menu::ABILITY_MANAGE)->find((string) $request->input('grade_id'));

        if (! $grade) {
            throw ValidationException::withMessages(['grade_id' => 'Grade tidak ditemukan.']);
        }

        $data = $request->validate([
            'student_id' => ['required', 'string', Rule::exists('schedule_students', 'id')->where('branch_id', $grade->branch_id)->where('status', 'active')],
            'month' => ['required', 'date_format:Y-m'],
            'routine_ids' => ['nullable', 'array'],
            'routine_ids.*' => ['string'],
        ], [
            'student_id.required' => 'Pilih muridnya dulu ya.',
            'student_id.exists' => 'Murid tidak ditemukan atau sedang tidak aktif.',
        ], ['student_id' => 'murid', 'month' => 'bulan']);

        $studentId = $data['student_id'];
        $chosen = $data['routine_ids'] ?? [];
        $month = Carbon::createFromFormat('!Y-m', $data['month']);
        $changed = 0;

        try {
            DB::transaction(function () use ($request, $grade, $month, $studentId, $chosen, &$changed) {
                foreach ($this->slotsOf($request, $grade, $month) as $routine) {
                    $ids = $routine->students->pluck('id')->all();
                    $has = in_array($studentId, $ids, true);
                    $want = in_array($routine->getKey(), $chosen, true);

                    if ($has === $want) {
                        continue;
                    }

                    $this->routines->save(
                        $routine,
                        $routine->only(['grade_id', 'teacher_id', 'room_id', 'day_of_week', 'capacity', 'duration_minutes', 'start_time', 'pattern', 'starts_on', 'ends_on', 'status', 'notes']),
                        $want ? [...$ids, $studentId] : array_values(array_diff($ids, [$studentId]))
                    );
                    $changed++;
                }
            });
        } catch (RuntimeException $e) {
            return back()->withInput()->with('error', 'Tidak ada yang diubah. '.$e->getMessage());
        }

        return redirect()->route($this->routes($request).'.routines.fill', ['grade' => $grade->getKey(), 'month' => $data['month']])
            ->with($changed ? 'success' : 'info', $changed
                ? $changed.' slot diperbarui. Sesinya ikut disesuaikan, dan tagihan bulan ini dihitung dari sisa pertemuan.'
                : 'Tidak ada perubahan.');
    }

    /** Slot satu grade di satu bulan, urut hari lalu jam. */
    private function slotsOf(Request $request, ScheduleGrade $grade, Carbon $month)
    {
        return ScheduleRoutine::accessibleBy($request->user(), Menu::ABILITY_MANAGE)
            ->where('grade_id', $grade->getKey())
            ->whereNull('pattern')
            ->whereDate('starts_on', '>=', $month->copy()->startOfMonth())
            ->whereDate('starts_on', '<=', $month->copy()->endOfMonth())
            ->with(['teacher:id,name', 'room:id,name', 'students:id,name'])
            ->orderBy('day_of_week')
            ->orderBy('start_time')
            ->get();
    }

    public function edit(Request $request, string $routine): View
    {
        $model = $this->find($request, $routine);

        return $this->form($request, $model, $this->options($request, $model->branch_id));
    }

    public function update(Request $request, string $routine): RedirectResponse
    {
        return $this->save($request, $this->find($request, $routine), 'Jadwal berhasil diperbarui. Sesi mendatang yang belum diabsen ikut disesuaikan.');
    }

    public function destroy(Request $request, string $routine): RedirectResponse
    {
        try {
            $this->routines->delete($this->find($request, $routine));
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Jadwal beserta sesi yang belum berjalan sudah dihapus.');
    }

    private function save(Request $request, ScheduleRoutine $routine, string $message): RedirectResponse
    {
        $grade = ScheduleGrade::accessibleBy($request->user(), Menu::ABILITY_MANAGE)
            ->when($routine->exists, fn ($q) => $q->where('branch_id', $routine->branch_id))
            ->find((string) $request->input('grade_id'));

        if (! $grade) {
            throw ValidationException::withMessages(['grade_id' => 'Pilih grade dari daftar yang tersedia.']);
        }

        $branchId = $grade->branch_id;
        $inBranch = fn (string $table) => Rule::exists($table, 'id')->where('branch_id', $branchId)->where('status', 'active');
        $days = Rule::in(array_keys(ScheduleRoutine::DAYS));

        // Bulanan: hari + bulan. Paket (privat): tanggal mulai + pola pertemuan.
        $timing = $grade->isPackage() ? [
            'pattern_type' => ['required', Rule::in(array_keys(ScheduleRoutine::PATTERN_LABELS))],
            'starts_on' => ['exclude_if:pattern_type,manual', 'required', 'date'],
            'pattern_days' => ['exclude_unless:pattern_type,weekly', 'required', 'array', 'min:1'],
            'pattern_days.*' => ['integer', $days],
            'pattern_every' => ['exclude_unless:pattern_type,interval', 'required', 'integer', 'min:1', 'max:60'],
            'pattern_dates' => ['exclude_unless:pattern_type,manual', 'required', 'array', 'max:'.$grade->meetings_per_month],
            'pattern_dates.*' => ['nullable', 'date'],
        ] : [
            'day_of_week' => ['required', 'integer', $days],
            'month' => ['required', 'date_format:Y-m'],
            'capacity' => ['required', 'integer', 'min:1', 'max:100'],
        ];

        $data = $request->validate([
            'teacher_id' => ['required', 'string', $inBranch('schedule_teachers')],
            'room_id' => ['required', 'string', $inBranch('schedule_rooms')],
            'start_time' => ['required', 'date_format:H:i'],
            'duration_minutes' => ['required', 'integer', 'min:15', 'max:600'],
            'student_ids' => ['nullable', 'array'],
            'student_ids.*' => ['string', 'distinct', $inBranch('schedule_students')],
            'status' => ['required', Rule::in(array_keys(ScheduleRoutine::STATUS_LABELS))],
            'notes' => ['nullable', 'string', 'max:1000'],
            ...$timing,
        ], [
            'teacher_id.exists' => 'Pengajar tidak ditemukan atau sedang tidak aktif.',
            'room_id.exists' => 'Ruangan tidak ditemukan atau sedang tidak aktif.',
            'student_ids.*.exists' => 'Ada murid yang tidak ditemukan atau sedang tidak aktif.',
            'pattern_days.required' => 'Pilih minimal satu hari pertemuan.',
            'pattern_dates.required' => 'Isi tanggal-tanggal pertemuannya dulu.',
            'pattern_dates.max' => 'Paket ini hanya :max pertemuan, jadi tanggalnya maksimal :max.',
        ], [
            'teacher_id' => 'pengajar', 'room_id' => 'ruangan', 'day_of_week' => 'hari', 'start_time' => 'jam mulai',
            'duration_minutes' => 'durasi', 'capacity' => 'kapasitas', 'month' => 'bulan', 'starts_on' => 'tanggal mulai',
            'pattern_type' => 'pola pertemuan', 'pattern_every' => 'jarak hari', 'pattern_dates.*' => 'tanggal pertemuan',
        ]);

        $data = [...collect($data)->except(['month', 'pattern_type', 'pattern_days', 'pattern_every', 'pattern_dates'])->all(), ...$this->timing($grade, $data)];

        if (! $grade->teachers()->whereKey($data['teacher_id'])->exists()) {
            throw ValidationException::withMessages(['teacher_id' => 'Pengajar ini belum ditandai mengajar grade '.$grade->name.'. Centang dulu di menu Pengajar.']);
        }

        $routine->forceFill(['branch_id' => $branchId]);

        try {
            $this->routines->save($routine, ['grade_id' => $grade->getKey(), ...collect($data)->except('student_ids')->all()], $data['student_ids'] ?? []);
        } catch (RuntimeException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->route($this->routes($request).'.routines.index')->with('success', $message);
    }

    /**
     * Waktu berlaku jadwal.
     *  - Bulanan: satu bulan penuh (bulan berikutnya lewat Duplikat).
     *  - Paket: privat (kapasitas 1), mulai tanggal pilihan, pola disimpan; akhirnya diisi otomatis = sesi terakhir.
     */
    private function timing(ScheduleGrade $grade, array $data): array
    {
        if (! $grade->isPackage()) {
            $start = Carbon::createFromFormat('!Y-m', $data['month']);

            return ['pattern' => null, 'starts_on' => $start->toDateString(), 'ends_on' => $start->copy()->endOfMonth()->toDateString()];
        }

        $pattern = match ($data['pattern_type']) {
            'weekly' => ['type' => 'weekly', 'days' => collect($data['pattern_days'])->map(fn ($d) => (int) $d)->unique()->sort()->values()->all()],
            'interval' => ['type' => 'interval', 'every' => (int) $data['pattern_every']],
            'manual' => ['type' => 'manual', 'dates' => collect($data['pattern_dates'])->filter()->map(fn ($d) => Carbon::parse($d)->toDateString())->unique()->sort()->values()->all()],
        };

        if ($pattern['type'] === 'manual' && $pattern['dates'] === []) {
            throw ValidationException::withMessages(['pattern_dates' => 'Isi tanggal-tanggal pertemuannya dulu.']);
        }

        $start = Carbon::parse($pattern['type'] === 'manual' ? $pattern['dates'][0] : $data['starts_on']);

        return [
            'pattern' => $pattern,
            'starts_on' => $start->toDateString(),
            'ends_on' => null,
            'capacity' => 1,
            'day_of_week' => $pattern['type'] === 'weekly' ? $pattern['days'][0] : $start->dayOfWeekIso,
        ];
    }

    /** Pilihan form; superadmin hanya melihat data branch jadwal ini. */
    private function options(Request $request, ?string $branchId): array
    {
        $user = $request->user();
        $scoped = fn ($query) => $query->accessibleBy($user)
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when(! $branchId && $user->isPlatformTeam(), fn ($q) => $q->whereRaw('1 = 0'));

        return [
            'grades' => $scoped(ScheduleGrade::query())->with(['branch:id,name', 'teachers:id', 'category.subject:id,name,room_id', 'category:id,name,subject_id'])->get()->sortBy(fn ($g) => $g->label())->values(),
            'teachers' => $scoped(ScheduleTeacher::query())->orderBy('name')->get(['id', 'name', 'branch_id', 'status']),
            'rooms' => $scoped(ScheduleRoom::query())->orderBy('name')->get(['id', 'name', 'branch_id', 'status']),
            'students' => $scoped(ScheduleStudent::query())->orderBy('name')->get(['id', 'name', 'phone', 'branch_id', 'status']),
        ];
    }

    /**
     * Papan ketersediaan untuk form Edit: slot lain di ruangan & bulan yang sama, lengkap dengan
     * isinya. Hanya penunjuk, tidak bisa diklik -- supaya sebelum memindahkan hari/jam terlihat
     * dulu mana yang sudah terpakai dan mana yang masih kosong.
     */
    private function availability(Request $request, ScheduleRoutine $routine): ?array
    {
        if (! $routine->exists || ! $routine->room_id || $routine->isPackage()) {
            return null;
        }

        $month = $routine->starts_on->copy();

        $rows = ScheduleRoutine::accessibleBy($request->user())
            ->where('room_id', $routine->room_id)
            ->whereNull('pattern')
            ->whereDate('starts_on', '>=', $month->copy()->startOfMonth())
            ->whereDate('starts_on', '<=', $month->copy()->endOfMonth())
            ->with(['grade:id,name', 'teacher:id,name', 'students:id,name'])
            ->orderBy('start_time')
            ->get();

        return [
            'room' => $routine->room,
            'month' => $month,
            'times' => $rows->sortBy('start_time')->unique('start_time')
                ->map(fn ($row) => ['value' => $row->start_time, 'label' => $row->timeRange()])
                ->values(),
            'cells' => $rows->groupBy(fn ($row) => $row->day_of_week.'@'.$row->start_time),
        ];
    }

    private function form(Request $request, ScheduleRoutine $routine, array $options): View
    {
        return view('schedule.routines.form', [
            'availability' => $this->availability($request, $routine),
            ...$this->shared($request),
            ...$options,
            'item' => $routine,
            'selectedStudents' => collect(old('student_ids', $routine->exists ? $routine->students()->pluck('schedule_students.id')->all() : [])),
        ]);
    }

    private function shared(Request $request): array
    {
        return ['resource' => 'routines', 'routes' => $this->routes($request), 'isAdmin' => $this->isAdmin($request), 'canManage' => $this->canManage($request)];
    }

    /** Bulan dari ?month=YYYY-MM (bawaan: bulan ini). */
    /**
     * Satu kartu untuk satu jadwal di satu minggu. Kalau pertemuannya ada, kartu diletakkan di hari
     * & jam sesi itu (pindahan ikut pindah kartunya). Kalau belum ada, kartu memakai hari & jam pola
     * beserta alasannya. Minggu yang harinya memang tidak ada di bulan itu tidak dibuatkan kartu.
     */
    private function weekEntry(ScheduleRoutine $routine, ?ScheduleSession $session, Carbon $weekStart, Carbon $month): ?array
    {
        $nominal = $weekStart->copy()->addDays(($routine->day_of_week - $weekStart->dayOfWeekIso + 7) % 7);
        $time = substr((string) $routine->start_time, 0, 5);

        if (! $session) {
            if (! $nominal->isSameMonth($month)) {
                return null;
            }

            return ['routine' => $routine, 'session' => null, 'day' => $routine->day_of_week, 'time' => $time,
                'date' => $nominal, 'from' => null, 'reason' => $routine->students->isEmpty()
                    ? 'Belum ada murid di jam ini'
                    : ($nominal->lt(today()) ? 'Tanggalnya sudah lewat' : 'Jatah pertemuan bulan ini sudah terpakai')];
        }

        $day = $session->date->dayOfWeekIso;
        $start = $session->start_at->format('H:i');
        $moved = $day !== $routine->day_of_week || $start !== $time;

        return ['routine' => $routine, 'session' => $session, 'day' => $day, 'time' => $start,
            'date' => $session->date, 'reason' => null,
            'from' => $moved ? (ScheduleRoutine::DAYS[$routine->day_of_week] ?? '-').' '.str_replace(':', '.', $time) : null];
    }

    private function month(Request $request): Carbon
    {
        $value = (string) $request->input('month');

        return preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $value) ? Carbon::createFromFormat('!Y-m', $value) : today()->startOfMonth();
    }

    private function find(Request $request, string $id): ScheduleRoutine
    {
        return ScheduleRoutine::accessibleBy($request->user(), Menu::ABILITY_MANAGE)->findOrFail($id);
    }
}
