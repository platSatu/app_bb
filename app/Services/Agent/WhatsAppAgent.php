<?php

namespace App\Services\Agent;

use App\Jobs\AgentWhatsAppReply;
use App\Models\AiUnanswered;
use App\Models\Prospect;
use App\Models\SocialInboxSetting;
use App\Models\UserBranch;
use App\Models\WaChat;
use App\Models\WaMessage;
use App\Services\WhatsApp\Bot\BotReply;
use App\Services\WhatsApp\Bot\BotRouter;
use App\Services\WhatsApp\WaGateway;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Agent Bizbos di WhatsApp: langkah terakhir BotRouter, hanya untuk nomor di branch milik superadmin.
 *
 * Alur:
 *  1. BotRouter sudah melewati semua pengaman lama (STOP, dipegang admin, batas balasan) dan tidak ada
 *     Flow / Auto Reply / AI Bot yang menjawab -> claim() mengantrekan balasan dengan jeda wajar.
 *  2. respond() (job) mengecek ulang: masih belum dibalas, tidak ada pesan baru yang lebih akhir, lalu
 *     tandai dibaca, minta jawaban ke BizbosBrain, dan kirim lewat BotRouter::nudge() (pengaman lama dicek lagi).
 *  3. Diserahkan ke admin -> satu pesan sopan, bot dijeda di chat itu, pertanyaan masuk "Belum terjawab".
 * Nomor customer: claim() langsung null, jadi jalur bot customer tidak berubah.
 */
class WhatsAppAgent
{
    /** Jeda (jam) yang memisahkan sesi obrolan di chat biasa. */
    private const SESSION_GAP_HOURS = 6;

    private const HISTORY = 14;

    private const HANDOFF_MINUTES = 180;

    /** Setelah admin membalas sendiri, agent diam selama ini di chat itu (bot biasa hanya 5 menit). */
    private const HUMAN_HOLD_HOURS = 3;

    /** Pesan yang baru diproses lebih dari sekian menit setelah masuk tidak dibalas otomatis lagi. */
    private const STALE_MINUTES = 60;

    public const HANDOFF_TEXT = 'Baik Kak, untuk yang ini saya sambungkan ke tim bizbos ya 🙏 Mohon ditunggu sebentar.';

    // Hanya keamanan & hukum yang langsung ke admin. Komplain, "batal les", "laporan/raport", "kursus hukum" dibaca AI (aturan 7 & 11).
    private const SENSITIVE = '/\b(refund|uang\s*kembali|penipu\w*|tipu|ditipu|(?:me|di)?lapor(?:kan|in)?|polisi|pengacara|somasi|hapus\s*akun|password|kata\s*sandi|otp|pin|rekening|ktp|nik)\b/iu';

    public function __construct(private readonly BizbosBrain $brain, private readonly WaGateway $wa, private readonly ProspectGreeter $prospects) {}

    /** Topik sensitif yang selalu diserahkan ke admin (juga dipakai penyapu chat terlewat). */
    public static function isSensitive(string $text): bool
    {
        return preg_match(self::SENSITIVE, $text) === 1;
    }

    /** Pesan yang jelas dikirim bot/auto reply milik lawan bicara, bukan diketik orangnya. */
    /** Sambutan otomatis yang mengundang menyampaikan maksud (bukan menu angka / formulir / di luar jam kerja). */
    public static function looksWelcome(string $text): bool
    {
        $lower = mb_strtolower($text);

        return ! self::promisesLaterReply($lower)
            && preg_match('/(terima\s*kasih|terimakasih|makasih)\s+(telah|sudah)\s+menghubungi|ada\s+yang\s+(bisa|dapat)\s+(kami\s+)?(bantu|dibantu)|apa\s+yang\s+(bisa|dapat)\s+kami\s+bantu/u', $lower) === 1
            && preg_match('/(ketik|balas|pilih)\s+(angka|nomor|menu)|di\s*luar\s+jam|mengisi|isi\s+data|format/u', $lower) !== 1
            && preg_match_all('/(^|\n)\s*\d{1,2}[.)]\s+\S/u', $text) < 3
            && preg_match_all('/(^|\n)[^\n:]{2,40}:\s*(?=\n|$)/u', $text) < 3;
    }

