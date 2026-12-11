<?php

use App\Http\Controllers\GuideController;
use Illuminate\Support\Facades\Route;

// Panduan & Tutorial (dropdown profil): artikel kategori Panduan, hanya untuk pengguna yang login.
Route::middleware('auth')->prefix('panduan')->name('guides.')->controller(GuideController::class)->group(function () {
    Route::get('/', 'index')->name('index');
    Route::get('{slug}', 'show')->where('slug', '[a-z0-9-]+')->name('show');
});
