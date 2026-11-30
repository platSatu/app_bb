<?php

namespace App\Services\Marketing;

use App\Jobs\RunMarketingStudy;
use App\Models\AiKnowledgeNote;
use App\Models\AiUnanswered;
use App\Models\ContentResearchSetting;
use App\Models\MarketingStudy;
use App\Models\Prospect;
use App\Models\User;
use App\Models\WebArticle;
use App\Services\Agent\BizbosKnowledge;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Agent 2 · SEO & Kompetitor.
 *  2b SEO: kata kunci yang dicari pemilik usaha kursus/bimbel, dari pencarian web (hasil teratas = bukti ada pencarian & pesaing konten)
 *     + pertanyaan pelanggan bizbos sendiri. Tanpa angka volume pencarian (web search tidak memberi data itu; "minat" = perkiraan AI).
 *  2c Kompetitor: aplikasi sejenis, fitur & harga HANYA dari halaman yang benar-benar dibuka, dibandingkan dengan basis pengetahuan bizbos.
 * Semua temuan tanpa sumber terverifikasi dibuang. Penyedia & model ikut pengaturan Riset Mingguan (Anthropic).
 */
class StudyAgent
{
    private const MAX_KEYWORDS = 15;

    private const MAX_COMPETITORS = 6;

    public function __construct(private readonly ResearchAgent $research, private readonly BizbosKnowledge $knowledge) {}

    public function start(string $type, ?string $input, ?User $user): MarketingStudy
    {
        if (! in_array($type, [MarketingStudy::TYPE_SEO, MarketingStudy::TYPE_COMPETITOR], true)) {
            throw new RuntimeException('Jenis riset tidak dikenal.');
        }

        $running = MarketingStudy::where('type', $type)->where('status', 'running')->latest()->first();

        if ($running?->isRunning()) {
            throw new RuntimeException('Riset sebelumnya masih berjalan. Tunggu sampai selesai dulu ya.');
        }

        $this->research->client(ContentResearchSetting::current()); // penyedia belum siap = langsung beri tahu

        $study = new MarketingStudy();
        $study->forceFill([
            'type' => $type,
            'status' => 'running',
            'input' => filled($input) ? mb_substr(trim(strip_tags((string) $input)), 0, 1000) : null,
            'created_by' => $user?->getKey(),
        ])->save();

        RunMarketingStudy::dispatch($study->getKey());

        return $study;
    }

    /** Dijalankan job RunMarketingStudy. */
    public function run(MarketingStudy $study): void
    {
        $setting = ContentResearchSetting::current();

        try {
            $client = $this->research->client($setting);
            $searches = max(4, min(15, (int) $setting->max_searches + 2));
            [$system, $prompt] = $study->type === MarketingStudy::TYPE_SEO ? $this->seoPrompt($study) : $this->competitorPrompt($study);
            $result = $client->research($system, $prompt, 7000, $searches, ['country' => 'ID', 'timezone' => 'Asia/Jakarta']);
            $clean = $study->type === MarketingStudy::TYPE_SEO ? $this->cleanSeo($result) : $this->cleanCompetitor($result);

            $study->forceFill($clean + [
                'status' => 'ready',
                'searches' => $result['searches'],
                'model' => $client->modelId(),
                'finished_at' => now(),
                'error' => null,
            ])->save();
        } catch (Throwable $e) {
            report($e);
            $message = $e instanceof RuntimeException ? $e->getMessage() : 'Riset gagal karena kesalahan sistem.';
            $study->forceFill(['status' => 'failed', 'error' => mb_substr($message, 0, 500), 'finished_at' => now()])->save();
        }
    }

