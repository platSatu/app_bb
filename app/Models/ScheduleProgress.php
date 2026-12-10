<?php

namespace App\Models;

use App\Models\Concerns\BelongsToScheduleBranch;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Nilai progres bulanan satu murid di satu Grade (level), diisi pengajar atau admin.
 * scores = {kunci aspek: nilai}; arti nilai (label / angka) mengikuti pengaturan progres Grade.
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

    public function grade(): BelongsTo
    {
        return $this->belongsTo(ScheduleGrade::class, 'grade_id');
    }

    public function teacher(): BelongsTo
    {
        return $this->belongsTo(ScheduleTeacher::class, 'teacher_id');
    }

    /** Rata-rata aspek yang sedang dipakai, dalam persen (0–100). Relasi grade harus sudah dimuat. */
    public function average(): ?int
    {
        $values = collect(array_keys($this->grade?->progressAspects() ?? []))
            ->map(fn ($key) => $this->grade->progressPercent($this->scores[$key] ?? null))
            ->reject(fn ($value) => $value === null);

        return $values->isEmpty() ? null : (int) round($values->avg());
    }

    public static function findFor(string $gradeId, string $studentId, Carbon $month): ?self
    {
        return self::where(['grade_id' => $gradeId, 'student_id' => $studentId])->whereDate('period', $month->toDateString())->first();
    }

    /**
     * Satu pintu simpan untuk pengajar (portal & WhatsApp) & admin: nilai dicek sesuai skala Grade, lalu dibuat / diperbarui
     * (satu baris per murid per Grade per bulan). Akses murid & Grade sudah dicek pemanggil.
     */
    public static function record(ScheduleGrade $grade, string $studentId, Carbon $month, array $input, ?string $teacherId, ?User $by): self
    {
        $value = $grade->progressIsNumber() ? ['integer', 'between:0,100'] : ['integer', Rule::in(array_keys($grade->progressLevels()))];
        $data = Validator::make($input, [
            'scores' => ['required', 'array'],
            ...collect($grade->progressAspects())->mapWithKeys(fn ($name, $key) => ["scores.{$key}" => ['required', ...$value]])->all(),
            'summary' => ['nullable', 'string', 'max:255'],
        ], ['scores.required' => 'Beri nilai untuk setiap aspek ya.', 'scores.*.required' => 'Beri nilai untuk setiap aspek ya.'])->validate();

        $report = self::findFor($grade->getKey(), $studentId, $month) ?? new self();
        $report->forceFill([
            'branch_id' => $grade->branch_id,
            'student_id' => $studentId,
            'grade_id' => $grade->getKey(),
            'period' => $month->toDateString(),
            'teacher_id' => $teacherId ?? $report->teacher_id,
            'scores' => collect($data['scores'])->only(array_keys($grade->progressAspects()))->map(fn ($v) => (int) $v)->all(),
            'summary' => filled($data['summary'] ?? null) ? trim($data['summary']) : null,
            'filled_by' => $by?->getKey(),
        ])->save();

        return $report;
    }

    /**
     * Riwayat 12 bulan terakhir, dikelompokkan per murid & Grade (terbaru dulu). $gradeId membatasi ke satu Grade.
     * Untuk murid / orang tua hanya Grade yang progresnya aktif dan diizinkan tampil.
     */
    public static function history(array $studentIds, bool $forParent = false, ?string $gradeId = null): Collection
    {
        return self::with(['student:id,name,branch_id', 'student.branch:id,name', 'grade:id,name,category_id,progress', 'grade.category:id,name,subject_id', 'grade.category.subject:id,name', 'teacher:id,name'])
            ->whereIn('student_id', $studentIds)
            ->when($gradeId, fn ($q) => $q->where('grade_id', $gradeId))
            ->where('period', '>=', today()->subMonths(11)->startOfMonth()->toDateString())
            ->orderByDesc('period')
            ->get()
            ->filter(fn ($report) => $report->grade && (! $forParent || ($report->grade->progressOn() && ($report->grade->progress['parent'] ?? false))))
            ->groupBy(fn ($report) => $report->student_id.'|'.$report->grade_id)
            ->values();
    }
}
