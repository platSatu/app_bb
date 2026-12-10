<?php

namespace App\Jobs;

use App\Models\Invoice;
use App\Models\ScheduleAttendance;
use App\Models\ScheduleSession;
use App\Models\ScheduleStudent;
use App\Models\ScheduleTeacher;
use App\Models\TicketOrder;
use App\Models\User;
use App\Models\UserBranch;
use App\Models\WaDevice;
use App\Services\WhatsApp\WaGateway;
use App\Support\ScheduleNotice;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Queue\Queue as QueueContract;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Notifikasi WhatsApp otomatis (isi sama dengan email) lewat nomor WhatsApp branch.
 * Hanya dikirim kalau sakelar jenisnya nyala (Invoice & Tiket di Settings › Branch, Jadwal di Schedules › Notifikasi), paket WhatsApp aktif & ada nomor terhubung.
 * Dikirim di antrean supaya pembayaran/penyimpanan tidak ikut menunggu; gagal kirim tidak mengganggu proses utama.
 */
class SendWaNotification implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public int $backoff = 60;

    public function __construct(public string $branchId, public string $phone, public string $text, public string $kind)
    {
        $this->afterCommit();
    }

    /**
     * Antrekan pesan; false kalau notifikasi jenis ini tidak aktif atau nomor tujuan kosong.
     *
     * PENTING: Laravel memanggil $job->queue($antrean, $job) setiap kali men-dispatch job yang punya method bernama
     * queue() (Bus\Dispatcher::dispatchToQueue). Karena nama method ini sudah dipakai di banyak tempat, panggilan dari
     * Laravel itu dikenali di sini dan diteruskan ke antrean seperti biasa. Tanpa ini, setiap dispatch berakhir TypeError.
     */
    public static function queue(mixed $branchId, mixed $kind = null, ?string $phone = null, ?string $text = null): mixed
    {
        if ($branchId instanceof QueueContract) {
            return $branchId->push($kind, '', $kind->queue ?? null);
        }

        if (! is_string($kind) || $text === null) {
            return false;
        }

        $phone = User::normalizePhone($phone);

        // Kabar ke pemilik bizbos (OwnerAlert) tidak punya sakelar notifikasi branch: cukup nomor Official tersambung.
        $allowed = $kind === \App\Services\Agent\OwnerAlert::KIND || UserBranch::find($branchId)?->waNotifies($kind);

        if (! $branchId || $phone === '' || ! $allowed || ! WaDevice::connectedByBranch($branchId)) {
            return false;
        }

        dispatch(new self($branchId, $phone, $text, $kind));

        return true;
    }

    /** $kind: issued | reminder | paid, sama dengan email invoice. */
    public static function invoice(Invoice $invoice, string $kind): bool
    {
        $rp = fn ($v) => 'Rp '.number_format((int) $v, 0, ',', '.');
        $company = $invoice->company?->name ?? config('app.name');

        $text = $kind === 'paid'
            ? "Halo {$invoice->customer_name}, terima kasih! Pembayaran invoice {$invoice->number} sudah kami terima.\n\n"
                ."{$invoice->description}\nTotal dibayar: {$rp($invoice->paid_amount)}\n"
                .'Dibayar pada '.$invoice->paid_at?->translatedFormat('d F Y H:i').".\n\nSimpan pesan ini sebagai bukti pembayaran.\n\nSalam,\n{$company}"
            : "Halo {$invoice->customer_name}, ".match (true) {
                $kind !== 'reminder' => "ada tagihan baru dari {$company}:",
                $invoice->isOverdue() => 'tagihan berikut sudah melewati jatuh tempo. Mohon dapat segera diselesaikan:',
                default => 'ini pengingat ramah untuk tagihan yang belum dibayar:',
            }."\n\n"
                ."Nomor: {$invoice->number}\n{$invoice->description}: {$rp($invoice->amount)}\n"
                .($invoice->due_date ? 'Jatuh tempo: '.$invoice->due_date->translatedFormat('d F Y')."\n" : '')
                .($kind === 'reminder' && ($fee = $invoice->currentLateFee()) > 0 ? "Denda keterlambatan: {$rp($fee)}\n" : '')
                ."\nBayar lewat link ini (virtual account, QRIS, atau e-wallet):\n{$invoice->payUrl()}\n\n"
                ."Abaikan pesan ini kalau sudah membayar.\n\nSalam,\n{$company}";

        return self::queue($invoice->branch_id, 'invoice', $invoice->customer_phone, $text);
    }

    public static function tickets(TicketOrder $order): bool
    {
        $order->loadMissing('page.branch.company');

        $text = "Halo {$order->name}, terima kasih! Pembayaran untuk {$order->page->name} sudah kami terima.\n\n"
            ."Nomor pesanan: {$order->reference}\nTotal: Rp ".number_format((int) $order->total, 0, ',', '.')."\n\n"
            ."Lihat semua e-ticket di sini, lalu tunjukkan QR-nya saat registrasi ulang:\n{$order->url()}\n\n"
            ."Jangan bagikan link ini ke orang yang tidak berkepentingan ya, karena siapa pun yang memegang link bisa memakai tiketnya.\n\n"
            .'Salam,'."\n".($order->page->branch?->company?->name ?? config('app.name'));

        return self::queue($order->page->branch_id, 'ticket', $order->phone, $text);
    }

    /**
     * Pengingat les ke murid / orang tua: H-1, atau ($soon) sesaat sebelum les dimulai. Relasi sesi sebaiknya sudah dimuat.
     * $interactive: chatbot Jadwal nyala -> di bawah template owner ditambah pilihan balasan 1 / 2 (lihat ScheduleBot).
     */
    public static function lesson(ScheduleSession $session, ScheduleStudent $student, bool $soon = false, bool $interactive = false): bool
    {
        return self::schedule($soon ? 'schedule_soon' : 'schedule', $session->branch_id, $student->phone, [
            ...self::sessionVars($session),
            'sapaan' => $student->guardian_name ?: $student->name,
            'murid' => $student->name,
            'kartu_absen' => $student->cardUrl(),
        ], $interactive ? \App\Support\ScheduleBotText::reminderFooter($student, $soon) : '');
    }

    /**
     * Rekap H-1 untuk satu pengajar: semua pertemuannya besok di satu branch, lengkap dengan murid. $interactive (chatbot
     * nyala): tiap murid diberi tanda jawaban pengingatnya (✅ konfirmasi, ❓ belum, ❌ izin) dan rekap bisa dibalas.
     */
    public static function teacherRecap(ScheduleTeacher $teacher, Collection $sessions, bool $interactive = false): bool
    {
        $first = $sessions->first();

        return self::schedule('teacher_recap', $first->branch_id, $teacher->phone, [
            'branch' => $first->branch?->name ?? config('app.name'),
            'pengajar' => $teacher->name,
            'hari_tanggal' => $first->start_at->translatedFormat('l, d F Y'),
            'jumlah' => $sessions->count(),
            'daftar_sesi' => $sessions->map(fn (ScheduleSession $s) => self::sessionLine($s, $interactive))->join("\n\n"),
        ], $interactive ? \App\Support\ScheduleBotText::recapFooter() : '');
    }

    /**
     * Info perubahan ke pengajar (bawaan: pengajar sesi). Hanya untuk pertemuan yang -- sebelum atau sesudah berubah
     * ($was) -- jatuh dalam ScheduleNotice::CHANGE_DAYS hari ke depan, supaya menyusun jadwal bulan depan tidak membanjiri pengajar.
     */
    public static function teacherChange(ScheduleSession $session, string $change, ?ScheduleTeacher $teacher = null, ?CarbonInterface $was = null): bool
    {
        $soon = fn (?CarbonInterface $at) => $at && $at->between(now(), now()->addDays(ScheduleNotice::CHANGE_DAYS));
        $session->loadMissing(['branch:id,name', 'teacher:id,name,phone', 'room:id,name', 'grade.category.subject', 'attendances.student:id,name']);
        $teacher ??= $session->teacher;

        if (! $teacher || (! $soon($session->start_at) && ! $soon($was))) {
            return false;
        }

        return self::schedule('teacher_change', $session->branch_id, $teacher->phone, [
            'branch' => $session->branch?->name ?? config('app.name'),
            'pengajar' => $teacher->name,
            'perubahan' => $change,
            'detail_sesi' => self::sessionLine($session),
        ]);
    }

    /**
     * Jadwal dipindah / dibatalkan: kabar ke setiap murid / orang tua di sesi itu. Hanya kalau chatbot WhatsApp Jadwal
     * nyala, dan sama seperti info ke pengajar hanya untuk pertemuan dalam ScheduleNotice::CHANGE_DAYS hari ke depan.
     *
     * @param callable(ScheduleStudent): string $text
     */
    public static function studentChange(ScheduleSession $session, callable $text, ?CarbonInterface $was = null): void
    {
        $soon = fn (?CarbonInterface $at) => $at && $at->between(now(), now()->addDays(ScheduleNotice::CHANGE_DAYS));

        if (! $soon($session->start_at) && ! $soon($was)) {
            return;
        }

        // load (bukan loadMissing): info ke pengajar sebelumnya memuat murid tanpa kolom nomor WhatsApp.
        $session->loadMissing(['teacher:id,name', 'grade.category.subject'])->load('attendances.student');

        foreach ($session->attendances as $attendance) {
            if ($attendance->student?->phone) {
                self::queue($session->branch_id, ScheduleNotice::BOT, $attendance->student->phone, $text($attendance->student));
            }
        }
    }

    /** Kartu murid discan hadir: kabar ke murid / orang tua, dan laporan ke admin (nomor WhatsApp owner branch). */
    public static function checkedIn(ScheduleAttendance $attendance): void
    {
        // load (bukan loadMissing): hasil scan memuat murid & sesi dengan kolom terbatas, jadi dimuat ulang lengkap.
        $attendance->load(['student', 'session.branch.user:id,handphone', 'session.teacher:id,name', 'session.room:id,name', 'session.grade.category.subject']);
        $session = $attendance->session;
        // Jam hadir: jam scan kartu, atau jam pengajar mengisi absen lewat WhatsApp.
        $vars = [...self::sessionVars($session), 'murid' => $attendance->student?->name, 'jam_hadir' => ($attendance->scanned_at ?? $attendance->marked_at)?->format('H.i')];

        self::schedule('schedule_checkin', $session->branch_id, $attendance->student?->phone,
            [...$vars, 'sapaan' => $attendance->student?->guardian_name ?: $attendance->student?->name]);
        self::schedule('admin_checkin', $session->branch_id, $session->branch?->user?->handphone, $vars);
    }

    /** Murid tercatat tidak hadir tanpa keterangan (alpa): kabar ke murid / orang tua. */
    public static function absent(ScheduleAttendance $attendance): bool
    {
        $attendance->load(['student', 'session.branch:id,name', 'session.teacher:id,name', 'session.room:id,name', 'session.grade.category.subject']);
        $student = $attendance->student;

        return self::schedule('schedule_absent', $attendance->session->branch_id, $student?->phone,
            [...self::sessionVars($attendance->session), 'murid' => $student?->name, 'sapaan' => $student?->guardian_name ?: $student?->name]);
    }

    /** Satu pintu notifikasi Jadwal: sakelar & nomor dicek di queue(), isi pesan dari template branch (bisa diubah owner). */
    private static function schedule(string $kind, string $branchId, ?string $phone, array $vars, string $footer = ''): bool
    {
        $branch = UserBranch::find($branchId);

        return $branch !== null && self::queue($branchId, $kind, $phone, ScheduleNotice::render($branch, $kind, $vars).$footer);
    }

    /** Kata template yang sama untuk semua pesan tentang satu sesi. */
    private static function sessionVars(ScheduleSession $session): array
    {
        return [
            'branch' => $session->branch?->name ?? config('app.name'),
            'kelas' => $session->grade?->label(),
            'hari_tanggal' => $session->start_at->translatedFormat('l, d F Y'),
            'jam' => $session->start_at->format('H.i'),
            'pengajar' => $session->teacher?->name ?? '-',
            'ruang' => $session->room?->name ?? '-',
        ];
    }

    /** Satu sesi dalam satu-dua baris, dipakai rekap & info perubahan. $marks: tanda jawaban pengingat per murid. */
    private static function sessionLine(ScheduleSession $session, bool $marks = false): string
    {
        $mark = fn (ScheduleAttendance $a) => match (true) {
            ! $marks => '',
            $a->status === ScheduleAttendance::STATUS_EXCUSED => ' ❌',
            $a->response === ScheduleAttendance::RESPONSE_CONFIRMED => ' ✅',
            default => ' ❓',
        };

        return '🕐 '.$session->start_at->translatedFormat('D, d M').' · '.$session->timeRange().' · Ruang '.($session->room?->name ?? '-')."\n"
            .'📚 '.$session->grade?->label()."\n"
            .'👥 '.($session->attendances->filter(fn ($a) => $a->student?->name)->map(fn ($a) => $a->student->name.$mark($a))->join(', ') ?: 'Belum ada murid');
    }

    public function handle(WaGateway $wa): void
    {
        // Dicek ulang saat dikirim: sakelar bisa dimatikan / nomor terputus selama pesan menunggu di antrean.
        $device = WaDevice::connectedByBranch($this->branchId)[$this->branchId] ?? null;

        if (! $device || ($this->kind !== \App\Services\Agent\OwnerAlert::KIND && ! UserBranch::find($this->branchId)?->waNotifies($this->kind))) {
            return;
        }

        $result = $wa->sendText($this->branchId, ['device_id' => $device, 'to' => $this->phone, 'text' => $this->text, 'client_ref' => (string) Str::uuid()]);

        if (! $result['success']) {
            Log::warning('[WA NOTIF] Gagal kirim', ['branch' => $this->branchId, 'kind' => $this->kind, 'status' => $result['status'] ?? null, 'message' => $result['message'] ?? null]);
        }
    }
}
