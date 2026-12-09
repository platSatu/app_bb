<?php

use App\Http\Controllers\Portal\ArrivalController;
use App\Http\Controllers\Portal\JoinController;
use App\Http\Controllers\Portal\PortalController;
use App\Http\Controllers\Portal\ProgressController;
use App\Http\Controllers\Portal\TeachingController;
use App\Http\Controllers\Schedule\PortalAdminController;
use Illuminate\Support\Facades\Route;

// Owner: link pendaftaran per branch & persetujuan pendaftar.
Route::middleware(['auth', 'permission:schedules.portal'])->prefix('schedules/portal')->name('schedules.portal.')->group(function () {
    Route::get('/', [PortalAdminController::class, 'requests'])->name('requests');
    Route::post('requests/{portalRequest}/approve', [PortalAdminController::class, 'approve'])->middleware('throttle:60,1')->name('approve');
    Route::post('requests/{portalRequest}/reject', [PortalAdminController::class, 'reject'])->middleware('throttle:60,1')->name('reject');
    Route::post('requests/{portalRequest}/access', [PortalAdminController::class, 'access'])->middleware('throttle:30,1')->name('access');
    Route::get('links', [PortalAdminController::class, 'links'])->name('links');
    Route::post('links/{link}/toggle', [PortalAdminController::class, 'toggle'])->middleware('throttle:30,1')->name('links.toggle');
    Route::post('links/{link}/regenerate', [PortalAdminController::class, 'regenerate'])->middleware('throttle:10,1')->name('links.regenerate');
});

// Link pendaftaran publik (tamu atau member yang sudah masuk).
Route::get('daftar/{token}', [JoinController::class, 'show'])->middleware('throttle:60,1')->name('portal.join');
Route::post('daftar/{token}', [JoinController::class, 'store'])->middleware('throttle:10,1')->name('portal.join.store');

// Kartu absen QR murid: link bertanda tangan (dari email/WhatsApp/portal), bisa dibuka tanpa login.
Route::get('kartu-absen/{student}', [PortalController::class, 'card'])->middleware(['signed', 'throttle:60,1'])->name('portal.card');

// Absen datang pengajar dari link WhatsApp (bertanda tangan, berlaku sampai absen ditutup), lihat ArrivalController.
// GET hanya menampilkan; data berubah lewat tombol (POST), jadi pratinjau link WhatsApp tidak pernah mengabsen / menyetujui.
Route::middleware(['signed', 'throttle:30,1'])->prefix('absen-datang/{session}')->name('portal.arrival')->controller(ArrivalController::class)->group(function () {
    Route::get('/', 'show');
    Route::post('/', 'store')->name('.store');
    Route::post('izin', 'ask')->name('.ask');
    Route::get('setujui', 'review')->name('.review');
    Route::post('setujui', 'approve')->name('.approve');
});

// Halaman peran pengajar & murid/orang tua. Data selalu dibatasi ke murid/pengajar milik akun yang login.
Route::middleware('auth')->prefix('portal')->name('portal.')->group(function () {
    Route::get('jadwal', [PortalController::class, 'schedule'])->name('schedule');
    Route::get('kehadiran', [PortalController::class, 'attendance'])->name('attendance');
    Route::get('perkembangan', [ProgressController::class, 'children'])->name('growth');

    Route::get('mengajar', [TeachingController::class, 'index'])->name('teaching');
    Route::get('absen', [TeachingController::class, 'pending'])->name('absen');
    Route::get('scan-absen', [TeachingController::class, 'scan'])->name('scan');
    Route::post('scan-absen', [TeachingController::class, 'checkIn'])->middleware('throttle:60,1')->name('scan.store');
    Route::get('absen/{session}', [TeachingController::class, 'show'])->name('absen.show');
    Route::put('absen/{session}', [TeachingController::class, 'save'])->middleware('throttle:60,1')->name('absen.save');

    // Progres murid akhir bulan (pengajar).
    Route::get('progres', [ProgressController::class, 'index'])->name('progress');
    Route::get('progres/{subject}/{student}', [ProgressController::class, 'edit'])->whereUuid(['subject', 'student'])->name('progress.edit');
    Route::put('progres/{subject}/{student}', [ProgressController::class, 'save'])->whereUuid(['subject', 'student'])->middleware('throttle:60,1')->name('progress.save');
});
