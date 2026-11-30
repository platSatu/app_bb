<?php

namespace App\Services\Marketing;

use App\Jobs\RunContentResearch;
use App\Models\AiProvider;
use App\Models\AiUnanswered;
use App\Models\ContentPost;
use App\Models\ContentResearchReport;
use App\Models\ContentResearchSetting;
use App\Models\Prospect;
use App\Models\SocialMessage;
use App\Models\User;
use App\Models\UserBranch;
use App\Models\WaChat;
use App\Models\WaDevice;
use App\Models\WaMessage;
use App\Services\Ai\AiClient;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Agent 2 · Riset Mingguan. Dua sumber:
 *  1. data bizbos sendiri (pertanyaan pelanggan di Inbox & WhatsApp Official, "Belum terjawab", segmen prospek yang membalas)
 *     — nomor & email disamarkan sebelum dikirim ke AI;
 *  2. pencarian web resmi Claude.
 * Akurasi: setiap temuan dari web wajib punya link yang ADA di hasil pencarian yang benar-benar dibuka; yang tidak bisa
 * diverifikasi dibuang. Ide konten wajib menunjuk ke temuan. Hasil hanya usulan: admin memilih ide, lalu Konten Harian
 * membuat draf seperti biasa (tetap perlu disetujui).
 */
class ResearchAgent
{
    private const MAX_FINDINGS = 12;

    private const MAX_IDEAS = 10;

    private const FORMATS = ['reel', 'carousel', 'image'];

    /** Mulai riset di antrean. */
    public function start(?User $user, string $trigger = 'manual'): ContentResearchReport
    {
        $running = ContentResearchReport::where('status', 'running')->latest()->first();

        if ($running?->isRunning()) {
            throw new RuntimeException('Riset sebelumnya masih berjalan. Tunggu sampai selesai dulu ya.');
        }

        $this->client(ContentResearchSetting::current()); // penyedia belum siap = langsung beri tahu

        $report = new ContentResearchReport();
        $report->forceFill(['status' => 'running', 'trigger' => $trigger, 'created_by' => $user?->getKey()])->save();

        RunContentResearch::dispatch($report->getKey());

        return $report;
    }

    /** Dijalankan job RunContentResearch. */
    public function run(ContentResearchReport $report): void
    {
        $setting = ContentResearchSetting::current();

        try {
            $client = $this->client($setting);
            $internal = $this->internalData();
            $result = $client->research($this->system($setting), $this->prompt($internal), 6000, max(3, min(15, (int) $setting->max_searches)), [
                'country' => 'ID', 'timezone' => 'Asia/Jakarta',
            ]);
            $clean = $this->clean($result, $internal['has_data']);

            $report->forceFill($clean + [
                'status' => 'ready',
                'internal' => $internal['counts'],
                'searches' => $result['searches'],
                'model' => $client->modelId(),
                'finished_at' => now(),
                'error' => null,
            ])->save();
        } catch (Throwable $e) {
            report($e);
            $message = $e instanceof RuntimeException ? $e->getMessage() : 'Riset gagal karena kesalahan sistem.';
            $report->forceFill(['status' => 'failed', 'error' => mb_substr($message, 0, 500), 'finished_at' => now()])->save();
        }
    }

    /**
     * Arahan untuk rencana Konten Harian dari ide terpilih.
     *
     * @param  list<int>  $indexes
     */
    public function brief(ContentResearchReport $report, array $indexes): string
    {
        $ideas = collect((array) $report->ideas)->only($indexes)->values();

        if ($ideas->isEmpty()) {
            throw new RuntimeException('Pilih minimal satu ide dulu.');
        }

        $lines = $ideas->map(fn ($idea, $i) => ($i + 1).'. '.$idea['title'].' — '.$idea['angle'].' (format saran: '.$idea['format'].')')->implode("\n");

        return "IDE DARI RISET MINGGU INI. Pakai sebagai tema konten, satu ide per slot secara berurutan; pilih ide yang judulnya belum dipakai. "
            ."Format saran boleh diabaikan kalau format slot berbeda. Jangan menambah angka, data, atau klaim yang tidak tertulis di sini:\n".$lines;
    }

    /** Penyedia riset: pilihan di pengaturan, atau penyedia Anthropic pertama. */
    public function client(ContentResearchSetting $setting): AiClient
    {
        $provider = ($setting->ai_provider_id ? AiProvider::find($setting->ai_provider_id) : null)
            ?? AiProvider::where('driver', 'anthropic')->orderByDesc('is_active')->orderBy('created_at')->first();

        if (! $provider || $provider->driver !== 'anthropic') {
            throw new RuntimeException('Riset web butuh penyedia Anthropic (Claude langsung). Tambahkan di Settings › AI (tidak perlu diaktifkan), lalu pilih di pengaturan riset.');
        }

        return (new AiClient($provider))->withModel($setting->ai_model);
    }

    /* ------------------------------------------------------------------ Data bizbos sendiri */

