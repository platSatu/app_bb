<?php

use App\Http\Controllers\Api\Murid\AuthController;
use App\Http\Controllers\Api\Murid\BerandaController;
use App\Http\Controllers\Api\Murid\JadwalController;
use App\Http\Controllers\Api\Murid\KartuController;
use App\Http\Controllers\Api\Murid\KehadiranController;
use App\Http\Controllers\Api\Murid\RaportController;
use App\Http\Controllers\Api\Murid\TagihanController;
use Illuminate\Support\Facades\Route;

/*
 * API aplikasi Android murid / orang tua (/api/v1/murid). Hanya membaca data; semua dibatasi ke murid milik akun
 * yang login (token Sanctum berkemampuan "murid"). Controller ada di app/Http/Controllers/Api/Murid, tes di
 * tests/Feature/Api/Murid. Dimuat dari routes/api.php.
 */
Route::prefix('v1/murid')->name('api.murid.')->group(function () {
    Route::post('login', [AuthController::class, 'login'])->middleware('throttle:20,1')->name('login');

    Route::middleware(['auth:sanctum', 'throttle:120,1'])->group(function () {
        Route::post('logout', [AuthController::class, 'logout'])->name('logout');
        Route::get('saya', [AuthController::class, 'me'])->name('me');
        Route::get('beranda', BerandaController::class)->name('home');
        Route::get('jadwal', JadwalController::class)->name('schedule');
        Route::get('kehadiran', KehadiranController::class)->name('attendance');
        Route::get('raport', RaportController::class)->name('progress');
        Route::get('tagihan', TagihanController::class)->name('invoices');
        Route::get('kartu', KartuController::class)->name('card');
    });
});
