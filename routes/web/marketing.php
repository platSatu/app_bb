<?php

use App\Http\Controllers\Superadmin\Tools\MarketingController;
use Illuminate\Support\Facades\Route;

/*
| Superadmin › Marketing › Pengaturan marketing: halaman tautan ke pengaturan yang sudah ada + status 3 agent (hanya tampilan).
*/
Route::middleware(['auth', 'superadmin'])->prefix('superadmin/tools/marketing')->name('superadmin.tools.marketing.')
    ->controller(MarketingController::class)->group(function () {
        Route::get('settings', 'settings')->middleware('permission:superadmin.tools.marketing,view')->name('settings');
    });
