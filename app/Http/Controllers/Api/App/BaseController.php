<?php

namespace App\Http\Controllers\Api\App;

use App\Http\Controllers\Api\Concerns\Responds;
use App\Http\Controllers\Api\Murid\BaseController as Murid;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Portal\Concerns\InPortal;
use App\Models\User;
use App\Services\Referral\ReferralService;
use App\Support\Menu;
use App\Support\PortalMenu;
use App\Support\ProfileMenu;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;

/**
 * Dasar API aplikasi Android bizbos (/api/v1/app) untuk semua peran pelanggan: pemilik/admin, pengajar, murid/orang tua.
 * Peran & menu dibaca dengan cara yang sama seperti sidebar web (Menu::visibleSections & PortalMenu),
 * jadi menu di aplikasi selalu sama dengan web dan ikut langganan yang aktif.
 * Tim platform (superadmin/staff) belum dilayani aplikasi; mereka tetap memakai web.
 */
abstract class BaseController extends Controller
{
    use InPortal, Responds;

    /** Kemampuan token login aplikasi. Token ini juga membawa "murid" supaya bisa membuka API murid (/api/v1/murid). */
    public const ABILITIES = ['app', Murid::ABILITY];

    public const PLATFORM_MESSAGE = 'Aplikasi untuk tim bizbos menyusul. Untuk sementara silakan pakai app.bizbos.id.';

    public const NO_ROLE_MESSAGE = 'Akun ini belum punya akses di aplikasi. Pastikan paket layanan aktif, atau minta admin kursus menghubungkan akun Anda.';

    /** User dari token aplikasi yang masih berlaku; selain itu dijawab 401/403. */
    protected function appUser(Request $request): User
    {
        $user = $request->user();

        if (! $user->tokenCan('app') || ! $user->isActive()) {
            throw new HttpResponseException($this->fail('Sesi tidak berlaku. Silakan masuk kembali.', 401));
        }

        if ($user->isPlatformTeam()) {
            throw new HttpResponseException($this->fail(self::PLATFORM_MESSAGE, 403));
        }

        return $user;
    }

    /**
     * Data akun untuk aplikasi: peran yang dimiliki, anak (peran murid), menu per peran, dan isi dropdown profil web
     * (kode referral, saldo, menu profil).
     * Pemilik: grup menu aplikasi yang paketnya aktif. Pengajar: menu portal pengajar di branch yang paket Jadwal-nya aktif.
     */
    protected function account(User $user): array
    {
        $students = $this->students($user);
        $teaching = $this->teachers($user)->isNotEmpty();
        $owner = $user->isPlatformTeam() ? [] : self::ownerMenu($user);

        $referral = app(ReferralService::class)->codeFor($user);

        return [
            'user' => ['name' => $user->name, 'email' => $user->email],
            'referral' => ['code' => $referral->code, 'link' => $referral->link()],
            'balance' => (int) $user->wallet?->balance,
            'profile_menu' => array_map(fn (array $item) => [...self::item($item[0], $item[1], $item[0]), 'icon' => $item[2]], ProfileMenu::items($user)),
            'deposit_path' => route('account.deposits.create', [], false),
            'roles' => array_values(array_filter([
                $owner ? ['key' => 'owner', 'label' => 'Pemilik / Admin'] : null,
                $teaching ? ['key' => 'teacher', 'label' => 'Pengajar'] : null,
                $students->isNotEmpty() ? ['key' => 'student', 'label' => 'Murid / Orang tua'] : null,
            ])),
            'students' => $students->map(fn ($student) => Murid::student($student))->values()->all(),
            'menus' => [
                'owner' => $owner,
                'teacher' => $teaching ? self::teacherMenu() : [],
            ],
        ];
    }

    /** Sidebar owner (Menu::visibleSections) sebagai daftar grup, submenu diratakan dengan nama submenunya. */
    private static function ownerMenu(User $user): array
    {
        $groups = Menu::visibleSections($user)
            ->filter(fn (array $section, string $key) => $key === 'apps')
            ->flatMap(fn (array $section) => $section['groups']->map(fn (array $group, string $key) => [
                'key' => $key,
                'label' => $group['label'],
                'icon' => $group['icon'],
                'items' => $group['items']->map(fn (array $item, string $itemKey) => self::item($itemKey, $item['label'], $item['route']))
                    ->merge($group['submenus']->flatMap(fn (array $submenu) => $submenu['items']->map(
                        fn (array $item, string $itemKey) => self::item($itemKey, $item['label'], $item['route'], $submenu['label'])
                    )))->values()->all(),
            ]))->values()->all();

        return $groups ? [self::dashboard(), ...$groups] : [];
    }

    private static function teacherMenu(): array
    {
        $section = PortalMenu::SECTIONS['teacher'];

        return [self::dashboard(), [
            'key' => 'teacher',
            'label' => $section['label'],
            'icon' => 'ri-presentation-line',
            'items' => array_map(fn (array $item) => self::item($item[0], $item[1], $item[0]), $section['items']),
        ]];
    }

    private static function dashboard(): array
    {
        return ['key' => 'main', 'label' => 'Main', 'icon' => 'ri-dashboard-line', 'items' => [self::item('dashboard', 'Dashboard', 'dashboard')]];
    }

    /** Satu menu; "path" dibuka di aplikasi lewat link masuk sekali pakai (WebController). */
    private static function item(string $key, string $label, string $route, ?string $sub = null): array
    {
        return ['key' => $key, 'label' => $label, 'sub' => $sub, 'path' => route($route, [], false)];
    }
}
