<?php

namespace App\Services\Marketing;

use Illuminate\Support\Str;
use RuntimeException;

/**
 * Pembanding sumber untuk riset web Agent 2: link yang ditulis AI hanya diterima kalau ADA di hasil pencarian
 * yang benar-benar dibuka (AiClient::research()['results']). Sama dengan aturan Riset Mingguan.
 */
class VerifiedSources
{
    /** @var array<string, array{url: string, title: string, page_age: ?string}> */
    private array $known = [];

    /** @var list<string> */
    private array $used = [];

    /** @param  list<array{url: string, title: string, page_age: ?string}>  $results */
    public function __construct(array $results)
    {
        foreach ($results as $item) {
            if (is_string($item['url'] ?? null)) {
                $this->known[self::key($item['url'])] = $item;
            }
        }
    }

    /** Saring daftar URL dari AI: hanya yang terverifikasi, dicatat sebagai terpakai. @return list<string> */
    public function filter(mixed $urls, int $max = 3): array
    {
        $valid = collect(is_array($urls) ? $urls : [$urls])
            ->filter(fn ($u) => is_string($u) && isset($this->known[self::key($u)]))
            ->map(fn ($u) => $this->known[self::key($u)]['url'])->unique()->take($max)->values()->all();

        array_push($this->used, ...$valid);

        return $valid;
    }

    public function has(?string $url): bool
    {
        return is_string($url) && $url !== '' && isset($this->known[self::key($url)]);
    }

    /** Sumber terpakai (unik) beserta judulnya. @return list<array{url: string, title: string, page_age: ?string}> */
    public function used(): array
    {
        return collect(array_unique($this->used))->map(fn ($u) => $this->known[self::key($u)])->values()->all();
    }

    /** JSON pertama di teks jawaban AI. */
    public static function json(string $text): array
    {
        $start = strpos($text, '{');
        $end = strrpos($text, '}');
        $json = $start !== false && $end !== false && $end > $start ? json_decode(substr($text, $start, $end - $start + 1), true) : null;

        if (! is_array($json)) {
            throw new RuntimeException('Hasil riset tidak bisa dibaca. Coba jalankan lagi.');
        }

        return $json;
    }

    public static function str(mixed $value, int $max): string
    {
        return mb_substr(trim(strip_tags(is_scalar($value) ? (string) $value : '')), 0, $max);
    }

    /** Kunci pembanding URL: tanpa skema, www, garis miring & fragmen di akhir. */
    public static function key(string $url): string
    {
        $url = Str::before(trim($url), '#');

        return rtrim(preg_replace('#^https?://(www\.)?#i', '', mb_strtolower($url)), '/');
    }
}
