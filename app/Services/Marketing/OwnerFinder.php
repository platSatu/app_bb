<?php

namespace App\Services\Marketing;

/**
 * Nama & akun Instagram pemilik tempat les dari teks publik usaha (website, halaman "Tentang Kami", bio Instagram).
 * Hanya aturan teks, tanpa AI: dicari kata pendiri/founder/owner/pemilik/direktur/kepala sekolah/"didirikan oleh",
 * lalu nama orang (huruf besar di awal kata) tepat sesudahnya. Kata yang lazim di nama usaha dilewati.
 */
class OwnerFinder
{
    private const ROLE = '(?:co-?founder|founder|pendiri|owner|pemilik|direktur|director|kepala sekolah|principal|ceo|didirikan oleh|founded by)';

    private const TITLE = '(?:Bapak|Bpk\.?|Pak|Ibu|Bu|Kak|Mr\.?|Mrs\.?|Ms\.?|Miss|Dr\.?|Drs\.?|Dra\.?|Ir\.?|Hj\.?|H\.)';

    /** Kata yang bukan nama orang (huruf kecil). Kata dari nama usaha ikut dilewati. */
    private const NOT_NAME = ['les', 'kursus', 'musik', 'music', 'school', 'sekolah', 'bimbel', 'bimbingan', 'belajar', 'bahasa',
        'english', 'course', 'courses', 'studio', 'academy', 'akademi', 'lembaga', 'center', 'centre', 'education', 'edukasi',
        'institute', 'kami', 'kontak', 'hubungi', 'tentang', 'about', 'home', 'beranda', 'program', 'kelas', 'piano', 'gitar',
        'guitar', 'vokal', 'vocal', 'drum', 'biola', 'violin', 'mandarin', 'korea', 'jepang', 'inggris', 'indonesia', 'jakarta',
        'tahun', 'sejak', 'founder', 'owner', 'pendiri', 'pemilik', 'direktur', 'director', 'kepala', 'ceo', 'pt', 'cv', 'tim',
        'team', 'our', 'the', 'and', 'dan', 'yang', 'kursusnya', 'franchise', 'cabang', 'pusat', 'read', 'more', 'selengkapnya'];

    /** Teks polos dari HTML (tanpa script/style), spasi dirapikan. */
    public static function text(string $html): string
    {
        $html = preg_replace('#<(script|style|noscript)\b.*?</\1>#is', ' ', $html) ?? '';
        $text = html_entity_decode(strip_tags(preg_replace('/<[^>]+>/', ' $0 ', $html) ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    }

    /** Nama pemilik pertama yang masuk akal, atau null. $business: nama usaha (kata-katanya bukan nama orang). */
    public static function name(string $text, string $business = ''): ?string
    {
        $skip = array_merge(self::NOT_NAME, preg_split('/[^\p{L}]+/u', mb_strtolower($business), -1, PREG_SPLIT_NO_EMPTY) ?: []);
        preg_match_all('/'.self::ROLE.'/iu', $text, $roles, PREG_OFFSET_CAPTURE);

        foreach ($roles[0] as [$role, $at]) {
            $after = mb_strcut($text, $at + strlen($role), 90);
            preg_match_all('/('.self::TITLE.'\s+)?(\p{Lu}[\p{Ll}\'’]+(?:\s+\p{Lu}[\p{Ll}\'’]+){0,3})/u', $after, $found, PREG_SET_ORDER);

            foreach ($found as $match) {
                $words = [];

                foreach (preg_split('/\s+/u', $match[2]) as $word) {   // berhenti di kata nama usaha, mis. "Maria Les Piano"
                    if (in_array(mb_strtolower($word), $skip, true)) {
                        break;
                    }

                    $words[] = $word;
                }

                // Satu kata hanya dipercaya kalau ada sapaan (Ibu Maria); tanpa sapaan minimal dua kata.
                if ($words !== [] && (count($words) >= 2 || $match[1] !== '')) {
                    return mb_substr(trim($match[1].implode(' ', $words)), 0, 100);
                }
            }
        }

        return null;
    }

    /** Akun IG pemilik yang disebut sesudah kata peran, mis. "Owner: @maria.piano". */
    public static function instagram(string $text): ?string
    {
        return preg_match('/'.self::ROLE.'\s*(?:&\s*\w+\s*)?[:\-–—|]?\s*@([A-Za-z0-9._]{1,30})/iu', $text, $m) ? strtolower(rtrim($m[1], '.')) : null;
    }

    /** Link halaman "Tentang Kami / Profil / Pendiri" di situs yang sama, atau null. */
    public static function aboutLink(string $html, string $base): ?string
    {
        $home = parse_url($base);
        $host = strtolower(preg_replace('/^www\./', '', $home['host'] ?? ''));
        preg_match_all('/<a\b[^>]*href=["\']([^"\'#]+)["\'][^>]*>(.*?)<\/a>/is', $html, $links, PREG_SET_ORDER);

        foreach ($links as [, $href, $label]) {
            if (! preg_match('/tentang|about|profil|sejarah|founder|pendiri|our-?team|tim-kami/i', $href.' '.strip_tags($label))) {
                continue;
            }

            $url = match (true) {
                (bool) preg_match('#^https?://#i', $href) => $href,
                str_starts_with($href, '//') => ($home['scheme'] ?? 'https').':'.$href,
                str_starts_with($href, '/') => ($home['scheme'] ?? 'https').'://'.($home['host'] ?? '').$href,
                (bool) preg_match('#^[a-z][a-z0-9+.\-]*:#i', $href) => null,   // mailto:, tel:, javascript:
                default => rtrim($base, '/').'/'.$href,
            };

            if ($url && strtolower(preg_replace('/^www\./', '', (string) parse_url($url, PHP_URL_HOST))) === $host && rtrim($url, '/') !== rtrim($base, '/')) {
                return mb_substr($url, 0, 300);
            }
        }

        return null;
    }
}
