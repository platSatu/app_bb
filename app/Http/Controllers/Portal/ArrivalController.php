<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Jobs\SendWaNotification;
use App\Models\ScheduleSession;
use App\Models\ScheduleTeacher;
use App\Models\UserBranch;
use App\Services\Schedule\RescheduleService;
use App\Services\Schedule\ScheduleSessionService;
use App\Services\Subscription\AppAccess;
use App\Services\WhatsApp\Schedule\TeacherBot;
use App\Support\ScheduleBotText as Text;
use App\Support\ScheduleNotice;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;
use RuntimeException;

/**
 * Absen datang pengajar dari link WhatsApp (dikirim TeacherBot::remind). Link bertanda tangan & berbatas waktu, tanpa login:
 *  - pengajar menekan "Kirim lokasi saya": lokasi HP dicek dengan aturan yang sama seperti scan QR tempat
 *    (UserBranch::placeProblem), lalu daftar murid dikirim ke WhatsApp pengajar;
 *  - lokasi bermasalah / sesi sudah selesai: pengajar minta persetujuan, link setujui dikirim ke WhatsApp admin;
 *  - admin menyetujui: absen datang tercatat "disetujui admin" (tanpa jarak), terlihat di detail sesi.
 * Halaman GET tidak pernah mengubah data (pratinjau link WhatsApp ikut membuka GET); perubahan hanya lewat tombol (POST).
 */
class ArrivalController extends Controller
{
    public function __construct(private readonly ScheduleSessionService $sessions, private readonly TeacherBot $teacherBot)
    {
    }

    public function show(string $session): View
    {
        $model = $this->find($session);

        return view('portal.arrival', [
            'session' => $model,
            'admin' => false,
            'canLocate' => $this->canLocate($model),
            'locateUrl' => TeacherBot::arrivalLink($model, 'portal.arrival.store'),
            'askUrl' => TeacherBot::arrivalLink($model, 'portal.arrival.ask'),
        ]);
    }

    public function store(Request $request, string $session): RedirectResponse
    {
        $model = $this->find($session);

        if ($model->teacher_checked_in_at || ! $this->canLocate($model)) {
            return $this->page($model);
        }

        [$problem, $distance] = $model->branch->placeProblem($request->input('lat'), $request->input('lng'), $request->input('accuracy'));

        if ($problem) {
            Log::warning('[ABSEN DATANG] Link lokasi ditolak', ['session' => $model->getKey(), 'teacher' => $model->teacher_id, 'distance' => $distance]);

            return $this->page($model)->with('error', $problem);
        }

        try {
            $sessions = $this->sessions->teacherCheckIn($model->branch_id, [$model->teacher_id], $distance, 'link');
        } catch (RuntimeException $e) {
            return $this->page($model)->with('error', $e->getMessage());
        }

        $sessions->each(fn (ScheduleSession $s) => $this->teacherBot->promptAttendance($s));

        return $this->page($model)->with('done', 'Terima kasih, Anda tercatat hadir pukul '.now()->format('H:i').'. Daftar murid kami kirim ke WhatsApp Anda untuk diabsen.');
    }

    /** Pengajar minta persetujuan admin (sekali per sesi), lewat WhatsApp admin. */
    public function ask(string $session): RedirectResponse
    {
        $model = $this->find($session);

        if ($model->teacher_checked_in_at) {
            return $this->page($model);
        }

        $key = 'wa-arrival-ask:'.$model->getKey();

        if (! Cache::add($key, true, $model->end_at->copy()->addHours(TeacherBot::ATTEND_GRACE_HOURS))) {
            return $this->page($model)->with('done', 'Permintaan sudah dikirim ke admin. Tunggu persetujuannya ya.');
        }

        $branch = UserBranch::with('user:id,handphone')->find($model->branch_id);
        $sent = SendWaNotification::queue($model->branch_id, ScheduleNotice::BOT, RescheduleService::adminPhone($branch),
            Text::adminArrivalRequest($model, TeacherBot::arrivalLink($model, 'portal.arrival.review')));

        if (! $sent) {
            Cache::forget($key);

            return $this->page($model)->with('error', 'Permintaan belum bisa dikirim. Hubungi admin branch langsung ya.');
        }

        return $this->page($model)->with('done', 'Permintaan sudah dikirim ke admin. Setelah disetujui, daftar murid dikirim ke WhatsApp Anda.');
    }

    public function review(string $session): View
    {
        $model = $this->find($session);

        return view('portal.arrival', ['session' => $model, 'admin' => true, 'approveUrl' => TeacherBot::arrivalLink($model, 'portal.arrival.approve')]);
    }

    public function approve(string $session): RedirectResponse
    {
        $model = $this->find($session);

        if ($model->teacher_checked_in_at) {
            return $this->page($model, admin: true);
        }

        try {
            $this->sessions->checkInSession($model, 'admin', $model->end_at->copy()->addHours(TeacherBot::ATTEND_GRACE_HOURS));
        } catch (RuntimeException $e) {
            return $this->page($model, admin: true)->with('error', $e->getMessage().' Isi absensinya lewat website ya.');
        }

        SendWaNotification::queue($model->branch_id, ScheduleNotice::BOT, $model->teacher?->phone, Text::arrivalApproved($model->teacher?->name ?? ''));
        $this->teacherBot->promptAttendance($model->refresh());

        return $this->page($model, admin: true)->with('done', 'Disetujui. '.$model->teacher?->name.' tercatat hadir, daftar murid dikirim ke WhatsApp-nya.');
    }

    /** Kembali ke halaman link (bertanda tangan) yang sama, dengan pesan hasilnya. */
    private function page(ScheduleSession $session, bool $admin = false): RedirectResponse
    {
        return redirect()->to(TeacherBot::arrivalLink($session, $admin ? 'portal.arrival.review' : 'portal.arrival'));
    }

    /** Kirim lokasi hanya untuk kelas tatap muka yang masih berlangsung; selebihnya lewat persetujuan admin. */
    private function canLocate(ScheduleSession $session): bool
    {
        return ! $session->room?->is_online && $session->end_at->isFuture();
    }

    private function find(string $id): ScheduleSession
    {
        $session = ScheduleSession::with(['branch:id,name,latitude,longitude', 'teacher:id,name,phone,status', 'room:id,name,is_online', 'grade.category.subject'])->findOrFail($id);

        abort_unless($session->teacher?->status === ScheduleTeacher::STATUS_ACTIVE && app(AppAccess::class)->branchActive($session->branch_id, 'schedules'), 404);

        return $session;
    }
}