    /**
     * Ringkasan banding kompetitor -> catatan pengetahuan Agent Bizbos (aktif), supaya CS bisa menjawab
     * "apa bedanya dengan X" dengan jujur & adil. Riset yang sama memperbarui catatan yang sama.
     */
    public function saveToKnowledge(MarketingStudy $study, User $user): AiKnowledgeNote
    {
        if ($study->type !== MarketingStudy::TYPE_COMPETITOR || $study->status !== 'ready') {
            throw new RuntimeException('Hanya hasil banding kompetitor yang sudah selesai yang bisa disimpan.');
        }

        $extra = (array) $study->extra;
        $lines = ['Hasil riset web '.$study->finished_at?->locale('id')->translatedFormat('d F Y').'. Info pihak lain bisa berubah; sebut "menurut info di situs mereka".'];

        if ($answer = trim((string) ($extra['answer'] ?? ''))) {
            $lines[] = "\nCara menjawab \"apa bedanya dengan aplikasi lain?\":\n".$answer;
        }

        if ($points = (array) ($extra['positioning'] ?? [])) {
            $lines[] = "\nKeunggulan bizbos (dari basis pengetahuan):\n- ".implode("\n- ", $points);
        }

        $lines[] = "\nAplikasi lain yang sering dibandingkan:";

        foreach ((array) $study->items as $item) {
            $line = '- '.$item['name'].(! empty($item['focus']) ? ': '.$item['focus'] : '');
            $line .= ! empty($item['price']) ? ' Harga menurut situsnya: '.$item['price'].'.' : '';
            $lines[] = $line;
        }

        $lines[] = "\nAturan: jangan menjelekkan aplikasi lain, jangan menyebut harga pihak lain kecuali ditanya, dan arahkan ke kebutuhan pelanggan.";
        $content = Str::limit(implode("\n", $lines), AiKnowledgeNote::MAX_CONTENT - 10, '…');
        $note = $study->knowledge_note_id ? AiKnowledgeNote::find($study->knowledge_note_id) : null;
        $note ??= new AiKnowledgeNote();

        $note->fill(['title' => 'Perbandingan dengan aplikasi lain', 'content' => $content, 'is_active' => true])
            ->forceFill(['updated_by' => $user->getKey()] + ($note->exists ? [] : ['source' => 'manual', 'created_by' => $user->getKey(), 'sort_order' => 90]))
            ->save();

        $study->forceFill(['knowledge_note_id' => $note->getKey()])->save();

        return $note;
    }

    /* ------------------------------------------------------------------ Prompt */

    private function base(): string
    {
        return 'Kamu analis pemasaran untuk bizbos (app.bizbos.id), aplikasi untuk usaha kecil Indonesia terutama kursus, bimbel, les privat, '
            .'studio musik/tari, dan penyelenggara event: jadwal kelas, data murid, absensi, tagihan/SPP & link bayar online, pengingat & broadcast WhatsApp, '
            ."halaman website (Pages), dan tiket event.\n\n"
            ."ATURAN AKURASI (wajib):\n"
            ."1. Semua fakta tentang pihak luar WAJIB dari hasil pencarian web, dan setiap butir WAJIB mencantumkan URL sumber persis seperti di hasil pencarian.\n"
            ."2. Jangan mengarang angka, harga, statistik, atau kutipan. Tulis angka/harga hanya kalau tertulis di sumber yang kamu cantumkan.\n"
            ."3. Fakta tentang bizbos HANYA dari BASIS PENGETAHUAN BIZBOS di bawah. Jangan menjanjikan fitur yang tidak tertulis.\n"
            ."4. Utamakan sumber Indonesia yang kredibel dan terbaru.\n\n";
    }

