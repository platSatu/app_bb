<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Pengaturan & riwayat Agent Prospek (satu baris). Lihat App\Services\Marketing\ProspectAgent. */
class ProspectAgentSetting extends Model
{
    use HasUuids;

    /** Bawaan: usaha dengan murid/anggota tetap, jadwal rutin & tagihan bulanan (cocok Jadwal + Tagihan + WA bizbos). */
    public const DEFAULT_SEGMENTS = [
        ['name' => 'Kursus musik', 'keywords' => ['kursus musik', 'les piano', 'les gitar']],
        ['name' => 'Kursus bahasa', 'keywords' => ['kursus bahasa', 'kursus bahasa inggris', 'kursus mandarin']],
        ['name' => 'Bimbel', 'keywords' => ['bimbel', 'bimbingan belajar']],
    ];

    /**
     * Segmen yang namanya diawali "Mitra" (toko alat musik, studio, servis piano, ...) TIDAK dicari lagi oleh Agent 3 dan
     * TIDAK disapa Agent 1: fokus hanya tempat kursus (bahasa, musik, bimbel). Prospek Mitra lama tetap tersimpan.
     */
    public const PARTNER_PREFIX = 'Mitra';

    /** Komisi mitra dari setiap pembayaran pelanggan yang daftar lewat kode referralnya (diatur per kode di Referral). */
    public const PARTNER_COMMISSION = 30;

    public const DEFAULT_CITIES = [
        'Jakarta Selatan', 'Jakarta Barat', 'Jakarta Timur', 'Jakarta Utara', 'Jakarta Pusat',
        'Bekasi', 'Tangerang', 'Tangerang Selatan', 'Depok', 'Bogor',
    ];

    public const MAX_RUNS = 50;

    /** Template email pembuka kalau segmen belum punya template sendiri. {nama} {kota} {segmen} diganti per prospek. */
    public const DEFAULT_TEMPLATE = [
        'subject' => 'Jadwal kelas & tagihan {nama} jadi lebih mudah',
        'body' => "# Urus jadwal & tagihan murid tanpa repot\n\nHalo {nama},\n\nPerkenalkan, kami dari bizbos, aplikasi untuk usaha {segmen} di "
            ."Indonesia. Dengan bizbos Anda bisa mengatur jadwal kelas, menagih biaya bulanan lewat link bayar (QRIS, virtual account, "
            ."e-wallet), dan mengirim pengingat otomatis lewat WhatsApp, semuanya dalam satu aplikasi.\n\n[tombol: Coba bizbos gratis | https://app.bizbos.id]"
            ."\n\nKalau berminat, cukup balas email ini. Kami bantu demo singkat 15 menit secara online, gratis.\n\nSalam hangat,\nTim bizbos",
    ];

    /** Template email pembuka untuk segmen Mitra yang belum punya template sendiri. */
    public const DEFAULT_PARTNER_TEMPLATE = [
        'subject' => 'Ajakan kerja sama untuk {nama}',
        'body' => "# Pelanggan Anda pemilik tempat les? Ada komisi untuk Anda\n\nHalo {pemilik},\n\nKami dari bizbos, aplikasi jadwal, absensi & "
            ."tagihan untuk tempat les dan kursus. Banyak pelanggan {nama} adalah pemilik tempat les, jadi kami ingin mengajak kerja sama: "
            .'setiap tempat les yang mendaftar lewat kode referral Anda, Anda mendapat komisi '.self::PARTNER_COMMISSION."% dari pembayarannya.\n\n"
            ."[tombol: Daftar & ambil kode referral | https://app.bizbos.id]\n\nKalau tertarik, cukup balas email ini, kami jelaskan singkat.\n\nSalam hangat,\nTim bizbos",
    ];

    /** "Segmen" kontak hasil import Excel: punya template sendiri, tidak dipakai untuk mencari tempat. */
    public const IMPORT_SEGMENT = 'Kontak import';

    public const DAYS = [1 => 'Senin', 2 => 'Selasa', 3 => 'Rabu', 4 => 'Kamis', 5 => 'Jumat', 6 => 'Sabtu', 7 => 'Minggu'];

