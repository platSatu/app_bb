<?php

namespace App\Models;

use App\Models\Concerns\BelongsToScheduleBranch;
use App\Models\Concerns\HasActiveStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Dua jenis harga:
 *  - Bulanan: harga per bulan untuk sejumlah pertemuan (mis. Rp 500.000 / 4x). Pertemuan ke-5 dalam sebulan tidak dibuat.
 *  - Paket: harga total untuk sejumlah pertemuan (mis. Rp 3.000.000 / 15x), privat, pola pertemuan diatur di jadwal.
 * meetings_per_month = jumlah pertemuan (per bulan / per paket). Honor per murid per pertemuan: harga / pertemuan x persen pengajar.
 */
class ScheduleGrade extends Model
{
    use BelongsToScheduleBranch, HasActiveStatus, HasUuids;

    public const LABEL_WITH = ['category:id,name,subject_id', 'category.subject:id,name'];

    public const BILLING_MONTHLY = 'monthly';

    public const BILLING_PACKAGE = 'package';

    public const BILLING_LABELS = [self::BILLING_MONTHLY => 'Bulanan', self::BILLING_PACKAGE => 'Paket'];

    protected $fillable = ['name', 'description', 'billing', 'price', 'meetings_per_month', 'duration_minutes', 'teacher_percent', 'status'];

    /** Contoh siap pakai di form Grade; admin bebas mengubah nama aspek & label nilainya. */
    public const PROGRESS_PRESETS = [
        'Musik' => ['aspects' => ['Teknik', 'Ritme & tempo', 'Ekspresi', 'Disiplin latihan'], 'scale' => 'level'],
        'Bahasa' => ['aspects' => ['Speaking', 'Listening', 'Reading', 'Writing'], 'scale' => 'level'],
        'Akademik' => ['aspects' => ['Pemahaman materi', 'Latihan soal', 'Keaktifan'], 'scale' => 'number'],
        'Mengaji' => ['aspects' => ['Tajwid', 'Kelancaran', 'Hafalan'], 'scale' => 'level', 'levels' => ['Belum', 'Sedang', 'Sudah']],
        'Olahraga' => ['aspects' => ['Teknik dasar', 'Fisik', 'Kerja sama'], 'scale' => 'level'],
    ];

    public const PROGRESS_LEVELS = ['Perlu bimbingan', 'Mulai berkembang', 'Cukup', 'Baik', 'Sangat baik'];

    /** Aturan isian pengaturan progres di form Grade (dibaca lewat progressFromInput()). */
    public const PROGRESS_RULES = [
        'progress_enabled' => ['boolean'],
        'progress_parent' => ['boolean'],
        'progress_apply' => ['boolean'],
        'progress_scale' => ['nullable', 'in:level,number'],
        'aspects' => ['nullable', 'array', 'max:6'],
        'aspects.*.key' => ['nullable', 'string', 'max:20'],
        'aspects.*.name' => ['nullable', 'string', 'max:60'],
        'aspects.*.hint' => ['nullable', 'string', 'max:150'],
        'levels' => ['nullable', 'array', 'max:5'],
        'levels.*' => ['nullable', 'string', 'max:40'],
    ];

    protected function casts(): array
    {
        return ['price' => 'integer', 'meetings_per_month' => 'integer', 'duration_minutes' => 'integer', 'teacher_percent' => 'float', 'progress' => 'array'];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ScheduleCategory::class, 'category_id');
    }

    public function teachers(): BelongsToMany
    {
        return $this->belongsToMany(ScheduleTeacher::class, 'schedule_teacher_grades', 'grade_id', 'teacher_id');
    }

    public function label(): string
    {
        return $this->category?->subject?->name.' › '.$this->category?->name.' › '.$this->name;
    }

    /** Paket: harga total untuk sejumlah pertemuan, jadwalnya privat dengan pola sendiri (tidak per bulan). */
    public function isPackage(): bool
    {
        return $this->billing === self::BILLING_PACKAGE;
    }

    public function pricePerMeeting(): int
    {
        return $this->meetings_per_month > 0 ? (int) round($this->price / $this->meetings_per_month) : 0;
    }

    public function teacherShare(): int
    {
        return (int) round($this->pricePerMeeting() * $this->teacher_percent / 100);
    }

    /** Sisa setelah bagian pengajar, supaya tidak ada rupiah yang hilang karena pembulatan. */
    public function ownerShare(): int
    {
        return $this->pricePerMeeting() - $this->teacherShare();
    }

    public function ownerPercent(): float
    {
        return round(100 - $this->teacher_percent, 2);
    }

    /** Progres murid aktif untuk Grade ini (pengajar diminta mengisi tiap akhir bulan). */
    public function progressOn(): bool
    {
        return (bool) ($this->progress['enabled'] ?? false) && $this->progressAspects() !== [];
    }

    /** Sudah ada nilai terisi: cara menilai & jumlah tingkat tidak boleh berubah lagi. */
    public function progressLocked(): bool
    {
        return $this->exists && ScheduleProgress::where('grade_id', $this->getKey())->exists();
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

    /**
     * Isian form -> pengaturan progres. Nama aspek & label selalu boleh diganti (kunci aspek tetap, riwayat ikut nama
     * baru); setelah ada nilai, cara menilai & jumlah tingkat dikunci. Aspek yang dikosongkan hanya tidak tampil lagi.
     * null = progres belum pernah dipakai di Grade ini.
     */
    public function progressFromInput(array $data): ?array
    {
        $old = $this->progress ?? [];
        $seen = [];
        $aspects = collect($data['aspects'] ?? [])->filter(fn ($a) => filled($a['name'] ?? null))->values()->map(function ($a) use (&$seen) {
            $key = (string) ($a['key'] ?? '');
            $key = preg_match('/^[a-z0-9]{1,20}$/', $key) && ! isset($seen[$key]) ? $key : Str::lower(Str::random(8));
            $seen[$key] = true;

            return ['key' => $key, 'name' => trim($a['name']), 'hint' => trim((string) ($a['hint'] ?? '')) ?: null];
        })->all();
        $levels = collect($data['levels'] ?? [])->map(fn ($label) => trim((string) $label))->filter()->values()->all();
        $scale = $data['progress_scale'] ?? 'level';
        $enabled = (bool) ($data['progress_enabled'] ?? false);

        if (! $enabled && $aspects === [] && $old === []) {
            return null;
        }

        if ($this->progressLocked()) {
            $scale = $old['scale'] ?? 'level';
            $count = count($old['levels'] ?? self::PROGRESS_LEVELS);

            if ($scale === 'level' && count($levels) !== $count) {
                throw ValidationException::withMessages(['levels' => "Nilai sudah pernah diisi, jadi jumlah tingkat tetap {$count}. Labelnya tetap boleh diganti."]);
            }
        }

        if ($enabled && $aspects === []) {
            throw ValidationException::withMessages(['aspects' => 'Isi minimal satu aspek yang dinilai.']);
        }

        if ($enabled && $scale === 'level' && count($levels) < 2) {
            throw ValidationException::withMessages(['levels' => 'Skala bertingkat butuh minimal 2 label, mis. Belum & Sudah.']);
        }

        return [
            'enabled' => $enabled,
            'aspects' => $aspects,
            'scale' => $scale,
            'levels' => $scale === 'level' ? $levels : ($old['levels'] ?? null),
            'parent' => (bool) ($data['progress_parent'] ?? false),
        ];
    }
}
