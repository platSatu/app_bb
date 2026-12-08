<?php

namespace App\Services\Agent;

use App\Models\Prospect;
use App\Models\ProspectAgentSetting;
use App\Models\SocialInboxSetting;
use App\Models\User;
use App\Models\UserBranch;
use App\Models\WaChat;
use App\Models\WaDevice;
use App\Models\WaMessage;
use App\Services\WhatsApp\WaGateway;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sapa Prospek lewat WhatsApp Bizbos Official (Tools › Inbox › Antrean Sapa), dijalankan tiap menit oleh agent:greet-prospects.
 *
 * Agent hanya menyapa prospek yang admin masukkan ke antrean. Sebelum menyapa, empat lapis cek supaya tidak dobel:
 *  1. status Prospek harus "Baru" dan tidak ditandai "Jangan disapa";
 *  2. nomor HP valid (telepon kantor = bukan WhatsApp) dan belum dipakai prospek lain yang sudah disapa;
 *  3. belum pernah ada chat dengan nomor itu di nomor Official, dan nomornya belum terdaftar sebagai user bizbos;
 *  4. tiap prospek hanya disapa sekali (+ satu sapaan ulang kalau diaktifkan).
 * Sapaan: jam & hari kerja, kuota harian, jeda acak yang menyesuaikan kuota (kuota dibagi rata di jam menyapa, minimal 5 menit). Balasan dilanjutkan WhatsAppAgent (BotRouter).
 */
class ProspectGreeter
{
    /** Balasan yang berarti tidak mau dihubungi lagi. */
    public const REJECT = '/\b(stop|berhenti|unsubscribe|tidak\s+(tertarik|perlu|minat|butuh|usah)|(gak|ga|nggak|enggak|engga)\s+(tertarik|minat|perlu|butuh|usah)|jangan\s+(hubungi|chat|kirim|wa)|salah\s+(sambung|nomor|orang)|bukan\s+(saya|kami))\b/iu';

    /** Jeda terpendek antar sapaan (menit), berapa pun kuotanya, supaya nomor Official tidak terlihat seperti broadcast. */
    private const GAP_FLOOR_MINUTES = 5;

    private const GAP_MIN_MINUTES = 12;

    private const GREET_TEXT_KEY = 'agent-greet-text:';

    private const GREET_CHAT_KEY = 'agent-greet-chat:';

    private const GREET_CHAT_OF_KEY = 'agent-greet-chat-of:';

    private const GAP_MAX_MINUTES = 18;

    private const RETRY_MINUTES = 15;

    private const CANDIDATE_TRIES = 10;

    /** Obrolan berhenti di tengah: sapa lanjutan sekali kalau pertanyaan terakhir agent tidak dijawab sekian hari. */
    private const RESUME_AFTER_DAYS = 2;

    public function __construct(private readonly BizbosBrain $brain, private readonly WaGateway $wa) {}

    /** Satu putaran (tiap menit). @return string ringkasan untuk log perintah */
    public function tick(): string
    {
        $setting = SocialInboxSetting::current();

        // Balasan & pendaftar baru tetap dicek walau sakelar mati, supaya status prospek selalu benar.
        $this->syncReplies();
        $this->detectCustomers();

        if (! $setting->greet_enabled) {
            return 'Sapa prospek nonaktif.';
        }

        // Prospek yang membalas harus ada yang menjawab: sapa hanya jalan kalau agent WhatsApp juga aktif.
        if (! $setting->wa_enabled) {
            return 'Agent WhatsApp belum aktif, sapaan ditunda.';
        }

        $device = $this->officialDevice();

        if (! $device) {
            return 'Nomor WhatsApp Official belum tersambung.';
        }

        if (! $this->inWindow($setting)) {
            return 'Di luar hari/jam menyapa.';
        }

        if ($setting->greet_next_at?->isFuture()) {
            return 'Menunggu jeda sampai '.$setting->greet_next_at->format('H:i').'.';
        }

        if ($this->sentToday() >= max(1, (int) $setting->greet_daily)) {
            return 'Kuota sapaan hari ini sudah habis.';
        }

        $lock = Cache::lock('agent-greet-prospects', 300);

        if (! $lock->get()) {
            return 'Putaran lain sedang berjalan.';
        }

        try {
            // "Nanti saya pertimbangkan": tindak lanjut sekali pada waktu yang dijadwalkan, memakai kuota harian yang sama.
            if ($due = $this->recheckCandidate()) {
                [$considering, $chat] = $due;

                if ($this->recheck($considering, $chat, $device)) {
                    $setting->forceFill(['greet_next_at' => now()->addSeconds($this->nextGapSeconds($setting))])->save();

                    return 'Tindak lanjut terkirim ke '.$considering->name.'.';
                }
            }

            // Obrolan yang berhenti di tengah (pertanyaan agent belum dijawab): satu sapa lanjutan, memakai kuota harian yang sama.
            if ((int) $setting->greet_followup_days > 0 && ($resume = $this->resumeCandidate())) {
                [$stalled, $chat, $last] = $resume;

                if ($this->resume($stalled, $chat, $last, $device)) {
                    $setting->forceFill(['greet_next_at' => now()->addSeconds($this->nextGapSeconds($setting))])->save();

                    return 'Sapa lanjutan terkirim ke '.$stalled->name.'.';
                }
            }

            for ($i = 0; $i < self::CANDIDATE_TRIES; $i++) {
                [$prospect, $followup] = $this->nextCandidate($setting);

                if (! $prospect) {
                    return 'Antrean kosong.';
                }

                $result = $this->attempt($prospect, $device, $followup);

                if ($result === 'sent') {
                    $setting->forceFill(['greet_next_at' => now()->addSeconds($this->nextGapSeconds($setting))])->save();

                    return ($followup ? 'Sapaan ulang' : 'Sapaan').' terkirim ke '.$prospect->name.'.';
                }

                if ($result === 'failed') {
                    $setting->forceFill(['greet_next_at' => now()->addMinutes(self::RETRY_MINUTES)])->save();

                    return 'Gagal kirim ke '.$prospect->name.', dicoba lagi nanti.';
                }
                // skipped / invalid: lanjut ke kandidat berikutnya tanpa mengirim apa-apa.
            }

            return 'Beberapa kandidat dilewati (sudah pernah chat / bukan WhatsApp).';
        } finally {
            $lock->release();
        }
    }

