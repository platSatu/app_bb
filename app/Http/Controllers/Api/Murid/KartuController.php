<?php

namespace App\Http\Controllers\Api\Murid;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Kartu absen: isi QR yang di-scan pengajar saat les dimulai (kode bertanda tangan, sama dengan kartu di web),
 * plus link kartu web bertanda tangan untuk dibagikan / dicetak.
 */
class KartuController extends BaseController
{
    public function __invoke(Request $request): JsonResponse
    {
        $students = $this->myStudents($request);
        $ids = $this->pick($request, $students);

        return $this->ok([
            'cards' => $students->whereIn('id', $ids)->map(fn ($student) => [
                ...self::student($student),
                'qr' => $student->qrCode(),
                'card_url' => $student->cardUrl(),
            ])->values()->all(),
        ]);
    }
}
