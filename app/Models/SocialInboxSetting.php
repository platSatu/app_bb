<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/** Pengaturan Tools › Inbox (satu baris): mode AI dan token verifikasi webhook Meta. */
class SocialInboxSetting extends Model
{
    use HasUuids;

    /** mode => label */
    public const AI_MODES = [
        'off' => 'Nonaktif (admin membalas sendiri)',
        'suggest' => 'Draf saja (AI menulis, admin yang kirim)',
        'auto' => 'Otomatis (AI membalas pertanyaan yang aman)',
    ];

    /** Platform yang boleh dibalas AI otomatis. WhatsApp tetap memakai bot WhatsApp yang sudah ada. */
    public const AI_PLATFORMS = ['instagram', 'facebook', 'youtube'];

    /** Gaya & arahan tambahan dari admin. Fakta produk (paket, harga, FAQ, fitur, catatan) ada di Basis Pengetahuan. */
    public const DEFAULT_INSTRUCTIONS = "Ramah, sabar, dan to the point seperti admin yang paham produknya. Panggil lawan bicara \"Kak\".\n"
        ."Tujuan: membantu calon pengguna paham manfaat bizbos untuk usahanya, lalu mengajak mencoba gratis di app.bizbos.id.\n"
        .'Kalau orangnya ragu, tawarkan bantuan langkah demi langkah, jangan memaksa.';

    public const DEFAULT_PERSONA = 'Bizbos';

    protected $fillable = ['ai_mode', 'ai_platforms', 'ai_instructions', 'ai_max_per_hour', 'persona_name', 'ai_provider_id', 'ai_model', 'comment_prices', 'wa_enabled', 'greet_enabled', 'greet_daily', 'greet_start', 'greet_end', 'greet_days', 'greet_followup_days', 'notify_wa', 'updated_by'];

    protected $hidden = ['webhook_verify_token'];

    protected function casts(): array
    {
        return [
            'ai_platforms' => 'array',
            'ai_max_per_hour' => 'integer',
            'comment_prices' => 'boolean',
            'wa_enabled' => 'boolean',
            'greet_enabled' => 'boolean',
            'greet_daily' => 'integer',
            'greet_days' => 'array',
            'greet_followup_days' => 'integer',
            'greet_next_at' => 'datetime',
            'webhook_verify_token' => 'encrypted',
        ];
    }

    public static function current(): self
    {
        $setting = static::query()->first() ?? static::query()->create([
            'ai_mode' => 'off',
            'ai_platforms' => self::AI_PLATFORMS,
            'ai_instructions' => self::DEFAULT_INSTRUCTIONS,
        ]);

        if (blank($setting->webhook_verify_token)) {
            $setting->forceFill(['webhook_verify_token' => 'bzb_'.Str::random(40)])->save();
        }

        return $setting;
    }

    /** AI boleh membalas sendiri di platform ini. */
    public function autoFor(string $platform): bool
    {
        return $this->ai_mode === 'auto' && in_array($platform, (array) $this->ai_platforms, true);
    }

    public function provider(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(AiProvider::class, 'ai_provider_id');
    }

    public function personaName(): string
    {
        return trim((string) $this->persona_name) ?: self::DEFAULT_PERSONA;
    }

    /** Hari menyapa prospek (1 = Senin ... 7 = Minggu). Bawaan: Senin-Jumat. */
    public function greetDays(): array
    {
        return array_values(array_map('intval', (array) ($this->greet_days ?: [1, 2, 3, 4, 5])));
    }

    public function aiEnabled(): bool
    {
        return in_array($this->ai_mode, ['suggest', 'auto'], true);
    }
}