    /** @return array{text: string, counts: array<string, int>, has_data: bool} */
    private function internalData(): array
    {
        $since = now()->subDays(30);
        $mask = fn (?string $text) => mb_substr(trim((string) preg_replace(
            ['/[\w.+-]+@[\w-]+\.[\w.]+/u', '/\+?\d[\d\s().-]{7,}\d/u', '/\s+/u'], ['[email]', '[nomor]', ' '], (string) $text,
        )), 0, 300);

        $unanswered = AiUnanswered::where('created_at', '>=', $since)->latest()->limit(30)->pluck('question')->map($mask)->filter()->values();
        $social = SocialMessage::where('direction', 'in')->where('sent_at', '>=', $since)->whereNotNull('text')
            ->latest('sent_at')->limit(40)->pluck('text')->map($mask)->filter(fn ($t) => mb_strlen($t) >= 8)->values();

        $devices = WaDevice::whereIn('branch_id', UserBranch::whereHas('user', fn ($q) => $q->where('user_type', User::TYPE_SUPERADMIN))->pluck('id'))->pluck('id');
        $whatsapp = $devices->isEmpty() ? collect() : WaMessage::whereIn('chat_id', WaChat::whereIn('device_id', $devices)->where('is_group', false)->select('id'))
            ->where('from_me', false)->where('type', 'text')->where('sent_at', '>=', $since)
            ->latest('sent_at')->limit(40)->pluck('body')->map($mask)->filter(fn ($t) => mb_strlen($t) >= 8)->values();

        $segments = Prospect::whereNotNull('segment')->selectRaw('segment, COUNT(*) AS total, SUM(CASE WHEN wa_status IN (\'replied\', \'interested\', \'customer\') THEN 1 ELSE 0 END) AS warm')
            ->groupBy('segment')->orderByDesc('warm')->limit(8)->get()
            ->map(fn ($row) => $row->segment.': '.$row->total.' prospek, '.(int) $row->warm.' membalas/tertarik')->values();

        $titles = ContentPost::latest()->limit(30)->pluck('title')->values();

        $sections = array_filter([
            'Pertanyaan yang belum bisa dijawab agent (30 hari)' => $unanswered->all(),
            'Pesan masuk di Instagram/Facebook/YouTube (30 hari, contoh)' => $social->all(),
            'Pesan masuk di WhatsApp Official (30 hari, contoh)' => $whatsapp->all(),
            'Segmen prospek' => $segments->all(),
        ]);

        return [
            'text' => collect($sections)->map(fn ($items, $title) => "## {$title}\n- ".implode("\n- ", $items))->implode("\n\n")
                ."\n\n## Judul konten yang sudah dibuat (jangan diulang)\n- ".($titles->implode("\n- ") ?: '(belum ada)'),
            'counts' => ['unanswered' => $unanswered->count(), 'social' => $social->count(), 'whatsapp' => $whatsapp->count(), 'segments' => $segments->count()],
            'has_data' => $unanswered->isNotEmpty() || $social->isNotEmpty() || $whatsapp->isNotEmpty(),
        ];
    }

    /* ------------------------------------------------------------------ Prompt */

    private function system(ContentResearchSetting $setting): string
    {
        return 'Kamu peneliti pasar & content strategist untuk bizbos (app.bizbos.id), aplikasi untuk usaha kecil Indonesia: jadwal kelas, data murid, '
            ."tagihan & link bayar online, pengingat & broadcast WhatsApp, halaman website (Pages), dan tiket event.\n\n"
            ."FOKUS RISET:\n".$setting->focusText()."\n\n"
            ."ATURAN AKURASI (wajib):\n"
            ."1. Temuan dari luar bizbos WAJIB berasal dari hasil pencarian web, dan setiap temuan WAJIB mencantumkan URL sumber persis seperti di hasil pencarian.\n"
            ."2. Jangan mengarang angka, statistik, kutipan, atau nama orang. Sebut angka hanya kalau tertulis di sumber yang kamu cantumkan.\n"
            ."3. Utamakan sumber Indonesia yang kredibel dan terbaru (media nasional, situs pemerintah/lembaga pendidikan, asosiasi). Hindari forum anonim.\n"
            ."4. Temuan dari DATA BIZBOS (pesan pelanggan) ditandai \"internal\": true dan sumbernya dikosongkan. Jangan mengutip pesan pelanggan kata per kata.\n"
            ."5. Jangan menyebut atau menjelekkan merek/aplikasi lain.\n"
            ."6. Ide konten harus berguna untuk pemilik usaha (edukasi/solusi), bukan iklan keras, dan setiap ide menunjuk ke nomor temuan yang mendasarinya.\n\n"
            ."Setelah selesai mencari, jawab HANYA dengan satu JSON:\n"
            .'{"ringkasan": "2-3 kalimat inti minggu ini", '
            .'"temuan": [{"judul": "maks 100 karakter", "isi": "maks 300 karakter", "jenis": "kebutuhan|pertanyaan|tren|momen", "internal": false, "sumber": ["https://..."]}], '
            .'"ide": [{"judul": "maks 100 karakter", "sudut": "maks 200 karakter: isi & cara penyampaian", "format": "reel|carousel|image", "alasan": "maks 200 karakter", "temuan": [0, 2]}]}'
            ."\nMaksimal ".self::MAX_FINDINGS.' temuan dan '.self::MAX_IDEAS.' ide. Nomor temuan dimulai dari 0.';
    }

