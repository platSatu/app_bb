<?php

namespace App\Support;

use App\Models\ContentAgentSetting;
use App\Models\ContentPost;
use App\Models\ContentResearchReport;
use App\Models\ContentResearchSetting;
use App\Models\MarketingArticleDraft;
use App\Models\MarketingStudy;
use App\Models\Prospect;
use App\Models\ProspectAgentSetting;
use App\Models\SocialInboxSetting;
use App\Models\SocialMessage;
use App\Models\SocialThread;
use App\Services\Agent\ProspectGreeter;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Ringkasan tampilan untuk bar "alur marketing" di halaman Tools superadmin: jumlah per langkah (Cari → Pilih → Sapa →
 * Ngobrol → Deal) dan status 3 agent. HANYA MEMBACA data & pengaturan yang sudah ada; tidak menjalankan atau mengubah apa pun.
 * Disimpan di cache 60 detik supaya halaman tetap ringan.
 */
class MarketingPulse
{
    public const ON = 'on';           // aktif, siaga

    public const WORKING = 'working'; // sedang bekerja sekarang

    public const OFF = 'off';         // dimatikan

    public const PROBLEM = 'problem'; // aktif tapi ada yang perlu dicek

    /** @return array{steps: array, agents: array} */
    public static function snapshot(): array
    {
        return Cache::remember('marketing-pulse', 60, fn () => [
            'steps' => self::safe(fn () => self::steps(), []),
            'agents' => [
                'cs' => self::safe(fn () => self::agentCs(), self::unknown('Agent 1 · Layani & sapa')),
                'content' => self::safe(fn () => self::agentContent(), self::unknown('Agent 2 · Konten & riset')),
                'finder' => self::safe(fn () => self::agentFinder(), self::unknown('Agent 3 · Cari pelanggan')),
            ],
        ]);
    }

    public static function forget(): void
    {
        Cache::forget('marketing-pulse');
    }

    /* ------------------------------------------------------------------ Langkah */

    private static function steps(): array
    {
        $wa = Prospect::whereNotNull('wa_status')->selectRaw('wa_status, COUNT(*) AS total')->groupBy('wa_status')->pluck('total', 'wa_status');
        $fresh = Prospect::where('status', 'new')->whereNull('wa_status')->where('wa_excluded', false)->count();
        $openChats = SocialThread::where('status', 'open')->where('last_message_at', '>=', now()->startOfDay())->count();

        return [
            'find' => ['label' => 'Cari', 'icon' => 'ri-map-pin-line', 'count' => Prospect::count(), 'hint' => 'tersimpan',
                'route' => 'superadmin.tools.open-places.index', 'active' => ['superadmin.tools.open-places.*', 'superadmin.tools.google-places.*']],
            'pick' => ['label' => 'Pilih', 'icon' => 'ri-list-check-3', 'count' => $fresh, 'hint' => 'belum disapa',
                'route' => 'superadmin.tools.prospects.index', 'active' => ['superadmin.tools.prospects.*']],
            'greet' => ['label' => 'Sapa', 'icon' => 'ri-hand', 'count' => (int) ($wa['queued'] ?? 0) + (int) ($wa['greeted'] ?? 0) + (int) ($wa['followed'] ?? 0),
                'hint' => 'antre & disapa', 'route' => 'superadmin.tools.inbox.greet.index', 'active' => ['superadmin.tools.inbox.greet.*', 'superadmin.tools.email-blast.*']],
            'talk' => ['label' => 'Ngobrol', 'icon' => 'ri-chat-smile-2-line', 'count' => (int) ($wa['replied'] ?? 0) + (int) ($wa['interested'] ?? 0) + $openChats,
                'hint' => 'membalas & chat hari ini', 'route' => 'superadmin.tools.inbox.index', 'active' => ['superadmin.tools.inbox.index', 'superadmin.tools.inbox.show']],
            'deal' => ['label' => 'Deal', 'icon' => 'ri-trophy-line', 'count' => (int) ($wa['customer'] ?? 0), 'hint' => 'jadi pelanggan',
                'route' => 'superadmin.tools.prospects.index', 'active' => []],
        ];
    }

    /* ------------------------------------------------------------------ Agent */

    private static function agentCs(): array
    {
        $setting = SocialInboxSetting::current();
        $greeter = app(ProspectGreeter::class);
        $replyOn = $setting->ai_mode === 'auto' || (bool) $setting->wa_enabled;
        $greetOn = (bool) $setting->greet_enabled && (bool) $setting->wa_enabled;
        $queued = Prospect::where('wa_status', 'queued')->count();
        $sent = $greeter->sentToday();
        $daily = (int) $setting->greet_daily;
        $channels = array_filter([
            $setting->wa_enabled ? 'WhatsApp' : null,
            ...($setting->ai_mode === 'auto' ? array_map('ucfirst', (array) $setting->ai_platforms) : []),
        ]);
        $last = SocialMessage::where('via', 'ai')->max('created_at');
        $lastGreet = Prospect::max('wa_greeted_at');
        $last = collect([$last, $lastGreet])->filter()->max();

        $lines = [
            $replyOn ? 'Membalas otomatis: '.(implode(', ', $channels) ?: '—') : 'Balas otomatis mati (admin yang membalas)',
            $greetOn
                ? 'Sapa prospek: '.$sent.'/'.$daily.' hari ini · '.$queued.' antre · jam '.$setting->greet_start.'–'.$setting->greet_end
                : 'Sapa prospek mati',
        ];

        $state = match (true) {
            ! $replyOn && ! $greetOn => self::OFF,
            $greetOn && $queued > 0 && $sent < $daily && $greeter->inWindow($setting) => self::WORKING,
            default => self::ON,
        };

        return [
            'name' => 'Agent 1 · Layani & sapa',
            'icon' => 'ri-customer-service-2-line',
            'state' => $state,
            'status' => match ($state) {
                self::WORKING => 'Sedang menyapa prospek',
                self::ON => $greetOn && $queued > 0 && $sent < $daily ? 'Siaga · menyapa lagi jam '.$setting->greet_start : 'Siaga · membalas chat masuk',
                default => 'Tidak aktif',
            },
            'lines' => $lines,
            'last' => $last,
            'route' => 'superadmin.tools.inbox.agent.index',
        ];
    }

