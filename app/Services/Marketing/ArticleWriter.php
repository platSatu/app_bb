<?php

namespace App\Services\Marketing;

use App\Jobs\WriteArticleDraft;
use App\Models\ContentResearchSetting;
use App\Models\MarketingArticleDraft;
use App\Models\MarketingStudy;
use App\Models\User;
use App\Models\WebArticle;
use App\Models\WebCategoryArticle;
use App\Services\Agent\BizbosKnowledge;
use DOMDocument;
use DOMElement;
use DOMNode;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Agent 2b · Draf artikel blog dari satu kata kunci SEO.
 * Fakta pihak luar dari pencarian web (sumber diverifikasi, ditaruh di "Referensi"); fakta bizbos dari basis pengetahuan.
 * HTML dibersihkan (hanya tag teks dasar, link hanya ke sumber terverifikasi atau bizbos.id).
 * Draf tidak pernah tayang sendiri: admin menyalinnya ke Website › Artikel sebagai NONAKTIF, menambah gambar, lalu mengaktifkan.
 */
class ArticleWriter
{
    private const ALLOWED_TAGS = ['h2', 'h3', 'p', 'ul', 'ol', 'li', 'strong', 'b', 'em', 'i', 'a', 'blockquote', 'br'];

    private const DROP_WITH_CONTENT = ['script', 'style', 'iframe', 'object', 'embed', 'form', 'input', 'button', 'svg', 'math', 'noscript', 'template'];

    public function __construct(private readonly ResearchAgent $research, private readonly BizbosKnowledge $knowledge) {}

    public function start(string $keyword, ?MarketingStudy $study, User $user, ?string $title = null): MarketingArticleDraft
    {
        $keyword = mb_strtolower(VerifiedSources::str($keyword, 150));

        if (mb_strlen($keyword) < 3) {
            throw new RuntimeException('Kata kunci terlalu pendek.');
        }

        if (MarketingArticleDraft::where('status', 'writing')->where('created_at', '>', now()->subMinutes(20))->count() >= 2) {
            throw new RuntimeException('Masih ada 2 artikel yang sedang ditulis. Tunggu salah satunya selesai dulu ya.');
        }

        $this->research->client(ContentResearchSetting::current());

        $draft = new MarketingArticleDraft();
        $draft->forceFill([
            'study_id' => $study?->getKey(),
            'keyword' => $keyword,
            'title' => $title ? VerifiedSources::str($title, 200) : null,
            'status' => 'writing',
            'created_by' => $user->getKey(),
        ])->save();

        WriteArticleDraft::dispatch($draft->getKey());

        return $draft;
    }

    /** Dijalankan job WriteArticleDraft. */
    public function write(MarketingArticleDraft $draft): void
    {
        try {
            $client = $this->research->client(ContentResearchSetting::current());
            $result = $client->research($this->system(), $this->prompt($draft), 8000, 6, ['country' => 'ID', 'timezone' => 'Asia/Jakarta']);
            $clean = $this->clean($result);

            $draft->forceFill($clean + [
                'status' => 'ready',
                'searches' => $result['searches'],
                'model' => $client->modelId(),
                'finished_at' => now(),
                'error' => null,
            ])->save();
        } catch (Throwable $e) {
            report($e);
            $message = $e instanceof RuntimeException ? $e->getMessage() : 'Penulisan artikel gagal karena kesalahan sistem.';
            $draft->forceFill(['status' => 'failed', 'error' => mb_substr($message, 0, 500), 'finished_at' => now()])->save();
        }
    }

    /** Salin draf ke Website › Artikel sebagai NONAKTIF (gambar diunggah admin di form artikel sebelum diaktifkan). */
    public function export(MarketingArticleDraft $draft, WebCategoryArticle $category, User $user): WebArticle
    {
        if ($draft->status !== 'ready' || blank($draft->body)) {
            throw new RuntimeException('Draf belum siap disalin.');
        }

        $article = WebArticle::create([
            'web_category_article_id' => $category->getKey(),
            'user_id' => $user->getKey(),
            'title' => (string) $draft->title,
            'slug' => $this->uniqueSlug((string) $draft->title),
            'description' => (string) $draft->body,
            'images' => '',
            'meta_keywords' => $draft->meta_keywords,
            'meta_descriptions' => $draft->meta_description,
            'date_publish' => null,
            'status' => 'inactive',
        ]);

        $draft->forceFill(['status' => 'exported', 'web_article_id' => $article->getKey()])->save();

        return $article;
    }