    private function prompt(array $internal): string
    {
        return 'Tanggal hari ini: '.now()->locale('id')->translatedFormat('l, d F Y').".\n"
            ."Lakukan riset minggu ini sesuai fokus. Gabungkan dengan DATA BIZBOS berikut (sudah disamarkan):\n\n"
            .$internal['text'];
    }

    /* ------------------------------------------------------------------ Verifikasi hasil */

    /**
     * Ubah jawaban AI menjadi data bersih. Sumber yang tidak ada di hasil pencarian dibuang; temuan web tanpa sumber
     * terverifikasi dibuang; ide tanpa temuan yang tersisa dibuang.
     *
     * @param  array{text: string, results: list<array{url: string, title: string, page_age: ?string}>}  $result
     * @return array{summary: string, findings: list<array>, ideas: list<array>, sources: list<array>}
     */
    public function clean(array $result, bool $hasInternal): array
    {
        $text = (string) $result['text'];
        $start = strpos($text, '{');
        $end = strrpos($text, '}');
        $json = $start !== false && $end !== false && $end > $start ? json_decode(substr($text, $start, $end - $start + 1), true) : null;

        if (! is_array($json)) {
            throw new RuntimeException('Hasil riset tidak bisa dibaca. Coba jalankan lagi.');
        }

        $str = fn ($value, int $max) => mb_substr(trim(strip_tags(is_scalar($value) ? (string) $value : '')), 0, $max);
        $known = [];

        foreach ($result['results'] as $item) {
            $known[self::urlKey($item['url'])] = $item;
        }

        $findings = [];
        $map = []; // indeks temuan asli -> indeks setelah disaring
        $used = [];

        foreach (array_slice((array) ($json['temuan'] ?? []), 0, self::MAX_FINDINGS * 2) as $i => $row) {
            if (! is_array($row) || count($findings) >= self::MAX_FINDINGS) {
                continue;
            }

            $title = $str($row['judul'] ?? '', 100);
            $body = $str($row['isi'] ?? '', 300);
            $internal = ($row['internal'] ?? false) === true;
            $sources = collect((array) ($row['sumber'] ?? []))->filter(fn ($u) => is_string($u) && isset($known[self::urlKey($u)]))
                ->map(fn ($u) => $known[self::urlKey($u)]['url'])->unique()->take(3)->values()->all();

            if ($title === '' || $body === '') {
                continue;
            }

            // Temuan web wajib bersumber; temuan internal hanya sah kalau memang ada data bizbos yang dikirim.
            if ((! $internal && $sources === []) || ($internal && ! $hasInternal)) {
                continue;
            }

            $kind = in_array($row['jenis'] ?? '', array_keys(ContentResearchReport::KINDS), true) ? $row['jenis'] : 'kebutuhan';
            $map[$i] = count($findings);
            $findings[] = ['title' => $title, 'body' => $body, 'kind' => $internal ? 'pertanyaan' : $kind, 'internal' => $internal, 'sources' => $internal ? [] : $sources];
            array_push($used, ...$sources);
        }

        if ($findings === []) {
            throw new RuntimeException('Riset selesai, tapi tidak ada temuan yang sumbernya bisa diverifikasi. Coba jalankan lagi atau perluas fokus riset.');
        }

        $ideas = [];

        foreach ((array) ($json['ide'] ?? []) as $row) {
            if (! is_array($row) || count($ideas) >= self::MAX_IDEAS) {
                continue;
            }

            $refs = collect((array) ($row['temuan'] ?? []))->filter(fn ($n) => is_numeric($n) && isset($map[(int) $n]))
                ->map(fn ($n) => $map[(int) $n])->unique()->values()->all();
            $title = $str($row['judul'] ?? '', 100);

            if ($title === '' || $refs === []) {
                continue;
            }

            $ideas[] = [
                'title' => $title,
                'angle' => $str($row['sudut'] ?? '', 200),
                'format' => in_array($row['format'] ?? '', self::FORMATS, true) ? $row['format'] : 'carousel',
                'reason' => $str($row['alasan'] ?? '', 200),
                'findings' => $refs,
            ];
        }

        return [
            'summary' => $str($json['ringkasan'] ?? '', 600),
            'findings' => $findings,
            'ideas' => $ideas,
            'sources' => collect(array_unique($used))->map(fn ($u) => $known[self::urlKey($u)])->values()->all(),
        ];
    }

    /** Kunci pembanding URL: tanpa skema, www, garis miring & fragmen di akhir. */
    private static function urlKey(string $url): string
    {
        $url = Str::before(trim($url), '#');

        return rtrim(preg_replace('#^https?://(www\.)?#i', '', mb_strtolower($url)), '/');
    }
}
