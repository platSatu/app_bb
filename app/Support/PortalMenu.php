<?php

namespace App\Support;

use App\Models\User;

/**
 * Menu portal per peran (murid/orang tua, pengajar, pembayar tagihan). Satu daftar untuk sidebar web
 * (layouts/partials/menu-portal) dan aplikasi Android (Api/App), jadi keduanya selalu sama.
 * Item: [nama route, label, ikon Remix].
 */
class PortalMenu
{
    public const SECTIONS = [
        'student' => ['label' => 'Student', 'items' => [
            ['portal.schedule', 'Jadwal Les', 'ri-calendar-event-line'],
            ['portal.attendance', 'Riwayat Kehadiran', 'ri-checkbox-circle-line'],
            ['portal.growth', 'Perkembangan', 'ri-line-chart-line'],
        ]],
        'teacher' => ['label' => 'Pengajar', 'items' => [
            ['portal.teaching', 'Jadwal Mengajar', 'ri-presentation-line'],
            ['portal.scan', 'Scan Absen', 'ri-qr-scan-2-line'],
            ['portal.absen', 'Absen Murid', 'ri-list-check-3'],
            ['portal.progress', 'Progres Murid', 'ri-bar-chart-box-line'],
        ]],
        'payer' => ['label' => 'Tagihan', 'items' => [
            ['bills.index', 'Tagihan Saya', 'ri-bill-line'],
        ]],
    ];

    /** Bagian menu untuk peran yang dimiliki user (dibaca dari data, lihat User::portalRoles). */
    public static function sections(User $user): array
    {
        $roles = $user->portalRoles();

        return array_filter(self::SECTIONS, fn (string $role) => $roles[$role] ?? false, ARRAY_FILTER_USE_KEY);
    }
}
