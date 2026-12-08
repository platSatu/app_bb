<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Calon pelanggan bizbos dari Tools › Open Places / Agent Prospek (Tools › Prospek). */
class Prospect extends Model
{
    use HasUuids;

    public const STATUSES = [
        'new' => ['Baru', 'bg-primary-subtle text-primary'],
        'contacted' => ['Dihubungi', 'bg-info-subtle text-info'],
        'interested' => ['Tertarik', 'bg-warning-subtle text-warning'],
        'customer' => ['Jadi Pelanggan', 'bg-success-subtle text-success'],
        'rejected' => ['Tidak Tertarik', 'bg-secondary-subtle text-secondary'],
    ];

    /** Email pembuka dari Agent Prospek (tab Persetujuan). Diubah lewat forceFill, tidak lewat $fillable. */
    public const OUTREACH = [
        'draft' => ['Email: draf', 'bg-warning-subtle text-warning'],
        'approved' => ['Email: disetujui', 'bg-info-subtle text-info'],
        'sent' => ['Email: terkirim', 'bg-success-subtle text-success'],
        'skipped' => ['Email: dilewati', 'bg-secondary-subtle text-secondary'],
        'unsubscribed' => ['Email: berhenti', 'bg-danger-subtle text-danger'],
    ];

    /** Sapaan WhatsApp dari Agent Bizbos (Tools › Inbox › Antrean Sapa). Diubah lewat forceFill, tidak lewat $fillable. */
    public const WA_STATUSES = [
        'queued' => ['WA: antre', 'bg-primary-subtle text-primary'],
        'greeted' => ['WA: disapa', 'bg-info-subtle text-info'],
        'followed' => ['WA: disapa ulang', 'bg-info-subtle text-info'],
        'replied' => ['WA: membalas', 'bg-warning-subtle text-warning'],
        'interested' => ['WA: tertarik', 'bg-warning text-dark'],
        'customer' => ['WA: deal', 'bg-success-subtle text-success'],
        'rejected' => ['WA: menolak', 'bg-secondary-subtle text-secondary'],
        'invalid' => ['WA: bukan WhatsApp', 'bg-secondary-subtle text-secondary'],
        'skipped' => ['WA: sudah pernah chat', 'bg-secondary-subtle text-secondary'],
    ];

    /** Status yang masih menunggu atau sedang disapa agent (belum ada balasan). */
    public const WA_ACTIVE = ['queued', 'greeted', 'followed'];

    /** Batas baris per file import (pemakaian memori saat membaca Excel). */
    public const IMPORT_MAX_ROWS = 5000;

    protected $fillable = [
        'source', 'external_id', 'name', 'category', 'segment', 'score', 'score_reason', 'address', 'city', 'province', 'postal_code', 'phone', 'whatsapp',
        'email', 'website', 'instagram', 'instagram_followers', 'owner_name', 'owner_instagram', 'owner_source', 'rating', 'rating_count', 'opening_hours', 'maps_url', 'lat', 'lon', 'is_closed',
        'status', 'notes', 'contacted_at', 'created_by',
    ];

    protected function casts(): array
    {
        return ['rating' => 'float', 'rating_count' => 'integer', 'lat' => 'float', 'lon' => 'float', 'is_closed' => 'boolean', 'contacted_at' => 'datetime',
            'wa_excluded' => 'boolean', 'wa_priority' => 'boolean', 'wa_queued_at' => 'datetime', 'wa_greeted_at' => 'datetime', 'wa_followed_at' => 'datetime', 'wa_replied_at' => 'datetime', 'wa_recheck_at' => 'datetime',
            'instagram_followers' => 'integer', 'instagram_followed_at' => 'datetime', 'owner_checked_at' => 'datetime'];
    }

    /**
     * Simpan tempat dari Open Places (halaman Open Places & Agent Prospek). Yang sudah ada (id tempat atau nomor
     * telepon sama) dilewati. $rows sudah bersih (lihat GooglePlacesController::selected() & ProspectAgent).
     *
     * @param  iterable<int, array<string, mixed>>  $rows
     */
    public static function saveFromPlaces(iterable $rows, string $source, ?string $userId): int
    {
        $saved = 0;

        foreach ($rows as $row) {
            $phone = (string) ($row['phone'] ?? '');

            if (($row['id'] ?? '') === '' || static::where('external_id', 'open:'.$row['id'])
                ->when($phone !== '', fn ($q) => $q->orWhere('phone', $phone))->exists()) {
                continue;
            }

            static::create([
                'source' => $source,
                'external_id' => 'open:'.$row['id'],
                'is_closed' => ! empty($row['closed']),
                'created_by' => $userId,
            ] + array_map(fn ($value) => $value === '' ? null : $value, array_intersect_key($row, array_flip([
                'name', 'category', 'segment', 'score', 'score_reason', 'address', 'city', 'province', 'postal_code',
                'phone', 'whatsapp', 'email', 'website', 'instagram', 'instagram_followers', 'owner_name', 'owner_instagram', 'owner_source',
                'owner_checked_at', 'maps_url', 'lat', 'lon',
            ]))));
            $saved++;
        }

        return $saved;
    }