        /** Balasan penutup pendek: "ok", "oke kak", "siap", "baik", "makasih", "terima kasih", "sama-sama", emoji jempol/terima kasih
     * (boleh beberapa sekaligus: "baik, sama-sama kak 🙏"). */
    public static function isClosingAck(string $text): bool
    {
        $text = mb_strtolower(trim($text));

        return $text !== '' && mb_strlen($text) <= 40
            && preg_match('/^(?:(?:ok(?:e|ey|ay)?|sip+|siap|baik|noted|makasih|terima\s*kasih|trima\s*kasih|thanks?|thx|sama\s*-?\s*sama|sama2)'
                .'(?:\s+(?:kak|ka|kk|pak|bu|bapak|ibu|ya|yaa|juga|banyak|kembali))*[\s!.,~]*)*[\p{So}\p{Sk}\x{FE0F}\x{200D}\s]*$/u', $text) === 1
            && preg_match('/ok|sip|siap|baik|noted|kasih|thank|thx|sama|\p{So}/u', $text) === 1;
    }

        public static function looksAutomated(string $text): bool
    {
        $text = mb_strtolower($text);

        return preg_match('/pesan\s*otomatis|balasan\s*otomatis|auto[\s-]*reply|automatic\s*reply|this\s+is\s+an\s+automated|'
            .'(terima\s*kasih|terimakasih|makasih)\s+(telah|sudah|atas)\s+(menghubungi|ketertarikan|pesan)|'
            .'(ketik|balas|pilih)\s+(angka|nomor|menu|salah\s*satu|info)|di\s*luar\s+jam\s+(kerja|operasional|layanan)|'
            .'(mohon|silakan|silahkan)\s+(terlebih\s+dahulu\s+)?(untuk\s+)?(mengisi|isi)|tidak\s+merubah\s+format/u', $text) === 1
            || self::promisesLaterReply($text)
            || preg_match_all('/(^|\n)\s*\d{1,2}[.)]\s+\S/u', $text) >= 3 // daftar menu bernomor 1. 2. 3.
            || preg_match_all('/(^|\n)[^\n:]{2,40}:\s*(?=\n|$)/u', $text) >= 3; // formulir kosong "Nama :", "Kelas :", ...
    }

    /**
     * Janji dibalas nanti ala pesan otomatis: "tim kami akan segera menanggapi", "chat kamu akan segera kami respon",
     * "dibalas di jam operasional". Sambutan seperti ini bukan undangan bicara: agent menunggu orangnya membalas sendiri.
     */
    public static function promisesLaterReply(string $text): bool
    {
        $text = mb_strtolower($text);

        return preg_match('/\b(akan|segera)\s+(segera\s+)?(kami\s+|kita\s+)?(segera\s+)?(balas|membalas|dibalas|respon|merespon|direspon|tanggapi|menanggapi|ditanggapi)\b|'
            .'\bwill\s+(get\s+back|reply|respond)\b/u', $text) === 1
            // "dibalas/direspon di jam operasional": hanya bersama kata membalas, supaya "kami buka jam kerja 09.00" dari orangnya tetap dijawab.
            || (preg_match('/\bjam\s+(operasional|kerja|layanan)\b/u', $text) === 1 && preg_match('/\b(di|me)?(balas|respon|tanggapi|hubungi)\w*/u', $text) === 1);
    }

    private static function repliedKey(string $chatId): string
    {
        return 'agent-wa-replied:'.$chatId;
    }

    /** Lama agent diam di satu chat setelah admin membalas sendiri. */
    public static function humanHoldHours(): int
    {
        return self::HUMAN_HOLD_HOURS;
    }

