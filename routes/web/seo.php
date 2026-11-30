<?php

use App\Http\Controllers\Superadmin\Tools\SeoController;
use Illuminate\Support\Facades\Route;

/*
| Tools › Konten Harian › SEO & Kompetitor (Agent 2b kata kunci & draf artikel, 2c banding kompetitor).
| Khusus superadmin, izin sama dengan Konten Harian. Penyedia AI ikut pengaturan Riset (Anthropic).
*/
Route::middleware(['auth', 'superadmin'])->prefix('superadmin/tools/content/seo')->name('superadmin.tools.content.seo.')
    ->controller(SeoController::class)->group(function () {
        $view = 'permission:superadmin.tools.content,view';
        $manage = 'permission:superadmin.tools.content,manage';

        Route::get('/', 'index')->middleware($view)->name('index');
        Route::get('status', 'status')->middleware([$view, 'throttle:60,1'])->name('status');
        Route::post('run', 'run')->middleware([$manage, 'throttle:4,10'])->name('run');
        Route::post('write', 'write')->middleware([$manage, 'throttle:6,10'])->name('write');
        Route::post('drafts/{draft}/export', 'export')->whereUuid('draft')->middleware([$manage, 'throttle:20,1'])->name('export');
        Route::delete('drafts/{draft}', 'destroyDraft')->whereUuid('draft')->middleware([$manage, 'throttle:30,1'])->name('drafts.destroy');
        Route::post('studies/{study}/knowledge', 'knowledge')->whereUuid('study')->middleware([$manage, 'throttle:10,1'])->name('knowledge');
    });