    /* ------------------------------------------------------------------ Antrean (aksi admin) */

    /** Masukkan ke antrean: hanya prospek Baru, belum pernah disapa, dan tidak "Jangan disapa". @return array{queued:int, skipped:int} */
    /** $priority: prospek prioritas -> disapa paling dulu, dengan sapaan perkenalan yang hangat (bukan "betul ini dengan ...?"). */
    public function queue(array $ids, bool $priority = false): array
    {
        $queued = Prospect::whereIn('id', $ids)->where('status', 'new')->where('wa_excluded', false)
            ->where(fn ($q) => $q->whereNull('wa_status')->orWhere(fn ($q) => $q->where('wa_status', 'queued')->when(! $priority, fn ($q) => $q->whereRaw('1 = 0'))))
            ->update(['wa_status' => 'queued', 'wa_queued_at' => now(), 'wa_priority' => $priority, 'wa_note' => null, 'updated_at' => now()]);

        return ['queued' => $queued, 'skipped' => count($ids) - $queued];
    }

    public function unqueue(array $ids): int
    {
        return Prospect::whereIn('id', $ids)->where('wa_status', 'queued')
            ->update(['wa_status' => null, 'wa_queued_at' => null, 'updated_at' => now()]);
    }

    /** "Jangan disapa": tidak pernah dimasukkan antrean lagi (antrean yang belum terkirim ikut dibatalkan). */
    public function exclude(array $ids, bool $excluded = true): int
    {
        $count = Prospect::whereIn('id', $ids)->update(['wa_excluded' => $excluded, 'updated_at' => now()]);

        if ($excluded) {
            Prospect::whereIn('id', $ids)->where('wa_status', 'queued')->update(['wa_status' => null, 'wa_queued_at' => null]);
        }

        return $count;
    }

    /** Tandai sudah disapa manual (dari HP sebelumnya): tidak akan disapa agent. */
    public function markManual(array $ids): int
    {
        return $this->markSkipped(Prospect::whereIn('id', $ids)->where(fn ($q) => $q->whereNull('wa_status')->orWhere('wa_status', 'queued'))->get(), 'Ditandai sudah disapa manual');
    }

    /** Tempel daftar nomor yang sudah pernah dihubungi. @return array{numbers:int, marked:int} */
    public function markNumbers(string $raw): array
    {
        $numbers = collect(preg_split('/[\s,;]+/', $raw))->map(fn ($n) => Prospect::mobileNumber($n) ?? (strlen(User::normalizePhone($n)) >= 10 ? User::normalizePhone($n) : null))
            ->filter()->unique()->take(5000)->flip();

        if ($numbers->isEmpty()) {
            return ['numbers' => 0, 'marked' => 0];
        }

        $matched = collect();

        Prospect::where(fn ($q) => $q->whereNull('wa_status')->orWhere('wa_status', 'queued'))
            ->where(fn ($q) => $q->whereNotNull('phone')->orWhereNotNull('whatsapp'))
            ->select(['id', 'phone', 'whatsapp', 'status', 'contacted_at'])
            ->chunkById(1000, function ($chunk) use ($numbers, $matched) {
                foreach ($chunk as $prospect) {
                    if ($numbers->has(User::normalizePhone($prospect->whatsapp)) || $numbers->has(User::normalizePhone($prospect->phone))) {
                        $matched->push($prospect);
                    }
                }
            });

        return ['numbers' => $numbers->count(), 'marked' => $this->markSkipped($matched, 'Nomor ada di daftar "sudah pernah dihubungi"')];
    }

    /** @return array{followups: Collection, queued: Collection, remaining: int} rencana hari ini untuk ditampilkan */
    /**
     * Prospek memberi nama & nomor pengelola lewat chat: nomor itu dimasukkan antrean sebagai prospek rujukan
     * (source "referral") dan disapa lebih dulu dengan sapaan rujukan ("kontak Bapak/Ibu kami dapat dari admin ...").
     * Tidak dibuat kalau nomornya sudah pernah jadi prospek, sudah terdaftar di bizbos, atau sudah pernah chat.
     */
    public function queueReferral(Prospect $from, string $contact, string $number): ?Prospect
    {
        if ($number === $from->wa_number || Prospect::where('wa_number', $number)->orWhere('external_id', 'ref:'.$number)->exists()
            || User::where('handphone', $number)->exists() || $this->existingChat($number)) {
            return null;
        }

        $name = trim((string) Str::of($contact)->before(',')->replaceMatches('/[\d+\-\s]{8,}/', '')->trim(" -:"));

        $referral = Prospect::create([
            'source' => 'referral', 'external_id' => 'ref:'.$number, 'name' => $from->name, 'category' => $from->category,
            'segment' => $from->segment, 'score' => $from->score, 'city' => $from->city, 'province' => $from->province,
            'whatsapp' => $number, 'owner_name' => $name !== '' ? mb_substr($name, 0, 100) : null, 'owner_source' => 'chat', 'status' => 'new',
            'notes' => mb_substr('Rujukan dari chat '.$from->name.' ('.now()->format('d/m').'): '.$contact, 0, 2000),
        ]);
        $referral->forceFill(['wa_number' => $number, 'wa_status' => 'queued', 'wa_queued_at' => now(), 'wa_priority' => false])->save();

        return $referral;
    }

