<?php

namespace App\Models;

use App\Models\Concerns\BelongsToScheduleBranch;
use App\Models\Concerns\HasActiveStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Bidang / mata pelajaran, berada di satu ruangan. */
class ScheduleSubject extends Model
{
    use BelongsToScheduleBranch, HasActiveStatus, HasUuids;

    public const LABEL_WITH = ['room:id,name'];

    protected $fillable = ['name', 'description', 'status'];

    /** Contoh siap pakai di form Bidang; admin bebas mengubah nama aspek & label nilainya. */
    public const PROGRESS_PRESETS = [
        'Musik' => ['aspects' => ['Teknik', 'Ritme & tempo', 'Ekspresi', 'Disiplin latihan'], 'scale' => 'level'],
        'Bahasa' => ['aspects' => ['Membaca', 'Menulis', 'Berbicara', 'Mendengar'], 'scale' => 'level'],
        'Akademik' => ['aspects' => ['Pemahaman materi', 'Latihan soal', 'Keaktifan'], 'scale' => 'number'],
        'Mengaji' => ['aspects' => ['Tajwid', 'Kelancaran', 'Hafalan'], 'scale' => 'level', 'levels' => ['Belum', 'Sedang', 'Sudah']],
        'Olahraga' => ['aspects' => ['Teknik dasar', 'Fisik', 'Kerja sama'], 'scale' => 'level'],
    ];

    public const PROGRESS_LEVELS = ['Perlu bimbingan', 'Mulai berkembang', 'Cukup', 'Baik', 'Sangat baik'];

    protected function casts(): array
    {
        return ['progress' => 'array'];
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(ScheduleRoom::class, 'room_id');
    }

    public function categories(): HasMany
    {
        return $this->hasMany(ScheduleCategory::class, 'subject_id');
    }

    public function label(): string
    {
        return $this->name.' ('.$this->room?->name.')';
    }

    /** Progres murid aktif untuk Bidang ini (pengajar diminta mengisi tiap akhir bulan). */
    public function progressOn(): bool
    {
        return (bool) ($this->progress['enabled'] ?? false) && $this->progressAspects() !== [];
    }

    /** [kunci => nama] aspek yang sedang dipakai, sesuai urutan admin. */
    public function progressAspects(): array
    {
        return collect($this->progress['aspects'] ?? [])->pluck('name', 'key')->all();
    }

    /** Keterangan aspek untuk pengajar: [kunci => teks]. */
    public function progressHints(): array
    {
        return collect($this->progress['aspects'] ?? [])->pluck('hint', 'key')->filter()->all();
    }

    /** Angka 0–100; selain itu skala bertingkat dengan label dari admin. */
    public function progressIsNumber(): bool
    {
        return ($this->progress['scale'] ?? 'level') === 'number';
    }

    /** Skala bertingkat: [1 => label, 2 => label, ...]. */
    public function progressLevels(): array
    {
        $levels = array_values($this->progress['levels'] ?? self::PROGRESS_LEVELS);

        return array_combine(range(1, count($levels)), $levels);
    }

    /** Nilai yang tampil, mis. "4 · Baik" atau "85". */
    public function progressLabel(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '-';
        }

        return $this->progressIsNumber() ? (string) $value : $value.' · '.($this->progressLevels()[(int) $value] ?? '');
    }

    /** Nilai dalam persen (0–100), supaya skala apa pun bisa dibandingkan & digambar. */
    public function progressPercent(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        $max = $this->progressIsNumber() ? 100 : count($this->progressLevels());

        return (int) round(min((float) $value, $max) / max($max, 1) * 100);
    }
}
