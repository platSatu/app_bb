<?php

use App\Http\Controllers\Api\App\AuthController;
use App\Http\Controllers\Api\App\GoogleController;
use App\Http\Controllers\Api\App\RegisterController;
use App\Http\Controllers\Api\App\WebController;
use Illuminate\Support\Facades\Route;

/*
 * API aplikasi Android bizbos (/api/v1/app) untuk semua peran pelanggan: pemilik/admin, pengajar, murid/orang tua.
 * Login di sini memberi token yang juga bisa membuka API murid (/api/v1/murid, routes/api/murid.php).
 * Controller ada di app/Http/Controllers/Api/App, tes di tests/Feature/Api/App. Dimuat dari routes/api.php.
 */
Route::prefix('v1/app')->name('api.app.')->group(function () {
    Route::post('login', [AuthController::class, 'login'])->middleware('throttle:20,1')->name('login');
    Route::post('google', GoogleController::class)->middleware('throttle:20,1')->name('google');
    Route::post('daftar', [RegisterController::class, 'store'])->middleware('throttle:5,1')->name('register');
    Route::get('syarat', [RegisterController::class, 'terms'])->middleware('throttle:30,1')->name('terms');

    Route::middleware(['auth:sanctum', 'throttle:120,1'])->group(function () {
        Route::post('logout', [AuthController::class, 'logout'])->name('logout');
        Route::get('saya', [AuthController::class, 'me'])->name('me');
        Route::post('web', [WebController::class, 'link'])->middleware('throttle:30,1')->name('web');
    });

    // Link masuk sekali pakai dari aplikasi ke halaman web (butuh sesi web, jadi memakai middleware "web").
    Route::get('masuk/{key}', [WebController::class, 'enter'])->middleware(['web', 'throttle:30,1'])->where('key', '[A-Za-z0-9]{64}')->name('enter');
});