    public function plan(SocialInboxSetting $setting): array
    {
        $remaining = max(0, (int) $setting->greet_daily - $this->sentToday());

        return [
            'followups' => $this->followupQuery($setting)->limit($remaining)->get(),
            'queued' => ProspectAgentSetting::onlyCourses(Prospect::where('wa_status', 'queued'))->orderByDesc('wa_priority')->orderByDesc('score')->orderBy('wa_queued_at')->limit(max($remaining, 30))->get(),
            'remaining' => $remaining,
        ];
    }

    public function sentToday(): int
    {
        $today = now()->startOfDay();

        return Prospect::where('wa_greeted_at', '>=', $today)->count() + Prospect::where('wa_followed_at', '>=', $today)->count();
    }

    /** Device Official: nomor tersambung di branch milik superadmin. */
    public function officialDevice(): ?WaDevice
    {
        return WaDevice::whereIn('branch_id', $this->officialBranchIds())->where('status', 'connected')->orderBy('created_at')->first();
    }

    /* ------------------------------------------------------------------ Sapaan */

    /** @return array{0: ?Prospect, 1: bool} [prospek, sapaan ulang?] */
    private function nextCandidate(SocialInboxSetting $setting): array
    {
        // Kenalan (prioritas) disapa paling dulu, sebelum sapaan ulang & antrean biasa.
        // Hanya tempat kursus yang disapa; prospek segmen Mitra tetap di antrean tapi dilewati.
        $queued = fn () => ProspectAgentSetting::onlyCourses(Prospect::where('wa_status', 'queued'));

        if ($known = $queued()->where('wa_priority', true)->orderBy('wa_queued_at')->first()) {
            return [$known, false];
        }

        // Rujukan (nomor pengelola yang diberikan admin/staf): orang yang berhak memutuskan, disapa sebelum antrean biasa.
        if ($referral = $queued()->where('source', 'referral')->orderBy('wa_queued_at')->first()) {
            return [$referral, false];
        }

        if ($followup = $this->followupQuery($setting)->first()) {
            return [$followup, true];
        }

        return [$queued()->orderByDesc('score')->orderBy('wa_queued_at')->first(), false];
    }

    private function followupQuery(SocialInboxSetting $setting)
    {
        $days = (int) $setting->greet_followup_days;

        return ProspectAgentSetting::onlyCourses(Prospect::query())->where('wa_status', 'greeted')->whereNull('wa_followed_at')->whereNull('wa_replied_at')->where('wa_excluded', false)
            ->when($days > 0, fn ($q) => $q->where('wa_greeted_at', '<=', now()->subDays($days)), fn ($q) => $q->whereRaw('1 = 0'))
            ->orderBy('wa_greeted_at');
    }

    /** @return 'sent'|'skipped'|'invalid'|'failed' */
    private function attempt(Prospect $prospect, WaDevice $device, bool $followup): string
    {
        $number = $prospect->wa_number ?: Prospect::mobileNumber($prospect->whatsapp, $prospect->phone);

        if ($followup && $this->adminContinued($prospect)) {
            // Admin sudah melanjutkan chat sendiri: sapaan ulang dibatalkan (tanggal lama supaya tidak ikut kuota hari ini).
            $prospect->forceFill(['wa_followed_at' => $prospect->wa_greeted_at, 'wa_note' => 'Sapaan ulang dibatalkan: admin sudah melanjutkan chat'])->save();

            return 'skipped';
        }

        if (! $followup) {
            if ($prospect->status !== 'new' || $prospect->wa_excluded) {
                $this->markSkipped(collect([$prospect]), 'Status prospek bukan "Baru" saat akan disapa');

                return 'skipped';
            }

            if (! $number) {
                $prospect->forceFill(['wa_status' => 'invalid', 'wa_note' => 'Tidak ada nomor HP (telepon kantor / kosong)'])->save();

                return 'invalid';
            }

            if (Prospect::where('wa_number', $number)->whereKeyNot($prospect->getKey())->whereNotNull('wa_status')->where('wa_status', '!=', 'queued')->exists()) {
                $this->markSkipped(collect([$prospect]), 'Nomor sama dengan prospek lain yang sudah disapa', $number);

                return 'skipped';
            }

            if (User::where('handphone', $number)->exists()) {
                $prospect->forceFill(['wa_status' => 'customer', 'wa_number' => $number, 'status' => 'customer', 'wa_note' => 'Nomor sudah terdaftar di bizbos'])->save();

                return 'skipped';
            }

            if ($chat = $this->existingChat($number)) {
                $this->markSkipped(collect([$prospect]), 'Sudah pernah chat di nomor Official', $number, $chat->getKey());

                return 'skipped';
            }
        }

        $text = $this->compose($prospect, $followup);
        $result = $this->wa->sendText((string) $device->branch_id, [
            'device_id' => $device->getKey(),
            'to' => $number,
            'text' => $text,
            'client_ref' => 'agent-greet:'.Str::uuid(),
        ]);

        if (! ($result['success'] ?? false)) {
            $message = mb_strtolower((string) ($result['message'] ?? ''));
            Log::warning('[SAPA PROSPEK] Gagal kirim', ['prospect' => $prospect->getKey(), 'status' => $result['status'] ?? null, 'message' => $result['message'] ?? null]);

            if (str_contains($message, 'not on whatsapp') || str_contains($message, 'tidak terdaftar') || str_contains($message, 'not registered') || str_contains($message, 'tidak memiliki whatsapp')) {
                $prospect->forceFill(['wa_status' => 'invalid', 'wa_number' => $number, 'wa_note' => 'Nomor tidak terdaftar di WhatsApp'])->save();

                return 'invalid';
            }

            return 'failed';
        }

        // Teks sapaan disimpan supaya percakapannya bisa ditemukan lagi: WhatsApp kadang menaruh pesan ke nomor baru
        // di chat berkode (@lid, mis. "180964420485179"), sedangkan balasannya masuk ke chat bernomor (+62...).
        Cache::put(self::GREET_TEXT_KEY.$prospect->getKey(), ['text' => $text, 'at' => now()->toIso8601String()], now()->addDays(45));
        Cache::forget(self::GREET_CHAT_KEY.$prospect->getKey());
        Cache::forget(self::GREET_CHAT_KEY.'miss:'.$prospect->getKey());

        $prospect->forceFill($followup
            ? ['wa_status' => 'followed', 'wa_followed_at' => now()]
            : ['wa_status' => 'greeted', 'wa_greeted_at' => now(), 'wa_number' => $number, 'wa_note' => null, 'status' => 'contacted', 'contacted_at' => $prospect->contacted_at ?? now()]
        )->save();

        return 'sent';
    }