    /** @return array{0: string, 1: string} */
    private function seoPrompt(MarketingStudy $study): array
    {
        $articles = WebArticle::latest()->limit(40)->pluck('title')->all();
        $questions = AiUnanswered::where('created_at', '>=', now()->subDays(60))->latest()->limit(20)->pluck('question')
            ->map(fn ($q) => mb_substr(trim((string) preg_replace(['/[\w.+-]+@[\w-]+\.[\w.]+/u', '/\+?\d[\d\s().-]{7,}\d/u'], ['[email]', '[nomor]'], (string) $q)), 0, 200))
            ->filter()->values()->all();
        $segments = Prospect::whereNotNull('segment')->selectRaw('segment, COUNT(*) AS total')->groupBy('segment')->orderByDesc('total')->limit(8)->pluck('segment')->all();

        $system = $this->base()
            ."TUGAS: riset kata kunci SEO untuk blog bizbos.id. Cari di web apa yang diketik pemilik/admin tempat kursus & bimbel di Google "
            ."(masalah mengelola murid, jadwal, absensi, tagihan SPP, promosi, aplikasi pengelola). Untuk tiap kata kunci, cari kata kunci itu "
            ."dan cantumkan 1-3 URL halaman yang muncul (bukti orang membahasnya & siapa pesaing kontennya).\n"
            ."- Kata kunci berbahasa Indonesia, 2-6 kata, seperti yang benar-benar diketik orang.\n"
            ."- \"minat\" adalah PERKIRAAN kamu (tinggi/sedang/rendah) dari banyaknya halaman yang membahas, bukan data volume.\n"
            ."- \"niat\": informasi (cari cara/tips), komersial (cari/bandingkan aplikasi), atau navigasi (cari merek tertentu).\n"
            ."- Usulkan judul artikel yang menjawab kata kunci itu, berguna, dan tidak clickbait; jangan sama dengan artikel yang sudah ada.\n\n"
            ."Setelah selesai mencari, jawab HANYA dengan satu JSON:\n"
            .'{"ringkasan": "2-3 kalimat: peluang SEO utama", "kata_kunci": [{"kata_kunci": "...", "niat": "informasi|komersial|navigasi", '
            .'"minat": "tinggi|sedang|rendah", "alasan": "maks 200 karakter", "judul_artikel": "maks 100 karakter", "sumber": ["https://..."]}]}'
            ."\nMaksimal ".self::MAX_KEYWORDS.' kata kunci, urutkan dari peluang terbesar.';

        $prompt = 'Tanggal hari ini: '.now()->locale('id')->translatedFormat('l, d F Y').".\n"
            .($study->input ? "FOKUS DARI ADMIN: {$study->input}\n" : '')
            .'Segmen usaha prospek bizbos: '.(implode(', ', $segments) ?: 'kursus, bimbel, les privat')."\n"
            ."Pertanyaan pelanggan yang belum terjawab (disamarkan):\n- ".(implode("\n- ", $questions) ?: '(belum ada)')."\n"
            ."Judul artikel blog bizbos yang SUDAH ada (jangan diulang):\n- ".(implode("\n- ", $articles) ?: '(belum ada)');

        return [$system, $prompt];
    }

    /** @return array{0: string, 1: string} */
    private function competitorPrompt(MarketingStudy $study): array
    {
        $kb = mb_substr($this->knowledge->build()['text'], 0, 12000);

        $system = $this->base()
            ."TUGAS: bandingkan bizbos dengan aplikasi sejenis di Indonesia (pengelola kursus/bimbel/les/sekolah non-formal, tagihan SPP, jadwal & absensi). "
            .'Buka situs resmi masing-masing aplikasi (halaman fitur & harga) supaya datanya akurat.'."\n"
            ."- Bersikap adil dan faktual: tulis apa yang DITULIS sumber, jangan menebak kekurangan pihak lain. Kalau harga tidak tertulis, kosongkan.\n"
            ."- \"posisi_bizbos\": 3-5 poin pembeda bizbos yang DIDUKUNG basis pengetahuan (misalnya gabungan fitur, harga paket, WhatsApp).\n"
            ."- \"jawaban_cs\": 2-4 kalimat contoh jawaban CS bizbos saat calon pelanggan bertanya \"apa bedanya dengan aplikasi X?\": "
            ."sopan, tidak menjelekkan, fokus ke kebutuhan pelanggan dan keunggulan bizbos.\n\n"
            ."BASIS PENGETAHUAN BIZBOS:\n{$kb}\n\n"
            ."Setelah selesai mencari, jawab HANYA dengan satu JSON:\n"
            .'{"ringkasan": "2-3 kalimat peta persaingan", "kompetitor": [{"nama": "...", "situs": "https://...", "fokus": "maks 150 karakter: untuk siapa & fungsi utama", '
            .'"fitur": ["maks 6 butir singkat"], "harga": "persis seperti di sumber, atau kosong", "keunggulan": ["maks 3 butir menurut sumber"], '
            .'"beda_dengan_bizbos": "maks 250 karakter, adil", "sumber": ["https://..."]}], "posisi_bizbos": ["..."], "jawaban_cs": "..."}'
            ."\nMaksimal ".self::MAX_COMPETITORS.' aplikasi.';

        $prompt = 'Tanggal hari ini: '.now()->locale('id')->translatedFormat('l, d F Y').".\n"
            .($study->input
                ? "Bandingkan dengan aplikasi berikut (dari admin): {$study->input}. Kalau ada yang tidak ditemukan situsnya, lewati."
                : 'Cari sendiri aplikasi pengelola kursus/bimbel yang paling banyak dibahas di Indonesia saat ini.');

        return [$system, $prompt];
    }

    /* ------------------------------------------------------------------ Verifikasi hasil */

