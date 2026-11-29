<?php

namespace App\Console\Commands;

use App\Services\Agent\ProspectGreeter;
use Illuminate\Console\Command;

/** Tools › Inbox › Antrean Sapa: tiap menit paling banyak satu sapaan (jam kerja, kuota harian, jeda acak). */
class GreetProspects extends Command
{
    protected $signature = 'agent:greet-prospects';

    protected $description = 'Sapa satu prospek dari antrean lewat WhatsApp Bizbos Official (kalau waktunya)';

    public function handle(ProspectGreeter $greeter): int
    {
        $this->line($greeter->tick());

        return self::SUCCESS;
    }
}