    /** Dipanggil BotRouter. null = bukan urusan agent (nomor customer / agent mati). */
    public function claim(WaChat $chat, WaMessage $message): ?BotReply
    {
        // Cek pertama: nomor customer langsung keluar (hasil disimpan di cache, tanpa membaca pengaturan agent).
        if (! $this->isOfficialBranch((string) $chat->branch_id) || ! ($setting = SocialInboxSetting::current())->wa_enabled) {
            return null;
        }

        // Nomor pemilik bizbos (penerima kabar OwnerAlert): agent tidak ikut membalas obrolan dengan pemiliknya sendiri.
        if (filled($setting->notify_wa) && $chat->phone === $setting->notify_wa) {
            return null;
        }

        // Admin baru saja membalas sendiri dari HP / Inbox: agent menyingkir lebih lama dari bot biasa.
        if ($chat->human_replied_at?->gt(now()->subHours(self::HUMAN_HOLD_HOURS))) {
            return null;
        }

        // Topik sensitif (komplain, refund, data pribadi) langsung ke admin, tanpa AI. Bukan soal pengetahuan yang kurang,
        // jadi tidak dicatat di "Belum terjawab".
        if (preg_match(self::SENSITIVE, (string) $message->body) === 1) {
            return new BotReply(self::HANDOFF_TEXT, true, self::HANDOFF_MINUTES);
        }

        // Satu pesan diantrekan sekali saja (job pesan masuk bisa diulang oleh antrean).
        if (! Cache::add('agent-wa-msg:'.$message->getKey(), true, now()->addDay())) {
            return new BotReply('');
        }

        // Jeda seperti orang membaca lalu mengetik. Pesan beruntun: hanya pesan terakhir yang dijawab (dicek di job).
        AgentWhatsAppReply::dispatch($chat->getKey(), $message->getKey())->delay(now()->addSeconds(random_int(5, 15)));

        return new BotReply(''); // teks kosong = BotRouter tidak mengirim apa-apa sekarang
    }

