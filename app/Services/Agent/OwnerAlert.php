<?php

namespace App\Services\Agent;

use App\Http\Controllers\Superadmin\Monitor\MonitorController;
use App\Jobs\SendWaNotification;
use App\Models\Prospect;
use App\Models\SocialInboxSetting;
use App\Models\WaChat;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Kabar ke WhatsApp pemilik bizbos (Pengaturan Agent › Nomor WA untuk kabar), dikirim dari nomor Official, 24 jam:
 * prospek tertarik / ajak ketemu, error aplikasi (langsung), dan laporan rutin per jam seperti Antrean & Tugas.
 */
class OwnerAlert
{
    public const KIND = 'owner';

    /** Error yang sama dikabarkan sekali per jam; paling banyak sekian kabar error per jam supaya nomor Official aman. */
    private const ERRORS_PER_HOUR = 10;

    public function __construct(private readonly ProspectGreeter $greeter) {}

    /** Prospek baru saja dinilai tertarik (mau coba, demo, meeting, ajak ketemu): sekali per prospek. */
    public function interested(Prospect $prospect, WaChat $chat, string $theirs, ?string $ours): bool
    {
        $place = trim($prospect->name.($prospect->city ? ' ('.$prospect->city.')' : ''));

        return $this->send("🔥 Prospek tertarik: {$place}\n"
            .'Mereka: "'.Str::limit(trim($theirs), 200).'"'
            .(filled($ours) ? "\nAgent: \"".Str::limit(trim($ours), 200).'"' : '')
            ."\nBuka chat: ".route('whatsapp.inbox.show', $chat->device_id).'?chat='.$chat->getKey());
    }

    /** Dipanggil dari penanganan error aplikasi. Tidak pernah melempar error lagi. */
    public function error(Throwable $e): void
    {
        try {
            $message = Str::limit(trim(strtok($e->getMessage(), "\n") ?: class_basename($e)), 200);
            $hourKey = 'owner-alert-errors:'.now()->format('YmdH');

            // Angka (id, waktu, nomor) dibuang supaya error yang sama tidak dikabarkan berkali-kali.
            if (! Cache::add('owner-alert-error:'.md5(get_class($e).preg_replace('/\d+/', '#', $message)), true, now()->addHour())) {
                return;
            }

            // Driver cache database tidak membuat kunci saat increment, jadi dibuat dulu.
            Cache::add($hourKey, 0, now()->addHours(2));

            if (Cache::increment($hourKey) > self::ERRORS_PER_HOUR) {
                return;
            }
            $where = app()->runningInConsole() ? 'proses latar (job/jadwal)' : request()->method().' '.request()->path();

            $this->send("⚠️ bizbos error · ".now()->format('H:i')."\n{$message}\nDi: {$where}\nRincian: ".route('superadmin.monitor.index'));
        } catch (Throwable) {
            // Kabar error tidak boleh menimbulkan error baru.
        }
    }

    /** Laporan rutin tiap jam (24 jam): kondisi sistem seperti Antrean & Tugas + prospek hari ini. */
    public function hourly(): bool
    {
        $mark = fn (bool $ok) => $ok ? '✅' : '⚠️';
        $stuck = DB::table('jobs')->whereRaw('COALESCE(reserved_at, available_at) < ?', [now()->subMinutes(MonitorController::STUCK_MINUTES)->getTimestamp()])->exists();
        $heartbeat = Cache::get(MonitorController::HEARTBEAT);
        $scheduler = $heartbeat && Carbon::parse($heartbeat)->gt(now()->subMinutes(3));
        $failed = DB::table('failed_jobs')->where('failed_at', '>=', now()->subHour())->count();
        $payments = collect(MonitorController::stuckPayments())->sum('count');
        $errors = MonitorController::recentErrors(1)[1];

        $replied = Prospect::where('wa_replied_at', '>=', today());
        $problem = $stuck || ! $scheduler || $errors || $failed || $payments;

        // Satu hal per baris supaya mudah dibaca di HP.
        return $this->send(implode("\n", array_filter([
            '📊 *Laporan bizbos* · '.now()->format('d/m H:i'),
            '',
            '*Sistem (1 jam terakhir)*',
            $mark(! $stuck).' Antrean: '.($stuck ? 'tertahan' : 'lancar'),
            $mark($scheduler).' Jadwal otomatis: '.($scheduler ? 'jalan' : 'tidak jalan'),
            $mark(! $errors).' Error: '.$errors,
            $mark(! $failed).' Job gagal: '.$failed,
            $mark(! $payments).' Pembayaran: '.($payments ? $payments.' tertahan' : 'normal'),
            '',
            '*Prospek hari ini*',
            '👋 Disapa: '.Prospect::where('wa_greeted_at', '>=', today())->count(),
            '💬 Membalas: '.(clone $replied)->count(),
            '🔥 Tertarik: '.(clone $replied)->where('wa_status', 'interested')->count(),
            '🙅 Menolak: '.(clone $replied)->where('wa_status', 'rejected')->count(),
            $problem ? "\nCek: ".route('superadmin.monitor.index') : null,
        ], fn ($line) => $line !== null)));
    }

    /** Dikirim dari nomor Official (antrean notifikasi WhatsApp yang sudah ada). False kalau nomor kabar kosong / Official terputus. */
    public function send(string $text): bool
    {
        $phone = SocialInboxSetting::current()->notify_wa;
        $device = filled($phone) ? $this->greeter->officialDevice() : null;

        return $device ? (bool) SendWaNotification::queue((string) $device->branch_id, self::KIND, $phone, $text) : false;
    }
}