    /* ------------------------------------------------------------------ Prompt */

    private function system(): string
    {
        $kb = mb_substr($this->knowledge->build()['text'], 0, 10000);

        return 'Kamu penulis konten SEO untuk blog bizbos.id. Pembaca: pemilik dan admin tempat kursus, bimbel, les privat, dan studio di Indonesia. '
            ."bizbos (app.bizbos.id) adalah aplikasi untuk jadwal kelas, data murid, absensi, tagihan/SPP & link bayar, pengingat WhatsApp, dan halaman pendaftaran.\n\n"
            ."ATURAN (wajib):\n"
            ."1. Cari di web dulu untuk memahami apa yang dicari orang dengan kata kunci ini dan fakta pendukungnya.\n"
            ."2. Angka, statistik, aturan, atau kutipan dari luar HANYA kalau tertulis di sumber yang kamu buka; cantumkan URL-nya di \"sumber\". Jangan mengarang.\n"
            ."3. Fakta tentang bizbos HANYA dari BASIS PENGETAHUAN di bawah. Sebut bizbos secara wajar di 1-2 bagian sebagai solusi, bukan iklan di setiap paragraf.\n"
            ."4. Jangan menyebut atau menjelekkan merek lain. Jangan menyalin kalimat dari sumber; tulis dengan kata-katamu sendiri.\n"
            ."5. Bahasa Indonesia yang hangat, jelas, praktis. 900-1300 kata. Kata kunci muncul di judul, paragraf pertama, dan 1-2 subjudul secara alami.\n"
            ."6. HTML sederhana saja: <h2>, <h3>, <p>, <ul>, <ol>, <li>, <strong>, <em>. Tanpa <h1>, gambar, tabel, atau style. Akhiri dengan ajakan halus mencoba bizbos.\n\n"
            ."BASIS PENGETAHUAN BIZBOS:\n{$kb}\n\n"
            ."Setelah selesai, jawab HANYA dengan satu JSON:\n"
            .'{"judul": "maks 70 karakter", "meta_deskripsi": "120-155 karakter", "kata_kunci_meta": "3-6 frasa dipisah koma", "isi_html": "...", "sumber": ["https://..."]}';
    }

    private function prompt(MarketingArticleDraft $draft): string
    {
        $existing = WebArticle::latest()->limit(40)->pluck('title')->all();

        return 'Tanggal hari ini: '.now()->locale('id')->translatedFormat('l, d F Y').".\n"
            ."KATA KUNCI UTAMA: {$draft->keyword}\n"
            .($draft->title ? "Usulan judul (boleh diperbaiki): {$draft->title}\n" : '')
            ."Judul artikel yang sudah ada di blog (jangan sama):\n- ".(implode("\n- ", $existing) ?: '(belum ada)');
    }

    /* ------------------------------------------------------------------ Verifikasi & pembersihan */