    protected $fillable = [
        'is_active', 'segments', 'cities', 'templates', 'min_score', 'daily_quota', 'run_at', 'report_email', 'updated_by',
        'send_enabled', 'send_days', 'send_start', 'send_end', 'send_per_hour', 'send_per_day', 'auto_approve_import', 'auto_approve_agent',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'segments' => 'array',
            'cities' => 'array',
            'templates' => 'array',
            'min_score' => 'integer',
            'send_enabled' => 'boolean',
            'send_days' => 'array',
            'send_start' => 'integer',
            'send_end' => 'integer',
            'send_per_hour' => 'integer',
            'send_per_day' => 'integer',
            'auto_approve_import' => 'boolean',
            'auto_approve_agent' => 'boolean',
            'runs' => 'array',
            'daily_quota' => 'integer',
            'cursor' => 'integer',
            'last_run_on' => 'date',
        ];
    }

    public static function current(): self
    {
        return static::query()->first() ?? static::query()->create([
            'segments' => self::DEFAULT_SEGMENTS,
            'cities' => self::DEFAULT_CITIES,
        ])->refresh();
    }

    /**
     * Area yang diutamakan (Jabodetabek): dua dari setiap tiga giliran jatuh ke area yang namanya memuat salah satu
     * kata ini (tanpa beda huruf besar/kecil), mis. "Jakarta Barat", "Tangerang Selatan", "Cikarang, Bekasi".
     */
    public const PRIORITY_AREAS = ['jakarta', 'bogor', 'depok', 'tangerang', 'bekasi'];

    public static function isPartner(?string $segment): bool
    {
        return str_starts_with(mb_strtolower(trim((string) $segment)), mb_strtolower(self::PARTNER_PREFIX));
    }

    /** Nama yang pasti bukan tempat kursus: lembaga formal, kampus, rumah ibadah, kegiatan keagamaan. */
    private const NOT_COURSE_NAME = '/\\b(prodi|jurusan|fakultas|universitas|sekolah tinggi|stkip|stikmi|politeknik|institut|smk|smp|sma|sd|mi|mts|madrasah|paud|bkb|tk|majlis|majelis|masjid|mushola|gereja|pesantren|pondok pesantren|tausiyah)\\b/iu';

    /** Usaha lain (toko, studio, rental, servis, media, travel); lolos kalau nama/kategori jelas menyebut kursus/les. */
    private const NOT_COURSE_TYPE = '/toko|store|\\bshop\\b|studio|rental|recording|rekaman|servis|service center|repair|\\bmedia\\b|travel|percetakan|event organi[sz]er|wedding|manufactur|pabrik|distributor|supplier|\\baudio\\b/iu';

    private const COURSE_WORDS = '/kursus|\\bles\\b|bimbel|bimbingan belajar|course|tutor|privat|sekolah musik|music school|academy|akademi|learning|language|english|inggris|mandarin|calistung|sempoa|purwacaraka|yamaha music/iu';

    /**
     * Agent 3 hanya menyimpan tempat kursus (bahasa, musik, bimbel): toko alat musik, studio musik, kampus, sekolah formal,
     * dan kegiatan keagamaan dibuang, dengan atau tanpa penilaian AI.
     */
    public static function notCourse(?string $name, ?string $category = null): bool
    {
        $name = (string) $name;
        $text = $name.' '.$category;

        if (preg_match(self::NOT_COURSE_NAME, $name) === 1 && preg_match('/kursus|\\bles\\b|bimbel|bimbingan belajar/iu', $name) !== 1) {
            return true;
        }

        return preg_match(self::NOT_COURSE_TYPE, $text) === 1 && preg_match(self::COURSE_WORDS, $text) !== 1;
    }

    /** Batasi query prospek ke tempat kursus saja (segmen Mitra dikeluarkan). */
    public static function onlyCourses($query)
    {
        return $query->where(fn ($q) => $q->whereNull('segment')->orWhere('segment', 'not like', self::PARTNER_PREFIX.'%'));
    }

    public static function isPriorityArea(string $city): bool
    {
        $city = mb_strtolower($city);

        foreach (self::PRIORITY_AREAS as $area) {
            if (str_contains($city, $area)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Daftar giliran kata kunci × area, disusun bergiliran supaya setiap hari menyentuh area & segmen berbeda:
     *  - kata kunci dari tiap segmen diselang-seling (musik, bahasa, bimbel, musik, ...);
     *  - area bergeser satu tiap giliran, dan setiap pasangan kata kunci × area tetap muncul tepat sekali;
     *  - area prioritas (Jabodetabek, lihat PRIORITY_AREAS) mendapat 2 dari setiap 3 giliran selama masih ada.
     *
     * @return array<int, array{segment: string, keyword: string, city: string}>
     */
    public function tasks(): array
    {
        // Kata kunci per segmen (baris bernama sama digabung), lalu diselang-seling antarsegmen.
        $bySegment = [];

        foreach ($this->segments ?? [] as $segment) {
            if (self::isPartner($segment['name'] ?? null)) {
                continue; // fokus tempat kursus: segmen Mitra tidak dicari
            }

            foreach ($segment['keywords'] ?? [] as $keyword) {
                $bySegment[$segment['name']][$keyword] = true;
            }
        }

        // Segmen Mitra digabung jadi satu giliran supaya calon pelanggan tetap mayoritas.
        $groups = [];

        foreach ($bySegment as $name => $list) {
            $groups[self::isPartner($name) ? "\0mitra" : $name][] = array_map(fn ($keyword) => ['segment' => $name, 'keyword' => $keyword], array_keys($list));
        }

        $groups = array_map(fn (array $lists) => self::interleave($lists), $groups);
        $keywords = self::interleave(array_values($groups));

        $cities = array_values($this->cities ?? []);

        if ($keywords === [] || $cities === []) {
            return [];
        }

        $priority = array_values(array_filter($cities, fn ($city) => self::isPriorityArea((string) $city)));
        $others = array_values(array_diff($cities, $priority));
        $queue = fn (array $areas) => $this->rotate($keywords, $areas);

        if ($priority === [] || $others === []) {
            return $queue($cities);
        }

        // Pola 2:1 (prioritas, prioritas, lainnya); sisa antrean yang lebih panjang ditaruh di belakang.
        [$first, $second] = [$queue($priority), $queue($others)];
        $tasks = [];

        while ($first !== [] || $second !== []) {
            for ($n = 0; $n < 2 && $first !== []; $n++) {
                $tasks[] = array_shift($first);
            }

            if ($second !== []) {
                $tasks[] = array_shift($second);
            }
        }

        return $tasks;
    }

    /**
     * Semua pasangan kata kunci × area, urutan diagonal: giliran berikutnya selalu pindah kata kunci dan area.
     *
     * @param  list<array{segment: string, keyword: string}>  $keywords
     * @param  list<string>  $areas
     * @return list<array{segment: string, keyword: string, city: string}>
     */
    private function rotate(array $keywords, array $areas): array
    {
        $tasks = [];
        $areaCount = count($areas);

        for ($round = 0; $round < $areaCount; $round++) {
            foreach ($keywords as $k => $keyword) {
                $tasks[] = $keyword + ['city' => $areas[($k + $round) % $areaCount]];
            }
        }

        return $tasks;
    }

    /** Segmen dalam format isian: satu baris "Nama segmen: kata kunci 1, kata kunci 2". */
    public function segmentsText(): string
    {
        return collect($this->segments ?? [])->map(fn ($s) => $s['name'].': '.implode(', ', $s['keywords'] ?? []))->implode("\n");
    }

    /** Contoh awal untuk kontak import (pembeli tiket yang setuju menerima promo). Wajib disimpan dulu sebelum kirim otomatis. */
    public const DEFAULT_IMPORT_TEMPLATE = [
        'subject' => 'Halo {nama}, ada kabar baru untuk Anda',
        'body' => "# Ada kabar baru untuk Anda\n\nHalo {nama},\n\nTerima kasih sudah pernah membeli tiket bersama kami. Sesuai pilihan Anda "
            ."untuk menerima info promo, kami ingin berbagi kabar terbaru:\n\n(Tulis isi promo di sini)\n\n[tombol: Lihat promo | https://app.bizbos.id]"
            ."\n\nSampai jumpa di acara berikutnya!\n\nSalam hangat,\nTim bizbos",
    ];

    /** @return array{subject: string, body: string} */
    public function template(?string $segment): array
    {
        return ($this->templates ?? [])[(string) $segment] ?? match (true) {
            $segment === self::IMPORT_SEGMENT => self::DEFAULT_IMPORT_TEMPLATE,
            self::isPartner($segment) => self::DEFAULT_PARTNER_TEMPLATE,
            default => self::DEFAULT_TEMPLATE,
        };
    }

    /** Selang-seling beberapa daftar: a1, b1, c1, a2, b2, ... (daftar yang habis dilewati). */
    private static function interleave(array $lists): array
    {
        $out = [];

        for ($i = 0; $lists !== []; $i++) {
            foreach ($lists as $key => $list) {
                if (! array_key_exists($i, $list)) {
                    unset($lists[$key]);

                    continue;
                }

                $out[] = $list[$i];
            }
        }

        return $out;
    }

    /** Nama segmen yang punya template: segmen pencarian + Kontak import. */
    public function templateSegments(): array
    {
        return [...collect($this->segments ?? [])->pluck('name')->all(), self::IMPORT_SEGMENT];
    }

    /** Hari kirim (1 = Senin). Belum diatur = Senin-Jumat. */
    public function sendDays(): array
    {
        return array_map('intval', $this->send_days ?? [1, 2, 3, 4, 5]);
    }

    /** Sekarang boleh mengirim: tombol aktif, hari dicentang, di antara jam mulai & selesai (WIB). */
    public function sendOpen(): bool
    {
        return $this->send_enabled && in_array(now()->dayOfWeekIso, $this->sendDays(), true)
            && now()->hour >= $this->send_start && now()->hour < $this->send_end;
    }

    public function logRun(array $run): void
    {
        $this->forceFill(['runs' => array_slice([$run + ['at' => now()->toIso8601String()], ...($this->runs ?? [])], 0, self::MAX_RUNS)])->save();
    }
}
