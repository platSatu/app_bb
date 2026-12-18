<?php

namespace App\Http\Controllers\Api\Murid;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Portal\Concerns\InPortal;
use App\Models\ScheduleSession;
use App\Models\ScheduleStudent;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Dasar API aplikasi Android murid (/api/v1/murid). Hanya membaca data; datanya diambil dengan cara yang sama
 * seperti portal web (InPortal), jadi yang dilihat di aplikasi selalu sama dengan di web.
 * Jawaban mengikuti API v1 lain: {success, data} atau {success: false, message}.
 */
abstract class BaseController extends Controller
{
    use InPortal;

    /** Kemampuan token yang dibuat saat login aplikasi murid. */
    public const ABILITY = 'murid';

    protected function ok(array $data, int $status = 200): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $data], $status);
    }

    protected function fail(string $message, int $status, array $errors = []): JsonResponse
    {
        return response()->json(array_filter(['success' => false, 'message' => $message, 'errors' => $errors ?: null]), $status);
    }

    /**
     * Murid milik akun ini (paket Jadwal branch aktif). Menolak token selain token aplikasi murid, akun nonaktif,
     * dan akun yang akses portalnya sudah dimatikan admin.
     */
    protected function myStudents(Request $request): Collection
    {
        $user = $request->user();

        if (! $user->tokenCan(self::ABILITY) || ! $user->isActive()) {
            throw new HttpResponseException($this->fail('Sesi tidak berlaku. Silakan masuk kembali.', 401));
        }

        $students = $this->students($user);

        if ($students->isEmpty()) {
            throw new HttpResponseException($this->fail(self::notLinkedMessage(), 403));
        }

        return $students;
    }

    /** Id murid yang diminta (?anak=), atau semua murid akun ini. Id murid lain dijawab 404. */
    protected function pick(Request $request, Collection $students): array
    {
        $anak = (string) $request->query('anak', '');

        if ($anak === '') {
            return $students->modelKeys();
        }

        if (! $students->contains(fn ($student) => $student->getKey() === $anak)) {
            throw new HttpResponseException($this->fail('Data murid tidak ditemukan.', 404));
        }

        return [$anak];
    }

    /** Daftar berhalaman: {items, meta}. */
    protected function page(LengthAwarePaginator $page, callable $map, array $extra = []): JsonResponse
    {
        return $this->ok([
            'items' => collect($page->items())->map($map)->values()->all(),
            'meta' => ['page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
            ...$extra,
        ]);
    }

    public static function notLinkedMessage(): string
    {
        return 'Akun ini belum terhubung ke data murid. Minta admin kursus menyalakan akses portal ya.';
    }

    public static function student(ScheduleStudent $student): array
    {
        return [
            'id' => $student->getKey(),
            'name' => $student->name,
            'status' => $student->status,
            'branch' => ['id' => $student->branch_id, 'name' => $student->branch?->name],
        ];
    }

    /** Satu pertemuan les; relasi SESSION_WITH & absensi murid akun ini sudah dimuat (studentSessions / session.*). */
    protected static function session(ScheduleSession $session): array
    {
        return [
            'id' => $session->getKey(),
            'start_at' => $session->start_at->toIso8601String(),
            'end_at' => $session->end_at->toIso8601String(),
            'status' => $session->status,
            'status_label' => $session->statusLabel(),
            'is_makeup' => $session->isMakeup(),
            'subject' => $session->grade?->category?->subject?->name,
            'grade' => $session->grade?->label(),
            'teacher' => $session->teacher?->name,
            'room' => $session->room?->name,
            'is_online' => (bool) $session->room?->is_online,
            'branch' => $session->branch?->name,
            'students' => $session->relationLoaded('attendances') ? $session->attendances->map(fn ($attendance) => [
                'id' => $attendance->student_id,
                'name' => $attendance->student?->name,
                'status' => $attendance->status,
                'status_label' => $attendance->statusLabel(),
                'response' => $attendance->response,
            ])->values()->all() : [],
        ];
    }
}
