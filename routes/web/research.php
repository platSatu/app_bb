<?php

use App\Http\Controllers\Superadmin\Tools\ResearchController;
use Illuminate\Support\Facades\Route;

/*
| Tools › Konten Harian › Riset (Agent 2 · Riset Mingguan). Khusus superadmin, izin sama dengan Konten Harian.
| Riset otomatis mingguan: content:research-weekly (routes/console.php).
*/
Route::middleware(['auth', 'superadmin'])->prefix('superadmin/tools/content/research')->name('superadmin.tools.content.research.')
    ->controller(ResearchController::class)->group(function () {
        $view = 'permission:superadmin.tools.content,view';
        $manage = 'permission:superadmin.tools.content,manage';

        Route::get('/', 'index')->middleware($view)->name('index');
        Route::get('status', 'status')->middleware([$view, 'throttle:60,1'])->name('status');
        Route::post('run', 'run')->middleware([$manage, 'throttle:3,10'])->name('run');
        Route::put('settings', 'settings')->middleware([$manage, 'throttle:20,1'])->name('settings');
        Route::post('{report}/plan', 'plan')->whereUuid('report')->middleware([$manage, 'throttle:5,10'])->name('plan');
    });