    /**
     * Prospek yang sudah membalas lalu diam: pesan terakhir di chat adalah pertanyaan agent, 2-7 hari lalu, chat tidak sedang
     * dipegang admin. Hanya sekali per prospek (wa_followed_at), jadi tidak pernah dikejar berulang.
     *
     * @return array{0: Prospect, 1: WaChat, 2: WaMessage}|null
     */
    private function resumeCandidate(): ?array
    {
        $prospects = ProspectAgentSetting::onlyCourses(Prospect::query())->whereIn('wa_status', ['replied', 'interested'])
            ->whereNull('wa_followed_at')->whereNull('wa_recheck_at')->where('wa_excluded', false)->whereNotNull('wa_chat_id')
            ->whereBetween('wa_replied_at', [now()->subDays(14), now()->subDays(self::RESUME_AFTER_DAYS)])
            ->orderBy('wa_replied_at')->limit(20)->get();

        foreach ($prospects as $prospect) {
            $chat = WaChat::find($prospect->wa_chat_id);

            if (! $chat || $chat->assigned_user_id || $chat->bot_paused_until?->isFuture()
                || $chat->human_replied_at?->gt(now()->subDays(self::RESUME_AFTER_DAYS + 1))) {
                continue;
            }

            $last = WaMessage::where('chat_id', $chat->getKey())->orderByDesc('sent_at')->orderByDesc('created_at')->first();

            if ($last && $last->from_me && $last->type === 'text' && str_contains((string) $last->body, '?')
                && $last->sent_at?->between(now()->subDays(7), now()->subDays(self::RESUME_AFTER_DAYS))) {
                return [$prospect, $chat, $last];
            }
        }

        return null;
    }

    /**
     * Prospek yang sedang mempertimbangkan dan jadwal tindak lanjutnya sudah tiba. Chat yang sedang dipegang admin atau sudah berlanjut
     * (pesan terakhir dari mereka) tidak disapa; jadwalnya dihapus supaya tidak dicek terus.
     *
     * @return array{0: Prospect, 1: WaChat}|null
     */
    private function recheckCandidate(): ?array
    {
        $prospects = Prospect::whereNotNull('wa_recheck_at')->where('wa_recheck_at', '<=', now())->where('wa_excluded', false)
            ->whereIn('wa_status', ['replied', 'interested', 'greeted', 'followed'])->orderBy('wa_recheck_at')->limit(10)->get();

        foreach ($prospects as $prospect) {
            $chat = $prospect->wa_chat_id ? WaChat::find($prospect->wa_chat_id) : null;
            $last = $chat ? WaMessage::where('chat_id', $chat->getKey())->orderByDesc('sent_at')->orderByDesc('created_at')->first() : null;
            $skip = match (true) {
                ! $chat => 'chat tidak ditemukan',
                $chat->assigned_user_id || $chat->bot_paused_until?->isFuture() || $chat->human_replied_at?->gt(now()->subDays(3)) => 'chat dipegang admin',
                ! $last || ! $last->from_me => 'obrolan sudah berlanjut',
                default => null,
            };

            if ($skip === null) {
                return [$prospect, $chat];
            }

            $prospect->forceFill(['wa_recheck_at' => null, 'wa_note' => 'Tindak lanjut dilewati: '.$skip])->save();
        }

        return null;
    }

    private function recheck(Prospect $prospect, WaChat $chat, WaDevice $device): bool
    {
        $number = $prospect->wa_number ?: Prospect::mobileNumber($chat->phone);
        $result = $number ? $this->wa->sendText((string) $device->branch_id, [
            'device_id' => $device->getKey(), 'to' => $number, 'text' => $this->composeRecheck($prospect), 'client_ref' => 'agent-recheck:'.Str::uuid(),
        ]) : ['success' => false, 'message' => 'nomor tidak ada'];

        if (! ($result['success'] ?? false)) {
            Log::warning('[TINDAK LANJUT] Gagal kirim', ['prospect' => $prospect->getKey(), 'message' => $result['message'] ?? null]);
            $prospect->forceFill(['wa_recheck_at' => null, 'wa_note' => 'Tindak lanjut gagal terkirim'])->save();

            return false;
        }

        $prospect->forceFill(['wa_recheck_at' => null, 'wa_followed_at' => now(), 'wa_note' => 'Ditindaklanjuti (sedang mempertimbangkan)'])->save();

        return true;
    }