    /** Dijalankan job AgentWhatsAppReply. Diam lebih aman daripada salah kirim: error = tidak membalas. */
    public function respond(string $chatId, string $messageId, BotRouter $router): void
    {
        $lock = Cache::lock('agent-wa-chat:'.$chatId, 120);

        if (! $lock->get()) {
            return;
        }

        try {
            $chat = WaChat::find($chatId);
            $message = $chat ? WaMessage::where('chat_id', $chat->getKey())->find($messageId) : null;
            $setting = SocialInboxSetting::current();

            if (! $chat || ! $message || ! $this->isOfficialBranch((string) $chat->branch_id) || ! $setting->wa_enabled
                || $chat->human_replied_at?->gt(now()->subHours(self::HUMAN_HOLD_HOURS))) {
                return;
            }

            // Sudah ada pesan lain setelah pesan ini (balasan siapa pun, atau pesan baru dari orangnya): job lain yang menangani.
            // Lokasi, foto, stiker & voice note dari orangnya tidak diproses bot (tidak punya job), jadi tidak dihitung:
            // kalau dihitung, pesan teks sebelumnya ikut tidak terjawab.
            // Tertahan lebih dari STALE_MINUTES (mis. antrean sempat berhenti): balasan otomatis yang telat terasa tidak nyambung.
            // Dicatat di "Belum terjawab" supaya admin yang memutuskan.
            if ($message->sent_at?->lt(now()->subMinutes(self::STALE_MINUTES))) {
                $this->remember($chat, (string) $message->body);

                return;
            }

            // Pesan di detik yang sama diurutkan dengan id (UUID v7 berurutan waktu), supaya pesan beruntun dijawab sekali saja.
            $newer = WaMessage::where('chat_id', $chat->getKey())
                ->where(fn ($query) => $query->where('sent_at', '>', $message->sent_at)
                    ->orWhere(fn ($same) => $same->where('sent_at', $message->sent_at)->where('id', '>', $message->getKey())))
                ->where(fn ($query) => $query->where('from_me', true)->orWhereIn('type', ['text', 'contact']))
                ->exists();

            // Balasan agent yang baru terkirim belum tentu sudah tercatat di chat: pesan yang masuk sebelum balasan itu sudah terjawab.
            $repliedAt = Cache::get(self::repliedKey($chat->getKey()));

            if ($newer || ($repliedAt && $message->sent_at && $message->sent_at->timestamp <= $repliedAt)) {
                return;
            }

            // Balasan otomatis/menu dari bot milik lawan bicara (mis. "pesan otomatis", "pilih 1/2/3"): jangan dijawab
            // dan jangan diserahkan ke admin. Agent menunggu orangnya membalas sendiri (hemat & tidak canggung).
            // Kecuali sambutan otomatis ("terima kasih telah menghubungi…, ada yang bisa kami bantu?") untuk prospek yang kita sapa:
            // itu undangan menyampaikan maksud, jadi agent langsung memperkenalkan diri seperti orang biasa.
            $prospect = $this->prospects->prospectForChat($chat);
            $automated = self::looksAutomated((string) $message->body);
            $welcome = $automated && $prospect && self::looksWelcome((string) $message->body);

            if ($automated && ! $welcome) {
                return;
            }

            // "ok", "makasih", 👍 sesudah balasan kita yang tidak bertanya: obrolan memang selesai, tidak perlu memanggil AI (hemat token).
            if (self::isClosingAck((string) $message->body)) {
                $ours = WaMessage::where('chat_id', $chat->getKey())->where('from_me', true)->where('sent_at', '<', $message->sent_at)
                    ->latest('sent_at')->value('body');

                if ($ours !== null && ! str_contains((string) $ours, '?')) {
                    return;
                }
            }

            if (! $this->withinHourlyCap($setting)) {
                $this->handoff($chat, $router, (string) $message->body);

                return;
            }

            try {
                $this->wa->markRead((string) $chat->branch_id, (string) $chat->getKey());
            } catch (Throwable) {
                // tanda dibaca hanya pelengkap
            }

            // Prospek yang disapa agent: obrolan diarahkan sampai mau mencoba bizbos (lihat BizbosBrain::prospectRules).
            $context = ['channel' => 'WhatsApp', 'kind' => 'dm'] + ($prospect ? ['prospect' => [
                'name' => $prospect->name, 'category' => $prospect->category, 'city' => $prospect->city, 'segment' => $prospect->segment,
                'known' => (bool) $prospect->wa_priority,
                'welcome' => $welcome,
                'owner' => $prospect->owner_name,
                'referral' => $prospect->source === 'referral',
                'source' => match ($prospect->source) {
                    'referral' => 'diberikan oleh admin/staf '.$prospect->name.' sebagai pengelola yang bisa dihubungi',
                    'import' => 'daftar kontak yang dikumpulkan tim bizbos',
                    'agent', 'open' => 'Google Maps (info usaha yang tercantum publik)',
                    default => null,
                },
            ]] : []);

            $result = $this->brain->answer($this->history($chat, $message, (bool) $prospect), $context, 1500);

            if ($prospect) {
                $this->updateProspect($prospect, $chat, $result, (string) $message->body);
            }

            if ($result['silent']) {
                return; // obrolan sudah ditutup lawan bicara ("makasih", "ok", 👍): tidak dibalas
            }

            // AI tidak menulis apa pun (tanpa penanda [ADMIN]): diam dan catat untuk admin. Kalimat "saya sambungkan ke tim bizbos"
            // hanya untuk yang memang diserahkan ke admin (komplain, refund, di luar kemampuan agent).
            if ($result['empty'] ?? false) {
                $this->remember($chat, (string) $message->body);

                return;
            }

            if ($result['handoff'] || $result['text'] === null) {
                $this->handoff($chat, $router, (string) $message->body, $result['text']);

                return;
            }

            // Info yang belum ada di basis pengetahuan: obrolan tetap jalan, pertanyaannya dicatat di Belum terjawab untuk admin.
            if (filled($result['confirm'])) {
                $this->remember($chat, (string) $message->body);
            }

            if ($router->nudge($chat->refresh(), $result['text'])) {
                Cache::put(self::repliedKey($chat->getKey()), now()->timestamp, now()->addMinutes(10));
                // Driver cache database tidak membuat kunci saat increment, jadi dibuat dulu.
                Cache::add($this->hourKey(), 0, now()->addHours(2));
                Cache::increment($this->hourKey());
            }
        } catch (Throwable $e) {
            report($e);
        } finally {
            $lock->release();
        }
    }

