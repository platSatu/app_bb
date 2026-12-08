<?php

namespace App\Console\Commands;

use App\Jobs\AgentWhatsAppReply;
use App\Models\SocialInboxSetting;
use App\Models\User;
use App\Models\UserBranch;
use App\Models\WaChat;
use App\Models\WaMessage;
use App\Services\Agent\WhatsAppAgent;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Penyapu Agent Bizbos di WhatsApp Official: chat yang pesan terakhirnya dari lawan bicara dan belum dibalas
 * (misalnya antrean telat sehingga BotRouter menganggap pesannya lama, atau AI sempat gangguan) diantrekan ulang.
 *
 * Pengaman: hanya branch superadmin, bukan grup, tidak dipegang admin (ditugaskan, bot dijeda, atau admin membalas
 * sendiri dalam 12 jam terakhir), pesan teks 3 menit - 2 jam lalu, bukan STOP & bukan topik sensitif, maks 2x per pesan.
 * Pengecekan akhir (masih pesan terakhir, pengaturan, batas per jam) tetap dilakukan WhatsAppAgent::respond().
 */
class SweepAgentWhatsApp extends Command
{
    protected $signature = 'agent:wa-sweep';

    protected $description = 'Agent Bizbos: jawab ulang chat WhatsApp Official yang terlewat';

    private const MIN_WAIT_MINUTES = 3;

    private const MAX_AGE_HOURS = 2;

    private const MAX_TRIES = 2;

    private const LIMIT = 15;

    private const STOP_WORDS = ['stop', 'berhenti', 'unsubscribe'];

    public function handle(): int
    {
        if (! SocialInboxSetting::current()->wa_enabled) {
            return self::SUCCESS;
        }

        $branches = UserBranch::whereHas('user', fn ($query) => $query->where('user_type', User::TYPE_SUPERADMIN))->pluck('id');

        if ($branches->isEmpty()) {
            return self::SUCCESS;
        }

        $chats = WaChat::whereIn('branch_id', $branches)
            ->where('is_group', false)
            ->whereNull('assigned_user_id')
            ->where(fn ($query) => $query->whereNull('bot_paused_until')->orWhere('bot_paused_until', '<=', now()))
            ->where(fn ($query) => $query->whereNull('human_replied_at')->orWhere('human_replied_at', '<', now()->subHours(WhatsAppAgent::humanHoldHours())))
            ->whereIn('id', WaMessage::select('chat_id')->where('from_me', false)
                ->whereBetween('sent_at', [now()->subHours(self::MAX_AGE_HOURS), now()->subMinutes(self::MIN_WAIT_MINUTES)]))
            ->get();

        $queued = 0;

        foreach ($chats as $chat) {
            $last = WaMessage::where('chat_id', $chat->getKey())->orderByDesc('sent_at')->orderByDesc('created_at')->first();

            if (! $last || $last->from_me || ! in_array($last->type, ['text', 'contact'], true) || blank($last->body)
                || $last->sent_at === null || $last->sent_at->gt(now()->subMinutes(self::MIN_WAIT_MINUTES))
                || $last->sent_at->lt(now()->subHours(self::MAX_AGE_HOURS))) {
                continue;
            }

            $body = (string) $last->body;

            if (in_array(mb_strtolower(trim($body)), self::STOP_WORDS, true) || WhatsAppAgent::isSensitive($body)) {
                continue;
            }

            $tries = 'agent-wa-sweep:'.$last->getKey();

            if ((int) Cache::get($tries, 0) >= self::MAX_TRIES) {
                continue;
            }

            Cache::put($tries, (int) Cache::get($tries, 0) + 1, now()->addHours(self::MAX_AGE_HOURS + 1));
            // Tandai sudah diantrekan supaya jalur normal (claim) tidak ikut mengantrekan pesan yang sama.
            Cache::add('agent-wa-msg:'.$last->getKey(), true, now()->addDay());
            AgentWhatsAppReply::dispatch($chat->getKey(), $last->getKey())->delay(now()->addSeconds(5 + $queued * 20));

            if (++$queued >= self::LIMIT) {
                break;
            }
        }

        if ($queued > 0) {
            Log::info('[AGENT WA] Chat terlewat diantrekan ulang', ['jumlah' => $queued]);
        }

        $this->info("Diantrekan ulang: {$queued}");

        return self::SUCCESS;
    }
}
