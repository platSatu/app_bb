<?php

namespace App\Support;

use App\Models\User;

/**
 * Menu profil (dropdown akun di header web). Satu daftar untuk header web (layouts/partials/header)
 * dan halaman Akun aplikasi Android (Api/App), jadi keduanya selalu sama. Item: [nama route, label, ikon Remix].
 */
class ProfileMenu
{
    /** @return list<array{0: string, 1: string, 2: string}> */
    public static function items(User $user): array
    {
        return array_values(array_filter([
            ['profile.edit', 'My Account', 'ri-user-line'],
            // Beli paket & voucher hanya untuk pelanggan, bukan tim platform.
            $user->isPlatformTeam() ? null : ['packages.catalog', 'Beli Paket', 'ri-vip-crown-line'],
            $user->isPlatformTeam() ? null : ['packages.redeem', 'Redeem Voucher', 'ri-coupon-2-line'],
            ['profile.history', 'History', 'ri-history-line'],
            ['settings.company.show', 'Settings', 'ri-settings-3-line'],
            ['guides.index', 'Panduan & Tutorial', 'ri-book-open-line'],
        ]));
    }
}