    /** Status prospek mengikuti obrolan: membalas -> tertarik, atau menolak (tidak disapa lagi). */
    private function updateProspect(\App\Models\Prospect $prospect, WaChat $chat, array $result, string $theirs): void
    {
        $wasInterested = $prospect->wa_status === 'interested';
        $changes = ['wa_chat_id' => $chat->getKey(), 'wa_replied_at' => $prospect->wa_replied_at ?? now()];

        if ($result['declined']) {
            $changes += ['wa_status' => 'rejected', 'status' => 'rejected'];
        } elseif ($result['interested']) {
            $changes += ['wa_status' => 'interested', 'status' => 'interested'];
        } elseif (in_array($prospect->wa_status, ['greeted', 'followed'], true)) {
            $changes += ['wa_status' => 'replied'];
        }

        // Orang yang disebut sebagai penentu (mis. owner): dicatat di catatan, dan jadi nama pemilik kalau masih kosong.
        $referral = null;

        if ($result['contact']) {
            $number = $this->picNumber($chat, $prospect, $result['contact']);
            $changes['notes'] = mb_substr(trim(($prospect->notes ? $prospect->notes."\n" : '').'Penanggung jawab (dari chat '.now()->format('d/m').'): '
                .$result['contact'].($number ? '' : ' (nomor belum terbaca, cek kartu kontak di Inbox)')), 0, 2000);
            $changes += blank($prospect->owner_name) ? ['owner_name' => mb_substr($result['contact'], 0, 100), 'owner_source' => 'chat'] : [];
            $referral = $number;
        }

        // "Nanti saya pertimbangkan": ditindaklanjuti sekali oleh ProspectGreeter (default 3 hari kerja pukul 10.00, atau tanggal yang mereka sebut).
        // Obrolan yang berlanjut (bukan sekadar "ok") membatalkan jadwal itu, supaya tidak menyapa orang yang sudah menjawab.
        if ($result['consider'] ?? false) {
            $changes['wa_recheck_at'] = $this->recheckAt($result['recheck_on'] ?? null);
            $changes['wa_note'] = 'Sedang mempertimbangkan, ditindaklanjuti '.$changes['wa_recheck_at']->format('d/m H:i');
        } elseif ($prospect->wa_recheck_at && ! $result['silent']) {
            $changes['wa_recheck_at'] = null;
        }

        // Jawaban survei ("apa yang menjadi pertimbangannya"): catatan internal di prospek.
        if (filled($result['feedback'] ?? null)) {
            $changes['notes'] = mb_substr(trim((($changes['notes'] ?? $prospect->notes) ? ($changes['notes'] ?? $prospect->notes)."\n" : '')
                .'Masukan prospek ('.now()->format('d/m').'): '.$result['feedback']), 0, 2000);
        }

        $prospect->forceFill($changes)->save();

        // Pertama kali tertarik (mau coba, demo, meeting, ajak ketemu): pemilik langsung dikabari di WhatsApp, sekali per prospek.
        if (! $wasInterested && ($changes['wa_status'] ?? null) === 'interested') {
            try {
                app(OwnerAlert::class)->interested($prospect, $chat, $theirs, $result['text']);
            } catch (Throwable $e) {
                report($e); // kabar gagal tidak boleh menghalangi balasan ke prospek
            }
        }

        // Nomor pengelola yang diberikan: disapa agent dengan sapaan rujukan (diambil lebih dulu dari antrean biasa).
        if ($referral) {
            $this->prospects->queueReferral($prospect, (string) $result['contact'], $referral);
        }
    }