    /** Tindak lanjut "sudah sempat dipertimbangkan?": sopan, sedikit formal, hangat; tanpa mengulang penawaran. */
    private function composeRecheck(Prospect $prospect): string
    {
        $greeting = $this->timeGreeting();

        try {
            $text = trim($this->brain->client(SocialInboxSetting::current())->complete(
                'Tulis SATU pesan WhatsApp tindak lanjut (maks 2 kalimat) dalam bahasa Indonesia yang sopan, sedikit formal, dan hangat. Beberapa hari lalu '
                .'orang ini bilang akan mempertimbangkan bizbos. Mulai dengan salam waktu, sapa nama_pengelola kalau ada (pakai Pak/Bu hanya kalau jelas dari '
                .'namanya, kalau ragu pakai Kak; tanpa nama cukup Kak), mohon maaf mengganggu kembali, sebut menindaklanjuti percakapan beberapa hari lalu '
                .'mengenai bizbos, lalu tanyakan apakah sudah sempat mempertimbangkannya. Tanpa link, tanpa harga, tanpa tanda kutip, jangan ulangi penawaran. '
                .'Balas hanya isi pesannya.',
                json_encode(['salam_waktu' => $greeting, 'nama_pengelola' => $prospect->owner_name, 'nama_usaha' => $prospect->name], JSON_UNESCAPED_UNICODE),
                120,
            ));
            $text = trim($text, " \t\n\r\0\x0B\"“”'");

            if ($text !== '' && mb_strlen($text) <= 300 && ! preg_match('#https?://|www\.|rp\s?\d#iu', $text)) {
                return $text;
            }
        } catch (Throwable $e) {
            report($e);
        }

        return "{$greeting} ".$this->callName($prospect->owner_name).', mohon maaf mengganggu kembali 🙏 Menindaklanjuti percakapan kita beberapa hari lalu '
            .'mengenai bizbos, apakah sudah sempat dipertimbangkan?';
    }

    private function resume(Prospect $prospect, WaChat $chat, WaMessage $last, WaDevice $device): bool
    {
        $number = $prospect->wa_number ?: Prospect::mobileNumber($chat->phone);

        if (! $number) {
            $prospect->forceFill(['wa_followed_at' => $prospect->wa_replied_at, 'wa_note' => 'Sapa lanjutan dilewati: nomor tidak ada'])->save();

            return false;
        }

        $text = $this->composeResume((string) $last->body);
        $result = $this->wa->sendText((string) $device->branch_id, [
            'device_id' => $device->getKey(), 'to' => $number, 'text' => $text, 'client_ref' => 'agent-resume:'.Str::uuid(),
        ]);

        if (! ($result['success'] ?? false)) {
            Log::warning('[SAPA LANJUTAN] Gagal kirim', ['prospect' => $prospect->getKey(), 'message' => $result['message'] ?? null]);
            // Tanggal lama: tidak dicoba lagi & tidak memakan kuota hari ini.
            $prospect->forceFill(['wa_followed_at' => $prospect->wa_replied_at, 'wa_note' => 'Sapa lanjutan gagal terkirim'])->save();

            return false;
        }

        $prospect->forceFill(['wa_followed_at' => now(), 'wa_note' => 'Disapa lanjutan (obrolan berhenti di tengah)'])->save();

        return true;
    }

    /** Sapa lanjutan: sopan, sedikit formal, hangat; melanjutkan pertanyaan terakhir tanpa mengulang penawaran. */
    private function composeResume(string $lastQuestion): string
    {
        $greeting = $this->timeGreeting();

        try {
            $text = trim($this->brain->client(SocialInboxSetting::current())->complete(
                'Tulis SATU pesan WhatsApp sapa lanjutan (maks 2 kalimat pendek) dalam bahasa Indonesia yang sopan, sedikit formal, dan hangat. '
                .'Obrolan sebelumnya berhenti karena pertanyaanmu belum dijawab. Mulai dengan salam waktu, tanyakan ringan apakah sudah ada kabar '
                .'tentang pertanyaanmu itu (sebut intinya singkat, jangan salin utuh), dan beri ruang kalau belum sempat. Jangan ulangi perkenalan '
                .'atau penawaran panjang. Tanpa link, tanpa harga, tanpa tanda kutip. Balas hanya isi pesannya.',
                json_encode(['salam_waktu' => $greeting, 'pertanyaan_terakhir' => mb_substr($lastQuestion, 0, 500)], JSON_UNESCAPED_UNICODE),
                120,
            ));
            $text = trim($text, " \t\n\r\0\x0B\"“”'");

            if ($text !== '' && mb_strlen($text) <= 300 && ! preg_match('#https?://|www\.|rp\s?\d#iu', $text)) {
                return $text;
            }
        } catch (Throwable $e) {
            report($e);
        }

        return "{$greeting} Kak, mohon maaf mengganggu kembali 🙏 Apakah sudah ada kabar terkait pertanyaan saya sebelumnya? Kalau belum sempat, tidak apa-apa, Kak.";
    }