    /** @param  array{text: string, results: list<array>}  $result */
    public function clean(array $result): array
    {
        $json = VerifiedSources::json((string) $result['text']);
        $sources = new VerifiedSources($result['results']);
        $title = VerifiedSources::str($json['judul'] ?? '', 200);
        $verified = $sources->filter($json['sumber'] ?? [], 8);
        $body = $this->sanitize((string) ($json['isi_html'] ?? ''), $sources);

        if ($title === '' || mb_strlen(strip_tags($body)) < 1500) {
            throw new RuntimeException('Artikel yang ditulis AI terlalu pendek atau tidak bisa dibaca. Coba tulis ulang.');
        }

        if ($verified !== []) {
            $body .= "\n<h3>Referensi</h3>\n<ul>\n".collect($sources->used())->whereIn('url', $verified)
                ->map(fn ($s) => '<li><a href="'.e($s['url']).'" target="_blank" rel="nofollow noopener">'.e($s['title'] ?: parse_url($s['url'], PHP_URL_HOST)).'</a></li>')
                ->implode("\n")."\n</ul>";
        }

        return [
            'title' => $title,
            'meta_description' => VerifiedSources::str($json['meta_deskripsi'] ?? '', 300),
            'meta_keywords' => VerifiedSources::str($json['kata_kunci_meta'] ?? '', 300),
            'body' => $body,
            'sources' => collect($sources->used())->whereIn('url', $verified)->values()->all(),
        ];
    }

    /** Hanya tag teks dasar; atribut dibuang kecuali href aman (sumber terverifikasi atau bizbos.id). */
    public function sanitize(string $html, VerifiedSources $sources): string
    {
        if (trim($html) === '') {
            return '';
        }

        $doc = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8"><div id="root">'.$html.'</div>', LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $root = $doc->getElementById('root');

        if (! $root) {
            return '';
        }

        $this->walk($root, $sources);

        $out = '';

        foreach (iterator_to_array($root->childNodes) as $child) {
            $out .= $doc->saveHTML($child);
        }

        // Rapikan paragraf kosong & spasi berlebih.
        $out = preg_replace(['#<p>\s*</p>#u', "/\n{3,}/"], ['', "\n\n"], $out);

        return trim((string) $out);
    }

    private function walk(DOMNode $node, VerifiedSources $sources): void
    {
        foreach (iterator_to_array($node->childNodes) as $child) {
            if ($child->nodeType === XML_COMMENT_NODE || $child->nodeType === XML_PI_NODE) {
                $node->removeChild($child);

                continue;
            }

            if (! $child instanceof DOMElement) {
                continue;
            }

            $tag = strtolower($child->tagName);

            if (in_array($tag, self::DROP_WITH_CONTENT, true)) {
                $node->removeChild($child);

                continue;
            }

            $this->walk($child, $sources);

            if ($tag === 'h1') {
                $replacement = $child->ownerDocument->createElement('h2');

                while ($child->firstChild) {
                    $replacement->appendChild($child->firstChild);
                }

                $node->replaceChild($replacement, $child);

                continue;
            }

            if (! in_array($tag, self::ALLOWED_TAGS, true)) {
                $this->unwrap($child);

                continue;
            }

            $href = $tag === 'a' ? trim($child->getAttribute('href')) : '';

            foreach (iterator_to_array($child->attributes) as $attribute) {
                $child->removeAttribute($attribute->nodeName);
            }

            if ($tag === 'a') {
                if ($this->allowedLink($href, $sources)) {
                    $child->setAttribute('href', $href);
                    $child->setAttribute('target', '_blank');

                    if (! $this->isBizbos($href)) {
                        $child->setAttribute('rel', 'nofollow noopener');
                    }
                } else {
                    $this->unwrap($child);
                }
            }
        }
    }

    private function unwrap(DOMElement $element): void
    {
        $parent = $element->parentNode;

        while ($element->firstChild) {
            $parent->insertBefore($element->firstChild, $element);
        }

        $parent->removeChild($element);
    }

    private function allowedLink(string $href, VerifiedSources $sources): bool
    {
        return preg_match('#^https?://#i', $href) === 1 && ($this->isBizbos($href) || $sources->has($href));
    }

    private function isBizbos(string $href): bool
    {
        $host = strtolower((string) parse_url($href, PHP_URL_HOST));

        return $host === 'bizbos.id' || str_ends_with($host, '.bizbos.id');
    }

    private function uniqueSlug(string $title): string
    {
        $base = Str::slug($title) ?: 'artikel';
        $slug = $base;
        $i = 1;

        while (WebArticle::where('slug', $slug)->exists()) {
            $slug = $base.'-'.(++$i);
        }

        return $slug;
    }
}
