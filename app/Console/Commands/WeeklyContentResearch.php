<?php

namespace App\Console\Commands;

use App\Models\ContentResearchReport;
use App\Models\ContentResearchSetting;
use App\Services\Marketing\ResearchAgent;
use Illuminate\Console\Command;
use Throwable;

/** Riset Mingguan otomatis: sekali seminggu pada hari & jam di pengaturan (dicek tiap jam). */
class WeeklyContentResearch extends Command
{
    protected $signature = 'content:research-weekly';

    protected $description = 'Jalankan Riset Mingguan kalau sudah waktunya';

    public function handle(ResearchAgent $agent): int
    {
        $setting = ContentResearchSetting::current();
        $now = now();

        if (! $setting->weekly_enabled || (int) $now->format('N') !== (int) $setting->weekday || $now->format('H:i') < (string) $setting->run_at) {
            return self::SUCCESS;
        }

        // Sudah ada riset (otomatis) minggu ini = tidak diulang.
        if (ContentResearchReport::where('trigger', 'weekly')->where('created_at', '>=', $now->copy()->startOfWeek())->exists()) {
            return self::SUCCESS;
        }

        try {
            $agent->start(null, 'weekly');
            $this->info('Riset mingguan dimulai.');
        } catch (Throwable $e) {
            $this->warn($e->getMessage());
        }

        return self::SUCCESS;
    }
}