    /** Waktu tindak lanjut: tanggal yang mereka sebut (1-30 hari ke depan) atau 3 hari kerja lagi, selalu pukul 10.00. */
    private function recheckAt(?string $date): \Illuminate\Support\Carbon
    {
        try {
            $asked = $date ? \Illuminate\Support\Carbon::createFromFormat('Y-m-d', $date)->setTime(10, 0) : null;
        } catch (Throwable) {
            $asked = null;
        }

        return $asked && $asked->gt(now()) && $asked->lte(now()->addDays(30)) ? $asked : now()->addWeekdays(3)->setTime(10, 0);
    }

    /** Nomor HP pengelola: dari teks [PJ: ...] atau dari kartu kontak yang dikirim di chat ini (7 hari terakhir). */
    private function picNumber(WaChat $chat, \App\Models\Prospect $prospect, string $contact): ?string
    {
        if (preg_match('/(?<!\d)((?:\+?62[\s\-]?|0)8[\d\s\-]{7,16})/', $contact, $found) && ($number = Prospect::mobileNumber(preg_replace('/\D/', '', $found[1])))) {
            return $number !== $prospect->wa_number ? $number : null;
        }

        $cards = WaMessage::where('chat_id', $chat->getKey())->where('from_me', false)->where('type', 'contact')
            ->where('sent_at', '>=', now()->subDays(7))->latest('sent_at')->limit(3)->get();

        foreach ($cards as $card) {
            if (($number = self::contactNumber($card)) && $number !== $prospect->wa_number) {
                return $number;
            }
        }

        return null;
    }

    /** Nomor di branch milik superadmin (Bizbos Official). Disimpan sebentar supaya jalur customer tetap ringan. */
    public function isOfficialBranch(string $branchId): bool
    {
        return Cache::remember('agent-wa-official:'.$branchId, now()->addMinutes(10), function () use ($branchId) {
            $branch = UserBranch::with('user')->find($branchId);

            return (bool) $branch?->user?->isSuperadmin();
        });
    }

    /** Diserahkan ke admin: kirim balasan pendamping dari AI (minta maaf + data yang perlu dikirim) atau kalimat baku. */
    private function handoff(WaChat $chat, BotRouter $router, string $question, ?string $text = null): void
    {
        $this->remember($chat, $question);

        if ($router->nudge($chat, filled($text) ? $text : self::HANDOFF_TEXT)) {
            $chat->forceFill(['bot_paused_until' => now()->addMinutes(self::HANDOFF_MINUTES)])->save();
        }
    }

    /** Satu catatan "belum terjawab" terbuka per chat WhatsApp. */
    private function remember(WaChat $chat, string $question): void
    {
        $question = trim($question);

        if ($question === '') {
            return;
        }

        $open = AiUnanswered::where('wa_chat_id', $chat->getKey())->where('status', 'open')->first()
            ?? (new AiUnanswered())->forceFill(['wa_chat_id' => $chat->getKey(), 'status' => 'open']);

        $open->forceFill(['channel' => 'whatsapp', 'question' => mb_substr($question, 0, 2000)])->save();
    }

    private function withinHourlyCap(SocialInboxSetting $setting): bool
    {
        return (int) Cache::get($this->hourKey(), 0) < max(1, (int) $setting->ai_max_per_hour);
    }

    private function hourKey(): string
    {
        return 'agent-wa-sent:'.now()->format('YmdH');
    }

