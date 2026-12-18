<?php

namespace App\Http\Controllers\Api\Murid;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Jadwal les mulai hari ini (sama dengan portal web › Jadwal). ?anak= untuk satu anak, ?page= untuk halaman. */
class JadwalController extends BaseController
{
    public function __invoke(Request $request): JsonResponse
    {
        $ids = $this->pick($request, $this->myStudents($request));

        $sessions = $this->studentSessions(collect($ids))
            ->where('start_at', '>=', today())
            ->orderBy('start_at')
            ->paginate(20);

        return $this->page($sessions, fn ($session) => self::session($session));
    }
}
