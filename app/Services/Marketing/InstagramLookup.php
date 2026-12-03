<?php

namespace App\Services\Marketing;

use App\Models\SocialAccount;
use App\Models\SocialApp;
use App\Services\Social\MetaGraph;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Akun Instagram calon pelanggan (Agent Prospek): handle dari halaman website, lalu data publiknya lewat Instagram
 * Business Discovery memakai akun Instagram bizbos yang tersambung (Tools › Sosial Media). Hanya MEMBACA profil
 * publik; follow & DM tetap dilakukan manusia (API Meta tidak mengizinkannya).
 */
class InstagramLookup
{
    /** Batas panggilan per putaran agent (batas Meta ±200 panggilan/jam per akun). */
    private const MAX_PER_RUN = 60;

    /** Path instagram.com yang bukan akun. */
    private const RESERVED = ['p', 'reel', 'reels', 'tv', 'stories', 'explore', 'accounts', 'about', 'developer', 'legal', 'direct', 'share', 'sharer', 'web', 'tags'];

    /** Penanda "Meta menolak izin Business Discovery" (lihat profile()). */
    private const DENIED = 'prospect:ig-denied';

    private int $calls = 0;

    /** Handle pertama di HTML (tautan instagram.com/handle), tanpa "@", huruf kecil. */
    public static function handle(string $html): ?string
    {
        preg_match_all('~instagram\.com/([A-Za-z0-9._]{1,30})(?=[/?"\'\s<#]|$)~i', $html, $found);

        foreach ($found[1] as $handle) {
            $handle = strtolower(trim($handle, '.'));

            if ($handle !== '' && ! in_array($handle, self::RESERVED, true)) {
                return $handle;
            }
        }

        return null;
    }

    /**
     * Tebak akun IG usaha yang website-nya tidak menautkan Instagram: dari nama usaha ("Sekolah Musik Y2K" ->
     * sekolahmusiky2k, sekolah_musik_y2k, sekolah.musik.y2k), dicek lewat Business Discovery (API resmi, bukan membuka
     * instagram.com). Diterima hanya kalau jelas milik usaha ini: website-nya sama, atau kotanya disebut di nama/bio akun.
     */
    public function guess(string $business, ?string $city, ?string $website): ?string
    {
        $words = array_values(array_diff(preg_split('/[^a-z0-9]+/', strtolower(Str::ascii($business)), -1, PREG_SPLIT_NO_EMPTY) ?: [], ['pt', 'cv']));
        $host = fn (?string $url) => $url ? preg_replace('/^www\./', '', strtolower((string) parse_url(str_contains($url, '://') ? $url : 'https://'.$url, PHP_URL_HOST))) : null;
        $places = array_diff(preg_split('/[^a-z]+/', strtolower(Str::ascii((string) $city)), -1, PREG_SPLIT_NO_EMPTY) ?: [], ['kota', 'kabupaten', 'kecamatan', 'daerah', 'khusus', 'ibukota', 'capital', 'region']);

        if ($words === []) {
            return null;
        }

        foreach (array_unique([implode('', $words), implode('_', $words), implode('.', $words)]) as $handle) {
            $ig = strlen($handle) <= 30 ? $this->profile($handle) : null;

            if (! $ig) {
                continue;
            }

            $text = strtolower(Str::ascii($ig['name'].' '.$ig['bio']));
            $sameSite = $host($website) && $host($website) === $host($ig['website']);
            $sameCity = collect($places)->contains(fn ($place) => strlen($place) > 3 && str_contains($text, $place));

            if ($sameSite || $sameCity) {
                return $handle;
            }
        }

        return null;
    }

    /**
     * Data publik akun bisnis/kreator: followers, media, email di bio, bio (untuk mencari pemilik, lihat OwnerFinder). Null kalau akun pribadi / tidak ada /
     * IG bizbos belum tersambung / batas putaran habis. Hasil disimpan 7 hari supaya tidak memanggil ulang.
     *
     * @return array{followers: int, media: int, email: ?string, bio: string, name: string, website: ?string}|null
     */
    public function profile(string $handle): ?array
    {
        $account = SocialAccount::connected()->where('platform', 'instagram')->first();

        // Meta menolak izin (#10, mis. app belum Advanced Access): berhenti memanggil sampai besok, cek ulang otomatis.
        if (! $account || ! preg_match('/^[a-z0-9._]{1,30}$/', $handle) || Cache::has(self::DENIED)) {
            return null;
        }

        return Cache::remember('prospect:ig3:'.$handle, now()->addDays(7), function () use ($account, $handle) {
            if ($this->calls >= self::MAX_PER_RUN) {
                return null;
            }

            $this->calls++;

            try {
                $data = (new MetaGraph(SocialApp::for('meta')?->graphVersion() ?? SocialApp::DEFAULT_GRAPH_VERSION))
                    ->get($account->external_id, ['fields' => "business_discovery.username({$handle}){followers_count,media_count,biography,name,website}"], $account->access_token, 15);
            } catch (Throwable $e) {
                Log::info('[PROSPECT-AGENT] Business Discovery gagal', ['handle' => $handle, 'message' => $e->getMessage()]);

                if (str_contains($e->getMessage(), '(#10)')) {
                    Cache::put(self::DENIED, true, now()->addDay());
                }

                return null;
            }

            $ig = (array) ($data['business_discovery'] ?? []);
            preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', (string) ($ig['biography'] ?? ''), $email);

            return $ig === [] ? null : [
                'followers' => (int) ($ig['followers_count'] ?? 0),
                'media' => (int) ($ig['media_count'] ?? 0),
                'email' => isset($email[0]) && filter_var($email[0], FILTER_VALIDATE_EMAIL) ? strtolower($email[0]) : null,
                'bio' => mb_substr((string) ($ig['biography'] ?? ''), 0, 300),
                'name' => mb_substr((string) ($ig['name'] ?? ''), 0, 150),
                'website' => filled($ig['website'] ?? null) ? mb_substr((string) $ig['website'], 0, 300) : null,
            ];
        });
    }
}
