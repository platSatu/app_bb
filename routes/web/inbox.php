<?php

use App\Http\Controllers\Superadmin\Tools\AgentController;
use App\Http\Controllers\Superadmin\Tools\GreetController;
use App\Http\Controllers\Superadmin\Tools\InboxController;
use Illuminate\Support\Facades\Route;

/*
| Tools › Inbox (khusus superadmin): WhatsApp branch superadmin + DM & komentar sosmed resmi bizbos dalam satu daftar.
| Tools › Inbox › Agent Bizbos: pengaturan agent, basis pengetahuan, uji coba, pertanyaan belum terjawab.
| Tools › Inbox › Antrean Sapa: sapaan WhatsApp ke prospek pilihan admin (dijalankan agent:greet-prospects).
| Webhook Meta ada di routes/api.php: /api/webhooks/meta (Callback URL di dashboard Meta › Webhooks).
*/
Route::middleware(['auth', 'superadmin'])->prefix('superadmin/tools/inbox')->name('superadmin.tools.inbox.')->group(function () {
    $view = 'permission:superadmin.tools.inbox,view';
    $manage = 'permission:superadmin.tools.inbox,manage';

    Route::controller(AgentController::class)->prefix('agent')->name('agent.')->group(function () use ($view, $manage) {
        Route::get('/', 'index')->middleware($view)->name('index');
        Route::put('settings', 'settings')->middleware([$manage, 'throttle:20,1'])->name('settings');
        Route::post('test', 'test')->middleware([$manage, 'throttle:20,1'])->name('test');
        Route::post('notes', 'storeNote')->middleware([$manage, 'throttle:60,1'])->name('notes.store');
        Route::put('notes/{note}', 'updateNote')->whereUuid('note')->middleware([$manage, 'throttle:60,1'])->name('notes.update');
        Route::delete('notes/{note}', 'destroyNote')->whereUuid('note')->middleware([$manage, 'throttle:60,1'])->name('notes.destroy');
        Route::post('unanswered/{unanswered}/suggest', 'suggest')->whereUuid('unanswered')->middleware([$manage, 'throttle:20,1'])->name('unanswered.suggest');
        Route::post('unanswered/{unanswered}/ignore', 'ignore')->whereUuid('unanswered')->middleware([$manage, 'throttle:60,1'])->name('unanswered.ignore');
    });

    // Antrean Sapa: agent menyapa prospek pilihan admin lewat WhatsApp Bizbos Official.
    Route::controller(GreetController::class)->prefix('greet')->name('greet.')->group(function () use ($view, $manage) {
        Route::get('/', 'index')->middleware($view)->name('index');
        Route::put('settings', 'settings')->middleware([$manage, 'throttle:20,1'])->name('settings');
        Route::post('bulk', 'bulk')->middleware([$manage, 'throttle:30,1'])->name('bulk');
        Route::post('numbers', 'numbers')->middleware([$manage, 'throttle:10,1'])->name('numbers');
    });

    Route::controller(InboxController::class)->group(function () use ($view, $manage) {
        Route::get('/', 'index')->middleware($view)->name('index');
        Route::post('accounts/{account}/subscribe', 'subscribe')->whereUuid('account')->middleware([$manage, 'throttle:10,1'])->name('subscribe');
        Route::post('accounts/{account}/sync', 'syncYoutube')->whereUuid('account')->middleware([$manage, 'throttle:10,1'])->name('sync');
        Route::get('{thread}', 'show')->whereUuid('thread')->middleware($view)->name('show');
        Route::post('{thread}/reply', 'reply')->whereUuid('thread')->middleware([$manage, 'throttle:30,1'])->name('reply');
        Route::post('{thread}/draft', 'draft')->whereUuid('thread')->middleware([$manage, 'throttle:20,1'])->name('draft');
        Route::put('{thread}', 'update')->whereUuid('thread')->middleware([$manage, 'throttle:60,1'])->name('update');
    });
});
