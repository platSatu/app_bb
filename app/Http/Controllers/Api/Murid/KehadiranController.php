<?php

namespace App\Http\Controllers\Api\Murid;

use App\Models\ScheduleAttendance;
use App\Models\ScheduleSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/** Riwayat hadir/izin/alpa dari les yang sudah selesai (sama dengan portal web › Kehadiran). ?bulan=YYYY-MM opsional. */
class KehadiranController extends BaseController
{
    public function __invoke(Request $request): JsonResponse
    {
        $ids = $this->pick($request, $this->myStudents($request));
        $data = $request->validate(['bulan' => ['nullable', 'date_format:Y-m']]);
        $month = isset($data['bulan']) ? Carbon::createFromFormat('!Y-m', $data['bulan']) : null;

        $query = ScheduleAttendance::whereIn('student_id', $ids)
            ->where('status', '!=', ScheduleAttendance::STATUS_PENDING)
            ->whereHas('session', fn ($q) => $q->where('status', ScheduleSession::STATUS_DONE)
                ->when($month, fn ($m) => $m->whereBetween('start_at', [$month, $month->copy()->endOfMonth()])));

        $items = (clone $query)
            ->with(['student:id,name', ...collect(self::SESSION_WITH)->map(fn ($relation) => 'session.'.$relation)->all()])
            ->orderByDesc(ScheduleSession::select('start_at')->whereColumn('schedule_sessions.id', 'schedule_attendances.session_id'))
            ->paginate(20);

        $summary = (clone $query)->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        return $this->page($items, fn ($attendance) => [
            'id' => $attendance->getKey(),
            'student' => ['id' => $attendance->student_id, 'name' => $attendance->student?->name],
            'status' => $attendance->status,
            'status_label' => $attendance->statusLabel(),
            'session' => self::session($attendance->session),
        ], [
            'month' => $month?->format('Y-m'),
            'summary' => collect([ScheduleAttendance::STATUS_PRESENT, ScheduleAttendance::STATUS_EXCUSED, ScheduleAttendance::STATUS_ABSENT])
                ->mapWithKeys(fn ($status) => [$status => (int) ($summary[$status] ?? 0)])->all(),
        ]);
    }
}
