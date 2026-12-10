<?php

namespace App\Services\WhatsApp\Schedule;

use App\Http\Controllers\Portal\ProgressController;
use App\Jobs\SendWaNotification;
use App\Models\ScheduleAttendance;
use App\Models\ScheduleGrade;
use App\Models\ScheduleProgress;
use App\Models\ScheduleSession;
use App\Models\ScheduleTeacher;
use App\Models\User;
use App\Models\WaScheduleConversation as Conversation;
use App\Services\WhatsApp\Bot\BotReply;
use App\Support\ScheduleNotice;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Isi progres murid lewat WhatsApp (bagian pengajar dari bot Jadwal), sama isinya dengan Portal › Progres Murid:
 *  - H-3 sebelum akhir bulan (dan tanggal 1 untuk bulan lalu yang belum selesai) pengajar dikirimi ajakan, balas 1 untuk mulai;
 *  - per murid: balas nilai berurutan (mis. "3 2 3 2"), lalu satu kalimat kesimpulan ("-" = kosong); tersimpan lewat
 *    ScheduleProgress::record(), jadi grafik, raport & portal orang tua langsung ikut;
 *  - "lewati" = murid berikutnya, "stop" = berhenti (sisanya bisa diisi di portal / ajakan berikutnya).
 * Setiap balasan dicek ulang: nomor = nomor pengajar itu, murid = murid yang ia ajar bulan itu di Grade aktif-progres, dan
 * belum melewati batas isi (tanggal 5 bulan berikutnya).
 */
class ProgressBot
{
    use ConversationSteps;

    /** Diam 3 jam = percakapan ditutup, supaya chatbot / agent lain tidak terhalang (dibatasi juga oleh batas isi tanggal 5). */
    private const WAIT_MINUTES = 180;

    public function __construct(private readonly TeacherBot $teachers)
    {
    }

    /** Bulan yang sedang ditagih isinya: H-3 akhir bulan = bulan ini, tanggal 1 = bulan lalu; selain itu null. */
    public static function dueMonth(): ?Carbon
    {
        return match (true) {
            today()->isSameDay(today()->endOfMonth()->subDays(3)) => today()->startOfMonth(),
            today()->day === 1 => today()->subMonthNoOverflow()->startOfMonth(),
            default => null,
        };
    }

    /** Ajak setiap pengajar aktif di branch yang masih punya murid belum dinilai. Sekali per pengajar per hari. */
    public function invite(string $branchId, Carbon $month): int
    {
        $sent = 0;

        ScheduleTeacher::where('branch_id', $branchId)->where('status', ScheduleTeacher::STATUS_ACTIVE)->whereNotNull('phone')->get()
            ->each(function (ScheduleTeacher $teacher) use ($month, &$sent) {
                $key = 'progress-invite:'.$teacher->getKey().':'.today()->toDateString();
                $phone = User::normalizePhone($teacher->phone);

                // Sedang di tengah percakapan lain (absen, rekap): dicoba lagi 5 menit kemudian.
                if (Cache::has($key) || ! $this->teachers->canPrompt($teacher->branch_id, $phone)) {
                    return;
                }

                $queue = $this->pending($teacher, $month);

                if ($queue === []) {
                    Cache::put($key, true, now()->addDay());

                    return;
                }

                $text = 'Selamat sore '.$teacher->name.' 🙏 Waktunya isi progres murid bulan '.$month->translatedFormat('F').': '
                    .count($queue).' murid. Balas *1* untuk mulai. Bisa juga diisi di Portal › Progres Murid.';
                // Ajakan berlaku sampai malam ini saja (chat biasa pengajar tidak tertahan berhari-hari), tidak melewati batas isi tanggal 5.
                $deadline = now()->endOfDay()->min($month->copy()->addMonthNoOverflow()->day(5)->endOfDay());
                $conversation = DB::transaction(fn () => $this->start($teacher->branch_id, $phone, Conversation::ROLE_TEACHER, Conversation::STEP_PROGRESS_START,
                    ['teacher_id' => $teacher->getKey(), 'month' => $month->format('Y-m'), 'queue' => $queue, 'index' => 0], $deadline));

                if (! SendWaNotification::queue($teacher->branch_id, ScheduleNotice::BOT, $phone, $text)) {
                    $conversation->delete();

                    return;
                }

                Cache::put($key, true, now()->addDay());
                $sent++;
            });

        return $sent;
    }

