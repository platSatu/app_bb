<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Pengaturan Riset Mingguan (satu baris). */
class ContentResearchSetting extends Model
{
    use HasUuids;

    public const DEFAULT_FOCUS = "Pemilik tempat kursus, bimbel, les privat, les musik, studio tari/olahraga, dan pelatihan kecil di Indonesia.\n"
        .'Cari: masalah sehari-hari mereka (jadwal, absensi, tagihan & tunggakan, komunikasi dengan orang tua/murid, promosi), '
        .'momen penting yang akan datang (tahun ajaran, ujian, libur), dan topik konten edukasi yang sedang ramai dibahas.';

    protected $fillable = ['weekly_enabled', 'weekday', 'run_at', 'focus', 'max_searches', 'ai_provider_id', 'ai_model', 'updated_by'];

    protected function casts(): array
    {
        return ['weekly_enabled' => 'boolean', 'weekday' => 'integer', 'max_searches' => 'integer'];
    }

    public static function current(): self
    {
        return static::query()->first() ?? static::query()->create(['focus' => self::DEFAULT_FOCUS]);
    }

    public function provider(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(AiProvider::class, 'ai_provider_id');
    }

    public function focusText(): string
    {
        return trim((string) $this->focus) ?: self::DEFAULT_FOCUS;
    }
}