    /** @param  array{text: string, results: list<array>}  $result */
    public function cleanSeo(array $result): array
    {
        $json = VerifiedSources::json((string) $result['text']);
        $sources = new VerifiedSources($result['results']);
        $items = [];
        $seen = [];

        foreach ((array) ($json['kata_kunci'] ?? []) as $row) {
            if (! is_array($row) || count($items) >= self::MAX_KEYWORDS) {
                continue;
            }

            $keyword = mb_strtolower(VerifiedSources::str($row['kata_kunci'] ?? '', 100));
            $urls = $sources->filter($row['sumber'] ?? []);

            // Wajib ada bukti dari hasil pencarian; kata kunci ganda dibuang.
            if (mb_strlen($keyword) < 3 || $urls === [] || isset($seen[$keyword])) {
                continue;
            }

            $seen[$keyword] = true;
            $items[] = [
                'keyword' => $keyword,
                'intent' => array_key_exists($row['niat'] ?? '', MarketingStudy::INTENTS) ? $row['niat'] : 'informasi',
                'interest' => array_key_exists($row['minat'] ?? '', MarketingStudy::INTEREST) ? $row['minat'] : 'sedang',
                'reason' => VerifiedSources::str($row['alasan'] ?? '', 200),
                'title' => VerifiedSources::str($row['judul_artikel'] ?? '', 100) ?: Str::ucfirst($keyword),
                'sources' => $urls,
            ];
        }

        if ($items === []) {
            throw new RuntimeException('Riset selesai, tapi tidak ada kata kunci yang buktinya bisa diverifikasi. Coba jalankan lagi atau ubah fokus.');
        }

        return ['summary' => VerifiedSources::str($json['ringkasan'] ?? '', 600), 'items' => $items, 'extra' => null, 'sources' => $sources->used()];
    }

    /** @param  array{text: string, results: list<array>}  $result */
    public function cleanCompetitor(array $result): array
    {
        $json = VerifiedSources::json((string) $result['text']);
        $sources = new VerifiedSources($result['results']);
        $list = fn ($value, int $count, int $len) => collect(is_array($value) ? $value : [])
            ->map(fn ($v) => VerifiedSources::str($v, $len))->filter()->unique()->take($count)->values()->all();
        $items = [];

        foreach ((array) ($json['kompetitor'] ?? []) as $row) {
            if (! is_array($row) || count($items) >= self::MAX_COMPETITORS) {
                continue;
            }

            $name = VerifiedSources::str($row['nama'] ?? '', 80);
            $urls = $sources->filter(array_merge((array) ($row['sumber'] ?? []), [$row['situs'] ?? null]), 4);

            // Tanpa sumber terverifikasi = tidak ditampilkan; bizbos sendiri tidak dihitung sebagai kompetitor.
            if ($name === '' || $urls === [] || str_contains(mb_strtolower($name), 'bizbos')) {
                continue;
            }

            // Situs resmi hanya ditampilkan kalau domainnya sama dengan salah satu sumber yang benar-benar dibuka.
            $hosts = array_map(fn ($u) => preg_replace('/^www\./', '', (string) parse_url($u, PHP_URL_HOST)), $urls);
            $siteHost = is_string($row['situs'] ?? null) ? preg_replace('/^www\./', '', (string) parse_url($row['situs'], PHP_URL_HOST)) : '';
            $site = $siteHost !== '' && in_array($siteHost, $hosts, true) ? 'https://'.$siteHost : null;

            $items[] = [
                'name' => $name,
                'site' => $site,
                'focus' => VerifiedSources::str($row['fokus'] ?? '', 150),
                'features' => $list($row['fitur'] ?? [], 6, 80),
                'price' => VerifiedSources::str($row['harga'] ?? '', 200),
                'strengths' => $list($row['keunggulan'] ?? [], 3, 120),
                'difference' => VerifiedSources::str($row['beda_dengan_bizbos'] ?? '', 250),
                'sources' => $urls,
            ];
        }

        if ($items === []) {
            throw new RuntimeException('Riset selesai, tapi tidak ada aplikasi yang sumbernya bisa diverifikasi. Coba jalankan lagi atau tulis nama aplikasinya.');
        }

        return [
            'summary' => VerifiedSources::str($json['ringkasan'] ?? '', 600),
            'items' => $items,
            'extra' => [
                'positioning' => $list($json['posisi_bizbos'] ?? [], 5, 200),
                'answer' => VerifiedSources::str($json['jawaban_cs'] ?? '', 700),
            ],
            'sources' => $sources->used(),
        ];
    }
}
