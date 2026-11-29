<?php

namespace App\Jobs;

use App\Services\Agent\WhatsAppAgent;
use App\Services\WhatsApp\Bot\BotRouter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Balasan Agent Bizbos untuk satu pesan WhatsApp (nomor Bizbos Official). Tidak diulang otomatis supaya tidak dobel. */
class AgentWhatsAppReply implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 90;

    public function __construct(public string $chatId, public string $messageId) {}

    public function handle(WhatsAppAgent $agent, BotRouter $router): void
    {
        $agent->respond($this->chatId, $this->messageId, $router);
    }
}
