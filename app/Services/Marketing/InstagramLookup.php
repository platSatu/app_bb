<?php

namespace App\Services\Marketing;

use App\Models\SocialAccount;
use App\Models\SocialApp;
use App\Services\Social\MetaGraph;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Akun Instagram calon pelanggan (Agent Prospek): handle dari halaman website, lalu data publiknya lewat Instagram
 * Business Discovery memakai akun Instagram bizbos yang tersambung (Tools › Sosial Media). Hanya MEMBACA profil
 * publik; follow & DM tetap dilakukan manusia (API Meta tidak mengizinkannya).
 */
class InstagramLookup
{
    /** Batas panggilan per putaran agent (batas Meta ±200 panggilan/jam per akun). */
    private const MAX_PER_RUN = 25;

    /** Path instagram.com yang bukan akun. */
    private const RESERVED = ['p', 'reel', 'reels', 'tv', 'stories', 'explore', 'accounts', 'about', 'developer', 'legal', 'direct', 'share', 'sharer', 'web', 'tags'];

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
     * Data publik akun bisnis/kreator: followers, media, email di bio, bio (untuk mencari pemilik, lihat OwnerFinder). Null kalau akun pribadi / tidak ada /
     * IG bizbos belum tersambung / batas putaran habis. Hasil disimpan 7 hari supaya tidak memanggil ulang.
     *
     * @return array{followers: int, media: int, email: ?string, bio: string}|null
     */
    public function profile(string $handle): ?array
    {
        $account = SocialAccount::connected()->where('platform', 'instagram')->first();

        if (! $account || ! preg_match('/^[a-z0-9._]{1,30}$/', $handle)) {
            return null;
        }

        return Cache::remember('prospect:ig2:'.$handle, now()->addDays(7), function () use ($account, $handle) {
            if ($this->calls >= self::MAX_PER_RUN) {
                return null;
            }

            $this->calls++;

            try {
                $data = (new MetaGraph(SocialApp::for('meta')?->graphVersion() ?? SocialApp::DEFAULT_GRAPH_VERSION))
                    ->get($account->external_id, ['fields' => "business_discovery.username({$handle}){followers_count,media_count,biography}"], $account->access_token, 15);
            } catch (Throwable $e) {
                Log::info('[PROSPECT-AGENT] Business Discovery gagal', ['handle' => $handle, 'message' => $e->getMessage()]);

                return null;
            }

            $ig = (array) ($data['business_discovery'] ?? []);
            preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', (string) ($ig['biography'] ?? ''), $email);

            return $ig === [] ? null : [
                'followers' => (int) ($ig['followers_count'] ?? 0),
                'media' => (int) ($ig['media_count'] ?? 0),
                'email' => isset($email[0]) && filter_var($email[0], FILTER_VALIDATE_EMAIL) ? strtolower($email[0]) : null,
                'bio' => mb_substr((string) ($ig['biography'] ?? ''), 0, 300),
            ];
        });
    }
}
