<?php

use App\Http\Controllers\Schedule\CategoryController;
use App\Http\Controllers\Schedule\GradeController;
use App\Http\Controllers\Schedule\NotificationController;
use App\Http\Controllers\Schedule\ProgressController;
use App\Http\Controllers\Schedule\RescheduleController;
use App\Http\Controllers\Schedule\RoomController;
use App\Http\Controllers\Schedule\RoutineController;
use App\Http\Controllers\Schedule\SessionController;
use App\Http\Controllers\Schedule\StudentController;
use App\Http\Controllers\Schedule\SubjectController;
use App\Http\Controllers\Schedule\TeacherController;
use Illuminate\Support\Facades\Route;

// Aplikasi Jadwal, dipakai bersama owner (/schedules) & superadmin (/superadmin/schedules).
// Hak akses tetap dicek lagi di controller lewat accessibleBy().
$resources = [
    'routines' => RoutineController::class,
    'rooms' => RoomController::class,
    'subjects' => SubjectController::class,
    'categories' => CategoryController::class,
    'grades' => GradeController::class,
    'teachers' => TeacherController::class,
    'students' => StudentController::class,
];

// Sesi: lihat (daftar & detail) dan kelola (absensi, batal, pindah, pengganti).
$sessionRead = function () {
    Route::get('sessions', [SessionController::class, 'index'])->name('sessions.index');
    Route::get('sessions/{session}', [SessionController::class, 'show'])->name('sessions.show');
};

// Jadwal per bulan: rekap (lihat) dan duplikat ke bulan berikutnya (kelola).
$routineRead = function () {
    Route::get('routines/recap', [RoutineController::class, 'recap'])->middleware('throttle:30,1')->name('routines.recap');
};

$routineWrite = function () {
    // Didaftarkan sebelum Route::resource di bawah, supaya 'isi-murid' tidak tertangkap sebagai {routine}.
    // Jam buka tidak punya rute sendiri: pembuatan slot menyatu di form Grade.
    Route::get('routines/isi-murid', [RoutineController::class, 'fill'])->name('routines.fill');
    Route::post('routines/isi-murid', [RoutineController::class, 'storeFill'])->middleware('throttle:30,1')->name('routines.fill.store');
    Route::post('routines/duplicate-month', [RoutineController::class, 'duplicateMonth'])->middleware('throttle:10,1')->name('routines.duplicate-month');
    Route::post('routines/{routine}/duplicate', [RoutineController::class, 'duplicate'])->middleware('throttle:30,1')->name('routines.duplicate');
};

// Kirim kartu absen QR murid (email / WhatsApp branch), buat tagihan les ke menu Invoice, & import murid dari Excel.
$studentCard = function () {
    // Import murid dari Excel (migrasi data banyak sekaligus) & template-nya.
    Route::get('students/import/template', [StudentController::class, 'importTemplate'])->middleware('throttle:30,1')->name('students.import.template');
    Route::post('students/import', [StudentController::class, 'import'])->middleware('throttle:10,1')->name('students.import');
    Route::post('students/bill', [StudentController::class, 'bill'])->middleware('throttle:10,1')->name('students.bill');
    Route::post('students/{student}/card', [StudentController::class, 'sendCard'])->middleware('throttle:20,1')->name('students.card');
    Route::put('students/{student}/progres', [ProgressController::class, 'save'])->middleware('throttle:60,1')->name('students.progress.save');
};

// Progres murid: lihat & cetak (?cetak=1). Isi / ubah nilainya lewat $studentCard (kelola).
$studentRead = function () {
    Route::get('students/{student}/progres', [ProgressController::class, 'show'])->name('students.progress');
};

$sessionWrite = function () {
    Route::put('sessions/{session}/attendance', [SessionController::class, 'attendance'])->middleware('throttle:60,1')->name('sessions.attendance');
    Route::post('sessions/{session}/cancel', [SessionController::class, 'cancel'])->middleware('throttle:30,1')->name('sessions.cancel');
    Route::put('sessions/{session}/move', [SessionController::class, 'move'])->middleware('throttle:30,1')->name('sessions.move');
    Route::post('sessions/{session}/attendances/{attendance}/makeup', [SessionController::class, 'makeup'])->middleware('throttle:30,1')->name('sessions.makeup');
};

Route::middleware('auth')->prefix('schedules')->name('schedules.')->group(function () use ($resources, $sessionRead, $sessionWrite, $routineRead, $routineWrite, $studentCard, $studentRead) {
    Route::middleware('permission:schedules.students')->group($studentCard);
    Route::middleware('permission:schedules.students')->group($studentRead);

    Route::middleware('permission:schedules.routines')->group(function () use ($routineRead, $routineWrite) {
        $routineRead();
        $routineWrite();
    });

    foreach ($resources as $uri => $controller) {
        Route::resource($uri, $controller)->except('show')->middleware("permission:schedules.{$uri}");
    }

    Route::middleware('permission:schedules.sessions')->group(function () use ($sessionRead, $sessionWrite) {
        $sessionRead();
        $sessionWrite();

        // Ganti Hari: pengajuan dari orang tua lewat chatbot WhatsApp (owner saja; bisa juga disetujui lewat WhatsApp).
        Route::get('reschedules', [RescheduleController::class, 'index'])->name('reschedules.index');
        Route::post('reschedules/{reschedule}/approve', [RescheduleController::class, 'approve'])->middleware('throttle:30,1')->name('reschedules.approve');
        Route::post('reschedules/{reschedule}/reject', [RescheduleController::class, 'reject'])->middleware('throttle:30,1')->name('reschedules.reject');
    });

    // Notifikasi WhatsApp Jadwal per branch (owner saja; superadmin tidak punya tab ini).
    Route::middleware('permission:schedules.notifications')->group(function () {
        Route::get('notifications', [NotificationController::class, 'index'])->name('notifications.index');
        // Didaftarkan sebelum notifications/{branch} supaya "pin" tidak dibaca sebagai id branch.
        Route::put('notifications/pin', [NotificationController::class, 'pin'])->middleware('throttle:5,1')->name('notifications.pin');
        Route::put('notifications/{branch}', [NotificationController::class, 'update'])->middleware('throttle:20,1')->name('notifications.update');
    });
});

Route::middleware(['auth', 'superadmin'])->prefix('superadmin/schedules')->name('superadmin.schedules.')->group(function () use ($resources, $sessionRead, $sessionWrite, $routineRead, $routineWrite, $studentCard, $studentRead) {
    Route::middleware('permission:superadmin.schedules,view')->group($routineRead);
    Route::middleware('permission:superadmin.schedules,view')->group($studentRead);
    Route::middleware('permission:superadmin.schedules,manage')->group($routineWrite);
    Route::middleware('permission:superadmin.schedules,manage')->group($studentCard);

    foreach ($resources as $uri => $controller) {
        Route::get($uri, [$controller, 'index'])->middleware('permission:superadmin.schedules,view')->name("{$uri}.index");
        Route::resource($uri, $controller)->except(['index', 'show'])->middleware('permission:superadmin.schedules,manage');
    }

    Route::middleware('permission:superadmin.schedules,view')->group($sessionRead);
    Route::middleware('permission:superadmin.schedules,manage')->group($sessionWrite);
});
