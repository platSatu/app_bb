<?php

namespace App\Models;

use App\Models\Concerns\BelongsToScheduleBranch;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;

/**
 * Nilai progres bulanan satu murid di satu Bidang, diisi pengajar di akhir bulan.
 * scores = {kunci aspek: nilai}; arti nilai (label / angka) mengikuti pengaturan progres Bidang.
 */
class ScheduleProgress extends Model
{
    use BelongsToScheduleBranch, HasUuids;

    protected $table = 'schedule_progress';

    protected $fillable = [];

    protected function casts(): array
    {
        return ['period' => 'date', 'scores' => 'array'];
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(ScheduleStudent::class, 'student_id');
    }

    public function subject(): BelongsTo
    {
        return $this->belongsTo(ScheduleSubject::class, 'subject_id');
    }

    public function teacher(): BelongsTo
    {
        return $this->belongsTo(ScheduleTeacher::class, 'teacher_id');
    }

    /** Rata-rata aspek yang sedang dipakai, dalam persen (0–100). Relasi subject harus sudah dimuat. */
    public function average(): ?int
    {
        $values = collect(array_keys($this->subject?->progressAspects() ?? []))
            ->map(fn ($key) => $this->subject->progressPercent($this->scores[$key] ?? null))
            ->reject(fn ($value) => $value === null);

        return $values->isEmpty() ? null : (int) round($values->avg());
    }

    /**
     * Riwayat 12 bulan terakhir, dikelompokkan per murid & Bidang (terbaru dulu).
     * Untuk orang tua hanya Bidang yang progresnya aktif dan diizinkan tampil di portal.
     */
    public static function history(array $studentIds, bool $forParent = false): Collection
    {
        return self::with(['student:id,name', 'subject:id,name,progress', 'teacher:id,name'])
            ->whereIn('student_id', $studentIds)
            ->where('period', '>=', today()->subMonths(11)->startOfMonth())
            ->orderByDesc('period')
            ->get()
            ->filter(fn ($report) => $report->subject && (! $forParent || ($report->subject->progressOn() && ($report->subject->progress['parent'] ?? false))))
            ->groupBy(fn ($report) => $report->student_id.'|'.$report->subject_id)
            ->values();
    }
}