    /** Kartu kontak WhatsApp sebagai teks untuk AI: "[kartu kontak: Nama, 0812...]" (nomor diambil dari vCard bila ada). */
    private static function contactCard(WaMessage $item): string
    {
        $number = self::contactNumber($item);

        return '[kartu kontak: '.trim(implode(', ', array_filter([trim((string) $item->body), $number]))).']';
    }

    /**
     * Nomor HP di kartu kontak. Formatnya ditulis gateway WhatsApp, jadi dicari longgar di seluruh meta:
     * vCard (TEL...; waid=628...), atau nomor 08/628 biasa. null = tidak ditemukan.
     */
    public static function contactNumber(WaMessage $item): ?string
    {
        $raw = is_array($item->meta) ? json_encode($item->meta, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : (string) $item->getRawOriginal('meta');

        foreach (['/waid=(\d{9,15})/', '/TEL[^:"]*:\s*([+\d][\d\s\-]{6,})/i', '/(?<!\d)((?:\+?62|0)8\d{7,12})(?!\d)/'] as $pattern) {
            if (preg_match($pattern, $raw, $found) && ($number = Prospect::mobileNumber($found[1]))) {
                return $number;
            }
        }

        return null;
    }

    /** @return list<array{role: 'user'|'assistant', content: string}> berselang-seling, diawali & diakhiri pelanggan. */
    /**
     * $wholeThread: obrolan prospek dibaca utuh (balasannya bisa baru besok). Chat biasa hanya sesi terakhir: pesan
     * sebelum jeda > SESSION_GAP_HOURS dibuang, supaya topik lama yang tak berhubungan tidak ikut dijawab.
     */
    private function history(WaChat $chat, WaMessage $current, bool $wholeThread = false): array
    {
        // Kartu kontak ikut dibaca: sering berisi pengelola yang diberikan admin/staf ("Bang Zayed, ke no ini").
        $messages = WaMessage::where('chat_id', $chat->getKey())->whereIn('type', ['text', 'contact'])->whereNotNull('body')
            ->where('sent_at', '<=', $current->sent_at)->latest('sent_at')->limit(self::HISTORY)->get()->reverse();

        $turns = [];
        $opening = [];

        if (! $wholeThread) {
            $last = null;

            $messages = $messages->values()->reverse()->takeWhile(function (WaMessage $item) use (&$last) {
                $keep = $last === null || $item->sent_at->diffInHours($last, true) <= self::SESSION_GAP_HOURS;
                $last = $item->sent_at;

                return $keep;
            })->reverse();
        }

        foreach ($messages as $item) {
            $role = $item->from_me ? 'assistant' : 'user';
            // Pesan otomatis/menu mereka yang panjang cukup dibaca awalnya (hemat token); pesan biasa tetap utuh.
            $content = $item->type === 'contact' ? self::contactCard($item)
                : mb_substr(trim((string) $item->body), 0, ! $item->from_me && self::looksAutomated((string) $item->body) ? 300 : 1500);

            if ($content === '') {
                continue;
            }

            if ($turns !== [] && $turns[array_key_last($turns)]['role'] === $role) {
                $turns[array_key_last($turns)]['content'] .= "\n".$content;
            } elseif ($turns !== [] || $role === 'user') {
                $turns[] = ['role' => $role, 'content' => $content];
            } else {
                $opening[] = $content; // pesan kita sebelum orangnya membalas (mis. sapaan agent)
            }
        }

        // Percakapan untuk AI harus diawali pesan pengguna, jadi sapaan kita diselipkan sebagai keterangan supaya AI tahu
        // apa yang sudah ditanyakan (tidak bertanya ulang "betul ini dengan ...?").
        if ($opening !== [] && $turns !== []) {
            $turns[0]['content'] = '(Pesan yang sudah kamu kirim sebelumnya: "'.implode(' / ', $opening).'")'."\n".$turns[0]['content'];
        }

        while ($turns !== [] && $turns[array_key_last($turns)]['role'] !== 'user') {
            array_pop($turns);
        }

        return $turns ?: [['role' => 'user', 'content' => (string) $current->body]];
    }
}