    /** Sapaan pendek tanpa link & tanpa promosi. AI menulis supaya tidak pernah sama persis; gagal = template cadangan. */
    private function compose(Prospect $prospect, bool $followup): string
    {
        $setting = SocialInboxSetting::current();
        $greeting = $this->timeGreeting();
        $name = trim((string) $prospect->name);

        try {
            $text = trim($this->brain->client($setting)->complete(
                'Tulis SATU pesan WhatsApp pembuka yang sangat singkat (maks 2 kalimat pendek) dalam bahasa Indonesia santai yang ramah, '
                .'seperti orang yang menyapa duluan, bukan bahasa resmi. Tanpa link, tanpa harga, tanpa emoji berlebihan, tanpa tanda kutip. '
                .match (true) {
                    // Prioritas = disapa duluan, BUKAN berarti pernah bertemu: jangan mengaku pernah berkunjung.
                    (bool) $prospect->wa_priority => 'Orang ini prospek PRIORITAS (belum pernah bertemu langsung). Mulai dengan salam waktu, sapa nama_pengelola '
                        .'kalau ada (pakai Pak/Bu hanya kalau jelas dari namanya, kalau ragu pakai Kak; tanpa nama cukup Kak), lalu perkenalkan diri dengan pola '
                        .'"perkenalkan saya dari aplikasi bizbos, solusi untuk mengelola tempat kursus", lalu selesai tanpa pertanyaan (tunggu mereka membalas). '
                        .'Bahasa sopan, sedikit formal, hangat; satu kalimat. Jangan bilang pernah berkunjung atau sudah kenal, '
                        .'jangan tanya apakah benar dengan usaha ini.',
                    $prospect->source === 'referral' => 'Orang ini PENGELOLA yang kontaknya diberikan oleh admin/staf tempat kursusnya. Mulai dengan salam waktu, '
                        .'sapa namanya kalau ada, sebut dari tim bizbos dan bahwa kontaknya didapat dari admin nama_usaha, lalu satu kalimat maksud '
                        .'(aplikasi untuk membantu mengelola jadwal, absensi, dan tagihan SPP; ada free trial 30 hari) dan tanyakan apakah berkenan '
                        .'dijelaskan singkat. Bahasa sopan dan sedikit formal, tetap hangat; maks 3 kalimat pendek.',
                    $followup => 'Ini sapaan ulang karena pesan sebelumnya belum dibalas. Jangan ulangi pertanyaan "betul ini dengan ...". Sebut singkat dari '
                        .'bizbos (aplikasi jadwal, absensi & tagihan untuk tempat les), sebut ada '.BizbosBrain::OFFER.', lalu tanya ringan boleh diceritakan singkat atau tidak.',
                    // Sebut "dari tim bizbos" sejak awal supaya tidak dikira orang tua murid yang mau bertanya soal les.
                    default => 'Mulai dengan salam waktu yang diberikan, sebut singkat "saya dari tim bizbos", lalu tanyakan apakah benar ini dengan nama usaha '
                        .'tersebut. Jangan jelaskan produk dulu, jangan bilang mau bertanya.',
                }
                .' Balas hanya isi pesannya.',
                json_encode(['salam_waktu' => $greeting, 'nama_usaha' => $name, 'kategori' => $prospect->category, 'kota' => $prospect->city]
                    + ($prospect->source === 'referral' || $prospect->wa_priority ? ['nama_pengelola' => $prospect->owner_name] : []), JSON_UNESCAPED_UNICODE),
                120,
            ));
            $text = trim($text, " \t\n\r\0\x0B\"“”'");

            if ($text !== '' && mb_strlen($text) <= 300 && ! preg_match('#https?://|www\.|\.(id|com)\b|rp\s?\d#iu', $text)) {
                return $text;
            }
        } catch (Throwable $e) {
            report($e);
        }

        $templates = match (true) {
            (bool) $prospect->wa_priority => ["{$greeting} ".$this->callName($prospect->owner_name).', perkenalkan saya dari aplikasi bizbos, '
                .'solusi untuk mengelola tempat kursus 🙏'],
            $prospect->source === 'referral' => ["{$greeting}".($prospect->owner_name ? " {$prospect->owner_name}" : ' Kak').", saya dari tim bizbos 🙏 "
                ."Kontak Bapak/Ibu kami dapat dari admin {$name}. Kami ingin menawarkan aplikasi untuk membantu mengelola jadwal, absensi, dan tagihan SPP, "
                ."dan saat ini sedang ada free trial 30 hari. Apakah berkenan saya jelaskan singkat?"],
            $followup => ["Halo Kak, maaf ganggu lagi 🙏 Saya dari bizbos, aplikasi jadwal & tagihan untuk tempat les. Lagi ada trial gratis 30 hari, boleh saya ceritain singkat?"],
            default => ["{$greeting} Kak, saya dari tim bizbos 🙏 betul ini dengan {$name}?", "{$greeting} Kak, saya dari tim bizbos. Ini dengan {$name} ya?"],
        };

        return $templates[array_rand($templates)];
    }

    /** "Kak Irwan" / "Pak Irwan" (kalau sudah tertulis Pak/Bu) / "Kak" (tanpa nama). */
    private function callName(?string $owner): string
    {
        $owner = trim((string) $owner);

        return match (true) {
            $owner === '' => 'Kak',
            (bool) preg_match('/^(pak|bapak|bu|ibu|kak|mas|mbak)\b/iu', $owner) => $owner,
            default => 'Kak '.$owner,
        };
    }

    private function timeGreeting(): string
    {
        $hour = (int) now()->format('G');

        return match (true) {
            $hour < 11 => 'Selamat pagi',
            $hour < 15 => 'Selamat siang',
            $hour < 18 => 'Selamat sore',
            default => 'Selamat malam',
        };
    }

