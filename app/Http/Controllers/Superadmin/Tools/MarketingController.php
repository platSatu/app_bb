<?php

namespace App\Http\Controllers\Superadmin\Tools;

use App\Http\Controllers\Controller;
use App\Support\MarketingPulse;
use Illuminate\View\View;

/**
 * Superadmin › Marketing › Pengaturan marketing: satu pintu ke semua pengaturan yang SUDAH ADA (agent, sapa, konten,
 * riset, pencarian prospek, akun sosmed, penyedia AI), dikelompokkan per agent beserta statusnya. Hanya tampilan & tautan.
 */
class MarketingController extends Controller
{
    public function settings(): View
    {
        MarketingPulse::forget(); // status di halaman ini selalu yang terbaru

        return view('superadmin.tools.marketing-settings');
    }
}
