<?php

namespace App\Http\Controllers\Api\Murid;

use App\Models\ScheduleProgress;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Raport / progres bulanan 12 bulan terakhir, satu kelompok per murid per Grade (sama dengan portal web › Perkembangan:
 * hanya Grade yang progresnya diizinkan tampil ke orang tua). Nilai juga dikirim dalam persen untuk grafik.
 */
class RaportController extends BaseController
{
    public function __invoke(Request $request): JsonResponse
    {
        $ids = $this->pick($request, $this->myStudents($request));

        return $this->ok([
            'groups' => ScheduleProgress::history($ids, true)->map(fn (Collection $reports) => self::group($reports))->values()->all(),
        ]);
    }

    /** @param  Collection<int, ScheduleProgress>  $reports  terbaru lebih dulu, Grade & murid sama */
    private static function group(Collection $reports): array
    {
        $first = $reports->first();
        $grade = $first->grade;
        $aspects = $grade->progressAspects();

        return [
            'student' => ['id' => $first->student_id, 'name' => $first->student?->name],
            'grade' => ['id' => $grade->getKey(), 'label' => $grade->label()],
            'scale' => $grade->progressIsNumber() ? 'number' : 'level',
            'levels' => $grade->progressIsNumber() ? null : $grade->progressLevels(),
            'aspects' => collect($aspects)->map(fn ($name, $key) => ['key' => $key, 'name' => $name])->values()->all(),
            'reports' => $reports->map(fn (ScheduleProgress $report) => [
                'period' => $report->period->format('Y-m'),
                'period_label' => $report->period->translatedFormat('F Y'),
                'teacher' => $report->teacher?->name,
                'summary' => $report->summary,
                'average' => $report->average(),
                'scores' => collect($aspects)->map(fn ($name, $key) => [
                    'key' => $key,
                    'name' => $name,
                    'value' => $report->scores[$key] ?? null,
                    'label' => $grade->progressLabel($report->scores[$key] ?? null),
                    'percent' => $grade->progressPercent($report->scores[$key] ?? null),
                ])->values()->all(),
            ])->values()->all(),
        ];
    }
}