    /**
     * Rentang jeda antar sapaan (menit): kuota harian dibagi rata di jam menyapa, ±25% acak.
     * Mis. 10:30–17:30 (420 menit): 30/hari ≈ 11–18 menit, 60/hari ≈ 5–9 menit. Tidak pernah di bawah GAP_FLOOR_MINUTES
     * dan tidak lebih lama dari GAP_MAX_MINUTES.
     *
     * @return array{0: int, 1: int}
     */
    public function gapRange(SocialInboxSetting $setting): array
    {
        [$sh, $sm] = array_map('intval', explode(':', (string) ($setting->greet_start ?: '09:00')) + [0, 0]);
        [$eh, $em] = array_map('intval', explode(':', (string) ($setting->greet_end ?: '15:00')) + [0, 0]);
        $window = max(60, ($eh * 60 + $em) - ($sh * 60 + $sm));
        $average = $window / max(1, (int) $setting->greet_daily);
        $min = (int) max(self::GAP_FLOOR_MINUTES, min(self::GAP_MIN_MINUTES, floor($average * 0.75)));
        $max = (int) max($min + 2, min(self::GAP_MAX_MINUTES, ceil($average * 1.25)));

        return [$min, $max];
    }

    private function nextGapSeconds(SocialInboxSetting $setting): int
    {
        [$min, $max] = $this->gapRange($setting);

        return random_int($min * 60, $max * 60);
    }

    public function inWindow(SocialInboxSetting $setting): bool
    {
        $now = now();
        $time = $now->format('H:i');

        return in_array((int) $now->format('N'), $setting->greetDays(), true)
            && $time >= (string) ($setting->greet_start ?: '09:00') && $time < (string) ($setting->greet_end ?: '15:00');
    }

    /* ------------------------------------------------------------------ Balasan & deal */

    /** Prospek yang sudah disapa: kalau ada balasan di nomor Official -> "membalas" (atau "menolak"). */
    public function syncReplies(): void
    {
        // Prospek yang sudah membalas/menolak dalam 7 hari: cukup kenali chat sapaannya (sekali, lalu tersimpan) supaya
        // di Inbox Marketing chat berkode & chat +62-nya tampil sebagai satu baris.
        Prospect::whereIn('wa_status', ['replied', 'interested', 'rejected', 'customer'])->where('wa_greeted_at', '>=', now()->subDays(7))
            ->limit(200)->get()->each(fn (Prospect $prospect) => $this->greetingChatId($prospect));

        $prospects = Prospect::whereIn('wa_status', ['greeted', 'followed'])->whereNotNull('wa_number')->limit(500)->get();

        if ($prospects->isEmpty()) {
            return;
        }

        $chats = $this->chatsFor($prospects->pluck('wa_number')->all());

        foreach ($prospects as $prospect) {
            // Balasan bisa masuk ke chat bernomor (+62...) ATAU ke chat berkode tempat sapaan terkirim (@lid).
            $candidates = array_values(array_unique(array_filter([
                $chats->get($prospect->wa_number)?->getKey(),
                $this->greetingChatId($prospect),
            ])));

            if ($candidates === []) {
                continue;
            }

            // Balasan otomatis (menu, formulir) bukan balasan orang: prospek tetap dianggap belum membalas, jadi tetap dapat sapa ulang.
            $reply = WaMessage::whereIn('chat_id', $candidates)->where('from_me', false)
                ->where('sent_at', '>=', $prospect->wa_greeted_at ?? now()->subYear())->latest('sent_at')->limit(10)->get()
                ->first(fn (WaMessage $item) => ! WhatsAppAgent::looksAutomated((string) $item->body) || WhatsAppAgent::looksWelcome((string) $item->body));

            if (! $reply) {
                if (! $prospect->wa_chat_id) {
                    $prospect->forceFill(['wa_chat_id' => $candidates[0]])->save();
                }

                continue;
            }

            $rejected = preg_match(self::REJECT, (string) $reply->body) === 1;
            $prospect->forceFill([
                'wa_chat_id' => $reply->chat_id,
                'wa_replied_at' => $reply->sent_at,
                'wa_status' => $rejected ? 'rejected' : 'replied',
            ] + ($rejected ? ['status' => 'rejected'] : []))->save();
        }
    }

    /**
     * Chat tempat sapaan agent benar-benar tercatat (bisa chat berkode @lid tanpa nomor). Dicari dari teks sapaan yang
     * disimpan saat mengirim, lalu disimpan 45 hari (dua arah: prospek -> chat, chat -> prospek).
     */
    public function greetingChatId(Prospect $prospect): ?string
    {
        $cached = Cache::get(self::GREET_CHAT_KEY.$prospect->getKey());

        if ($cached) {
            return $cached;
        }

        // Belum ketemu: dicari ulang paling cepat 3 menit lagi (pesan bisa baru tercatat engine).
        if (Cache::has(self::GREET_CHAT_KEY.'miss:'.$prospect->getKey())) {
            return null;
        }

        $sent = Cache::get(self::GREET_TEXT_KEY.$prospect->getKey());
        $devices = WaDevice::whereIn('branch_id', $this->officialBranchIds())->pluck('id');

        if ($devices->isEmpty()) {
            return null;
        }

        if (is_array($sent) && filled($sent['text'] ?? null)) {
            $since = \Illuminate\Support\Carbon::parse($sent['at'])->subMinutes(2);
            $chatId = WaMessage::whereIn('device_id', $devices)->where('from_me', true)
                ->where('sent_at', '>=', $since)->where('sent_at', '<=', $since->copy()->addMinutes(30))
                ->where('body', $sent['text'])->orderBy('sent_at')->value('chat_id');
        } elseif ($prospect->wa_greeted_at) {
            // Sapaan sebelum teksnya disimpan: pesan keluar pertama di chat baru tanpa nomor (@lid) dalam ±2 menit dari
            // waktu sapaan. Jeda antar sapaan minimal 5 menit, jadi tidak tertukar dengan sapaan lain.
            $at = $prospect->wa_greeted_at;
            $chatId = WaMessage::whereIn('device_id', $devices)->where('from_me', true)
                ->whereBetween('sent_at', [$at->copy()->subMinutes(2), $at->copy()->addMinutes(2)])
                ->whereHas('chat', fn ($q) => $q->where('is_group', false)->where(fn ($w) => $w->whereNull('phone')->orWhere('chat_jid', 'like', '%@lid')))
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('wa_messages as earlier')->whereColumn('earlier.chat_id', 'wa_messages.chat_id')
                    ->where('earlier.sent_at', '<', $at->copy()->subMinutes(2)))
                ->orderBy('sent_at')->value('chat_id');
        } else {
            return null;
        }

