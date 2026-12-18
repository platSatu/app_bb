<?php

namespace App\Http\Controllers\Api\Murid;

use App\Models\Invoice;
use App\Models\ScheduleAttendance;
use App\Models\ScheduleProgress;
use App\Models\ScheduleSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Ringkasan halaman Beranda: les berikutnya, tagihan belum lunas, rekor hadir berturut-turut, dan progres terbaru. */
class BerandaController extends BaseController
{
    public function __invoke(Request $request): JsonResponse
    {
        $students = $this->myStudents($request);
        $ids = $this->pick($request, $students);

        $next = $this->studentSessions(collect($ids))
            ->where('status', ScheduleSession::STATUS_SCHEDULED)
            ->where('end_at', '>=', now())
            ->orderBy('start_at')
            ->first();

        $unpaid = TagihanController::query($students->whereIn('id', $ids))->where('status', Invoice::STATUS_UNPAID)->with('category')->get();

        return $this->ok([
            'next_session' => $next ? self::session($next) : null,
            'unpaid' => ['count' => $unpaid->count(), 'total' => $unpaid->sum(fn (Invoice $invoice) => $invoice->totalDue())],
            'streaks' => collect($ids)->map(fn ($id) => ['student_id' => $id, 'present' => self::streak($id)])->values()->all(),
            'progress' => ScheduleProgress::history($ids, true)->map(function ($reports) {
                $latest = $reports->first();

                return [
                    'student_id' => $latest->student_id,
                    'grade' => $latest->grade->label(),
                    'period' => $latest->period->format('Y-m'),
                    'period_label' => $latest->period->translatedFormat('F Y'),
                    'average' => $latest->average(),
                ];
            })->values()->all(),
        ]);
    }

    /** Hadir berturut-turut di les yang sudah selesai, dihitung dari yang terbaru (izin/alpa memutus rekor). */
    private static function streak(string $studentId): int
    {
        $statuses = ScheduleAttendance::where('student_id', $studentId)
            ->where('status', '!=', ScheduleAttendance::STATUS_PENDING)
            ->whereHas('session', fn ($q) => $q->where('status', ScheduleSession::STATUS_DONE))
            ->orderByDesc(ScheduleSession::select('start_at')->whereColumn('schedule_sessions.id', 'schedule_attendances.session_id'))
            ->limit(50)
            ->pluck('status');

        $count = $statuses->search(fn ($status) => $status !== ScheduleAttendance::STATUS_PRESENT);

        return $count === false ? $statuses->count() : $count;
    }
}