    private static function agentContent(): array
    {
        $content = ContentAgentSetting::query()->first();
        $research = ContentResearchSetting::query()->first();
        $report = ContentResearchReport::latest()->first();
        $study = rescue(fn () => MarketingStudy::latest()->first(), null, false);
        $writing = rescue(fn () => MarketingArticleDraft::where('status', 'writing')->where('created_at', '>', now()->subMinutes(20))->exists(), false, false);
        $drafts = ContentPost::where('status', 'draft')->count();
        $scheduled = ContentPost::where('status', 'scheduled')->count();
        $today = ContentPost::whereDate('publish_date', today())->whereIn('status', ['scheduled', 'published'])->count();
        $days = [1 => 'Senin', 2 => 'Selasa', 3 => 'Rabu', 4 => 'Kamis', 5 => 'Jumat', 6 => 'Sabtu', 7 => 'Minggu'];

        $running = ($content?->planRunning() ?? false) || ($report?->isRunning() ?? false) || ($study?->isRunning() ?? false) || $writing;
        $failed = collect([$report, $study])->filter(fn ($r) => $r && $r->status === 'failed' && $r->created_at?->gt(now()->subDays(2)))->sortByDesc('created_at')->first();

        $lines = [
            $drafts.' draf menunggu disetujui · '.$scheduled.' terjadwal'.($today ? ' · '.$today.' tayang hari ini' : ''),
            $research?->weekly_enabled ? 'Riset otomatis tiap '.($days[$research->weekday] ?? '').' '.$research->run_at : 'Riset otomatis mati (jalankan manual)',
        ];

        $state = match (true) {
            $running => self::WORKING,
            $failed !== null => self::PROBLEM,
            ($research?->weekly_enabled ?? false) || $scheduled > 0 || $drafts > 0 => self::ON,
            default => self::OFF,
        };

        return [
            'name' => 'Agent 2 · Konten & riset',
            'icon' => 'ri-quill-pen-line',
            'state' => $state,
            'status' => match ($state) {
                self::WORKING => 'Sedang membuat konten / riset',
                self::PROBLEM => 'Perlu dicek: '.str((string) $failed->error)->limit(70),
                self::ON => 'Siaga',
                default => 'Belum ada tugas',
            },
            'lines' => $lines,
            'last' => collect([$report?->finished_at, $study?->finished_at, ContentPost::max('updated_at')])->filter()->max(),
            'route' => $state === self::PROBLEM ? 'superadmin.tools.content.seo.index' : 'superadmin.tools.content.index',
        ];
    }

    private static function agentFinder(): array
    {
        $setting = ProspectAgentSetting::query()->first();
        $active = (bool) ($setting?->is_active);
        $email = (bool) ($setting?->send_enabled);
        $newToday = Prospect::where('created_at', '>=', now()->startOfDay())->count();

        $lines = [
            $active ? 'Mencari otomatis tiap hari jam '.$setting->run_at.' · '.(int) $setting->daily_quota.' tempat/hari' : 'Pencarian otomatis mati',
            $newToday.' prospek baru hari ini'.($email ? ' · email penawaran aktif' : ''),
        ];

        $ranToday = $setting?->last_run_on?->isToday() ?? false;
        $state = ! $active && ! $email ? self::OFF : self::ON;

        return [
            'name' => 'Agent 3 · Cari pelanggan',
            'icon' => 'ri-radar-line',
            'state' => $state,
            'status' => match (true) {
                $state === self::OFF => 'Tidak aktif',
                ! $active => 'Siaga · hanya email penawaran',
                $ranToday => 'Sudah mencari hari ini',
                default => 'Siaga · mencari jam '.$setting->run_at,
            },
            'lines' => $lines,
            'last' => $setting?->last_run_on,
            'route' => 'superadmin.tools.prospects.agent',
        ];
    }

    /* ------------------------------------------------------------------ Bantu */

    private static function unknown(string $name): array
    {
        return ['name' => $name, 'icon' => 'ri-question-line', 'state' => self::PROBLEM, 'status' => 'Status belum bisa dibaca', 'lines' => [], 'last' => null, 'route' => null];
    }

    private static function safe(callable $callback, mixed $fallback): mixed
    {
        try {
            return $callback();
        } catch (Throwable $e) {
            report($e);

            return $fallback;
        }
    }
}