    public function handle(Conversation $conversation, string $text, string $raw): ?BotReply
    {
        $teacher = ScheduleTeacher::where('branch_id', $conversation->branch_id)->find($conversation->context('teacher_id'));
        $month = Carbon::createFromFormat('!Y-m', (string) $conversation->context('month'));

        // Nomor harus tetap nomor pengajar ini (bisa diganti admin di tengah jalan).
        if (! $teacher || User::normalizePhone($teacher->phone) !== $conversation->phone) {
            return $this->finish($conversation, null);
        }

        if ($text === 'stop') {
            return $this->finish($conversation, 'Baik, pengisian dihentikan 🙏 Murid yang sudah dinilai tersimpan; sisanya bisa diisi di Portal › Progres Murid.');
        }

        return match ($conversation->step) {
            Conversation::STEP_PROGRESS_START => $this->number($text) === 1
                ? $this->ask($conversation, $teacher, $month, (int) $conversation->context('index'))
                : $this->invalid($conversation, 'Balas *1* untuk mulai mengisi progres, atau *stop* untuk nanti.'),
            Conversation::STEP_PROGRESS_SCORE => $text === 'lewati'
                ? $this->ask($conversation, $teacher, $month, (int) $conversation->context('index') + 1)
                : $this->scores($conversation, $teacher, $month, $text),
            Conversation::STEP_PROGRESS_NOTE => $this->save($conversation, $teacher, $month, $raw),
            default => $this->finish($conversation, null),
        };
    }

    /** Murid ke-$index yang masih perlu dinilai (yang sudah terisi di portal dilewati), atau selesai. */
    private function ask(Conversation $conversation, ScheduleTeacher $teacher, Carbon $month, int $index): ?BotReply
    {
        $queue = (array) $conversation->context('queue', []);
        $open = array_flip($this->pending($teacher, $month));

        while (isset($queue[$index]) && ! isset($open[$queue[$index]])) {
            $index++;
        }

        if (! isset($queue[$index])) {
            return $this->finish($conversation, 'Terima kasih '.$teacher->name.' 🙏 Progres bulan '.$month->translatedFormat('F').' sudah lengkap.');
        }

        [$studentId, $gradeId] = explode('|', $queue[$index]);
        $grade = ScheduleGrade::with(ScheduleGrade::LABEL_WITH)->find($gradeId);
        $attendances = $this->taught($teacher, $month, $studentId, $gradeId);
        $counts = $attendances->countBy('status');
        $notes = $attendances->filter(fn ($a) => filled($a->notes))->take(3)
            ->map(fn ($a) => $a->session->start_at->format('d/m').' '.mb_strimwidth($a->notes, 0, 60, '…'))->implode(' · ');
        $scale = $grade->progressIsNumber() ? '0–100' : collect($grade->progressLevels())->map(fn ($label, $value) => $value.' '.$label)->implode(' · ');
        $example = implode(' ', array_fill(0, count($grade->progressAspects()), $grade->progressIsNumber() ? 80 : 2));

        return $this->next($conversation, Conversation::STEP_PROGRESS_SCORE, ['index' => $index],
            ($index + 1).'/'.count($queue).' · *'.$attendances->first()?->student?->name.'* ('.$grade->label().")\n"
            .'Hadir '.($counts[ScheduleAttendance::STATUS_PRESENT] ?? 0).', izin '.($counts[ScheduleAttendance::STATUS_EXCUSED] ?? 0)
            .', alpa '.($counts[ScheduleAttendance::STATUS_ABSENT] ?? 0).($notes ? "\nCatatan: ".$notes : '')."\n\n"
            .'Balas nilai berurutan: '.implode(' · ', $grade->progressAspects())."\n({$scale}), contoh: {$example}\n"
            .'Balas *lewati* untuk murid berikutnya.', self::WAIT_MINUTES);
    }

