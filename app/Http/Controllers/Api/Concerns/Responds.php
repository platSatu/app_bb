<?php

namespace App\Http\Controllers\Api\Concerns;

use Illuminate\Http\JsonResponse;

/** Bentuk jawaban API aplikasi Android (sama dengan API v1 lain): {success, data} atau {success: false, message, errors?}. */
trait Responds
{
    protected function ok(array $data, int $status = 200): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $data], $status);
    }

    protected function fail(string $message, int $status, array $errors = []): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $message, ...($errors ? ['errors' => $errors] : [])], $status);
    }
}