    /**
     * Daftar follow Instagram hari ini (dikerjakan manual, API Meta tidak mengizinkan follow otomatis): prospek yang
     * punya akun IG, belum di-follow, masih Baru/Dihubungi, skor & pengikut tertinggi dulu.
     */
    public static function followToday(int $limit = 5): Collection
    {
        return static::toFollow()->orderByDesc('score')->orderByDesc('instagram_followers')->limit($limit)->get();
    }

    /** Antrean follow Instagram: punya akun IG, belum ditandai sudah di-follow, masih Baru/Dihubungi. */
    public function scopeToFollow(Builder $query): Builder
    {
        return $query->whereNotNull('instagram')->whereNull('instagram_followed_at')->where('is_closed', false)
            ->whereIn('status', ['new', 'contacted']);
    }

    /**
     * Kontak dari file Excel/CSV (Tools › Prospek › Import). Minimal ada email valid atau nomor WhatsApp. Email atau nomor
     * yang sudah ada di Prospek dilewati (email tanpa beda huruf besar/kecil, nomor tanpa beda 0/62), jadi tidak ada kontak dobel.
     * Kontak tanpa email tidak pernah dikirimi email oleh Agent Prospek (selalu disaring whereNotNull('email')); dihubungi lewat WA.
     *
     * @param  array<int, array{name: ?string, phone: ?string, email: ?string, city?: ?string, notes?: ?string}>  $rows
     * @return array{saved: int, skipped: int}
     */
    public static function importRows(array $rows, ?string $userId): array
    {
        // 0812.., 62812.., +62 812.. atau 812.. (angka 0 di depan hilang di Excel) -> 812..
        $digits = fn ($value) => preg_replace('/^(62|0)/', '', preg_replace('/\D/', '', (string) $value));
        $known = static::whereNotNull('email')->pluck('email')->mapWithKeys(fn ($e) => [strtolower($e) => true])->all();
        $knownPhones = static::query()->toBase()->get(['phone', 'whatsapp'])
            ->flatMap(fn ($p) => [$digits($p->phone), $digits($p->whatsapp)])
            ->filter(fn ($d) => strlen($d) >= 8)->flip()->all();
        $saved = 0;
        $skipped = 0;

        foreach (array_chunk($rows, 500) as $chunk) {
            $insert = [];

            foreach ($chunk as $row) {
                $email = strtolower(trim((string) ($row['email'] ?? '')));
                $email = strlen($email) <= 150 && filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : '';
                $number = $digits($row['phone'] ?? '');
                $phone = strlen($number) >= 8 ? mb_substr($number, 0, 17) : '';

                if (($email === '' && $phone === '') || ($email !== '' && isset($known[$email])) || ($phone !== '' && isset($knownPhones[$phone]))) {
                    $skipped++;

                    continue;
                }

                if ($email !== '') {
                    $known[$email] = true;
                }
                if ($phone !== '') {
                    $knownPhones[$phone] = true;
                }
                $insert[] = [
                    'id' => (string) \Illuminate\Support\Str::uuid7(), 'source' => 'import', 'segment' => ProspectAgentSetting::IMPORT_SEGMENT,
                    'name' => mb_substr(trim((string) ($row['name'] ?? '')) ?: ($email !== '' ? strstr($email, '@', true) : '0'.$phone), 0, 200),
                    'email' => $email ?: null,
                    'phone' => $phone !== '' ? '0'.$phone : null, 'whatsapp' => $phone !== '' ? '62'.$phone : null,
                    'city' => mb_substr(trim((string) ($row['city'] ?? '')), 0, 150) ?: null,
                    'notes' => mb_substr(trim((string) ($row['notes'] ?? '')), 0, 2000) ?: null,
                    'status' => 'new', 'created_by' => $userId, 'created_at' => now(), 'updated_at' => now(),
                ];
            }

            static::insert($insert);
            $saved += count($insert);
        }

        return ['saved' => $saved, 'skipped' => $skipped];
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status][0] ?? $this->status;
    }

    public function statusBadge(): string
    {
        return self::STATUSES[$this->status][1] ?? 'bg-light text-dark';
    }

    /**
     * Nomor HP WhatsApp (62...) untuk disapa: kolom WhatsApp dulu, lalu Telepon. Telepon rumah/kantor (bukan 08 / 628)
     * dan nomor yang panjangnya tidak wajar dianggap bukan WhatsApp -> null.
     */
    public static function mobileNumber(?string ...$candidates): ?string
    {
        foreach ($candidates as $candidate) {
            $number = User::normalizePhone($candidate);

            if (preg_match('/^628[1-9]\d{7,11}$/', $number)) {
                return $number;
            }
        }

        return null;
    }

    public function waLabel(): ?string
    {
        return self::WA_STATUSES[$this->wa_status][0] ?? null;
    }

    public function waBadge(): string
    {
        return self::WA_STATUSES[$this->wa_status][1] ?? 'bg-light text-dark';
    }
}