    /** "3 2 3 2" -> nilai per aspek, harus lengkap & sesuai skala Grade; lalu minta kesimpulan. */
    private function scores(Conversation $conversation, ScheduleTeacher $teacher, Carbon $month, string $text): ?BotReply
    {
        [, $gradeId] = explode('|', (string) ($conversation->context('queue', [])[$conversation->context('index')] ?? '|'));
        $grade = ScheduleGrade::find($gradeId);
        $aspects = array_keys($grade?->progressAspects() ?? []);
        preg_match_all('/\d{1,3}/', $text, $m);
        $values = $m[0];

        // Skala bertingkat boleh ditulis rapat ("3232").
        if (count($values) === 1 && ! $grade?->progressIsNumber() && strlen($values[0]) === count($aspects)) {
            $values = str_split($values[0]);
        }

        $max = $grade?->progressIsNumber() ? 100 : count($grade?->progressLevels() ?? []);
        $min = $grade?->progressIsNumber() ? 0 : 1;
        $valid = $aspects !== [] && count($values) === count($aspects)
            && collect($values)->every(fn ($v) => (int) $v >= $min && (int) $v <= $max);

        if (! $valid) {
            return $this->invalid($conversation, 'Mohon kirim '.count($aspects).' nilai ('.$min.'–'.$max.') berurutan sesuai aspek, mis. '
                .implode(' ', array_fill(0, count($aspects), $grade?->progressIsNumber() ? 80 : $min)).'. Balas *lewati* untuk murid berikutnya.');
        }

        return $this->next($conversation, Conversation::STEP_PROGRESS_NOTE, ['scores' => array_combine($aspects, array_map('intval', $values))],
            'Kesimpulan singkat untuk orang tua? (balas *-* kalau tidak ada)', self::WAIT_MINUTES);
    }

    private function save(Conversation $conversation, ScheduleTeacher $teacher, Carbon $month, string $raw): ?BotReply
    {
        $index = (int) $conversation->context('index');
        [$studentId, $gradeId] = explode('|', (string) ($conversation->context('queue', [])[$index] ?? '|'));
        $grade = ScheduleGrade::find($gradeId);
        $summary = trim($raw) === '-' ? null : mb_substr(trim($raw), 0, 255);

        // Dicek ulang tepat sebelum menyimpan: murid ini memang diajar pengajar ini bulan itu & progres Grade-nya aktif.
        if (! $grade?->progressOn() || $this->taught($teacher, $month, $studentId, $gradeId)->isEmpty()) {
            return $this->ask($conversation, $teacher, $month, $index + 1);
        }

        try {
            ScheduleProgress::record($grade, $studentId, $month, ['scores' => (array) $conversation->context('scores', []), 'summary' => $summary],
                $teacher->getKey(), $teacher->user);
        } catch (ValidationException) {
            return $this->ask($conversation, $teacher, $month, $index); // aspek Grade baru diubah admin: tanya ulang murid ini
        }

        return $this->ask($conversation, $teacher, $month, $index + 1);
    }

    /** ["murid|grade", ...] yang diajar pengajar ini bulan itu di Grade aktif-progres dan belum dinilai. */
    private function pending(ScheduleTeacher $teacher, Carbon $month): array
    {
        [$rows, $filled] = ProgressController::toFill([$teacher->getKey()], $month);

        return $rows->map(fn ($a) => $a->student_id.'|'.$a->session->grade_id)->reject(fn ($key) => isset($filled[$key]))->values()->all();
    }

    private function taught(ScheduleTeacher $teacher, Carbon $month, string $studentId, string $gradeId)
    {
        return ScheduleAttendance::with(['student:id,name', 'session:id,start_at'])->where('student_id', $studentId)
            ->whereHas('session', fn ($q) => $q->where('teacher_id', $teacher->getKey())->where('grade_id', $gradeId)
                ->where('status', '!=', ScheduleSession::STATUS_CANCELLED)
                ->whereBetween('start_at', [$month, $month->copy()->endOfMonth()]))
            ->get()->sortBy(fn ($a) => $a->session->start_at)->values();
    }
}