        if ($chatId) {
            Cache::put(self::GREET_CHAT_KEY.$prospect->getKey(), $chatId, now()->addDays(45));
            Cache::put(self::GREET_CHAT_OF_KEY.$chatId, $prospect->getKey(), now()->addDays(45));
        } else {
            Cache::put(self::GREET_CHAT_KEY.'miss:'.$prospect->getKey(), true, now()->addMinutes(3));
        }

        return $chatId;
    }

    /** Prospek yang disapa di chat ini (chat berkode @lid hasil sapaan), kalau ada. */
    public function prospectIdForGreetingChat(string $chatId): ?string
    {
        return Cache::get(self::GREET_CHAT_OF_KEY.$chatId);
    }

    /** Pendaftar bizbos baru yang nomornya cocok dengan prospek -> "Jadi Pelanggan". Dicek tiap 10 menit. */
    public function detectCustomers(): void
    {
        if (! Cache::add('agent-greet-detect', true, now()->addMinutes(10))) {
            return;
        }

        $numbers = User::where('created_at', '>=', now()->subDays(3))->whereNotNull('handphone')->pluck('handphone')
            ->map(fn ($n) => User::normalizePhone($n))->filter()->unique()->values()->all();

        if ($numbers === []) {
            return;
        }

        Prospect::where('status', '!=', 'customer')
            ->where(fn ($q) => $q->whereIn('wa_number', $numbers)->orWhereIn('whatsapp', $numbers))
            ->get()->each(fn (Prospect $prospect) => $prospect->forceFill([
                'status' => 'customer',
                'wa_status' => $prospect->wa_status ? 'customer' : null,
            ])->save());
    }

    /** Prospek untuk chat WhatsApp Official ini (dipakai WhatsAppAgent untuk konteks percakapan). */
    public function prospectForChat(WaChat $chat): ?Prospect
    {
        $number = User::normalizePhone($chat->phone ?: Str::before((string) $chat->chat_jid, '@'));

        $greeted = $this->prospectIdForGreetingChat($chat->getKey());

        return Prospect::where(fn ($q) => $q->where('wa_chat_id', $chat->getKey())
            ->when(strlen($number) >= 10, fn ($w) => $w->orWhere('wa_number', $number))
            ->when($greeted, fn ($w) => $w->orWhere('id', $greeted)))
            // 'rejected' ikut: setelah obrolan ditutup, balasan "baik kak" tetap dikenali sebagai prospek (tidak dioper ke admin).
            ->whereIn('wa_status', ['greeted', 'followed', 'replied', 'interested', 'rejected'])->latest('wa_greeted_at')->first();
    }

    /* ------------------------------------------------------------------ Bantuan */

    /** @return Collection<string, WaChat> nomor (62...) => chat di device Official */
    private function chatsFor(array $numbers): Collection
    {
        $devices = WaDevice::whereIn('branch_id', $this->officialBranchIds())->pluck('id');

        if ($devices->isEmpty() || $numbers === []) {
            return collect();
        }

        $jids = array_map(fn ($n) => $n.'@s.whatsapp.net', $numbers);

        return WaChat::whereIn('device_id', $devices)->where('is_group', false)
            ->where(fn ($q) => $q->whereIn('phone', $numbers)->orWhereIn('chat_jid', $jids))->get()
            ->keyBy(fn (WaChat $chat) => User::normalizePhone($chat->phone ?: Str::before((string) $chat->chat_jid, '@')));
    }

    /** Ada pesan keluar lain (selain sapaan agent) setelah sapaan pertama = admin sudah melanjutkan chat. */
    private function adminContinued(Prospect $prospect): bool
    {
        $chat = $this->chatsFor([(string) $prospect->wa_number])->get((string) $prospect->wa_number);

        return $chat && WaMessage::where('chat_id', $chat->getKey())->where('from_me', true)
            ->where('sent_at', '>=', $prospect->wa_greeted_at ?? now()->subYear())->count() > 1;
    }

    /** Chat yang sudah ada isinya dengan nomor ini di nomor Official. */
    private function existingChat(string $number): ?WaChat
    {
        $chat = $this->chatsFor([$number])->get($number);

        return $chat && WaMessage::where('chat_id', $chat->getKey())->exists() ? $chat : null;
    }

    private function markSkipped(Collection $prospects, string $note, ?string $number = null, ?string $chatId = null): int
    {
        foreach ($prospects as $prospect) {
            $prospect->forceFill(array_filter([
                'wa_status' => 'skipped',
                'wa_note' => $note,
                'wa_number' => $number ?? $prospect->wa_number,
                'wa_chat_id' => $chatId ?? $prospect->wa_chat_id,
            ], fn ($v) => $v !== null) + ($prospect->status === 'new' ? ['status' => 'contacted', 'contacted_at' => $prospect->contacted_at ?? now()] : []))->save();
        }

        return $prospects->count();
    }

    private function officialBranchIds(): array
    {
        return Cache::remember('agent-greet-official-branches', now()->addMinutes(10), fn () => UserBranch::whereHas('user', fn ($q) => $q->where('user_type', User::TYPE_SUPERADMIN))->pluck('id')->all());
    }
}
