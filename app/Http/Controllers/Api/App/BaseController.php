<?php

namespace App\Http\Controllers\Api\App;

use App\Http\Controllers\Api\Concerns\Responds;
use App\Http\Controllers\Api\Murid\BaseController as Murid;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Portal\Concerns\InPortal;
use App\Models\User;
use App\Models\UserBranch;
use App\Services\Referral\ReferralService;
use App\Support\Menu;
use App\Support\PortalMenu;
use App\Support\ProfileMenu;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Dasar API aplikasi Android bizbos (/api/v1/app) untuk semua peran: tim bizbos (superadmin/staff platform),
 * pemilik/admin, pengajar, murid/orang tua. Peran & menu dibaca dengan cara yang sama seperti sidebar web
 * (Menu::visibleSections & PortalMenu), jadi menu di aplikasi selalu sama dengan web, ikut izin role & langganan.
 */
abstract class BaseController extends Controller
{
    use InPortal, Responds;

    /** Kemampuan token login aplikasi. Token ini juga membawa "murid" supaya bisa membuka API murid (/api/v1/murid). */
    public const ABILITIES = ['app', Murid::ABILITY];

    private const TOKEN_DAYS = 90;

    /** Tim bizbos memegang akses superadmin: login aplikasi lebih pendek (aplikasi juga mengunci dengan sidik jari / PIN HP). */
    private const PLATFORM_TOKEN_DAYS = 30;

    /** Token aplikasi (90 hari, tim bizbos 30 hari) + data akun; dipakai masuk dengan password, Google, dan daftar. */
    protected function issue(User $user, ?string $device, int $status = 200): JsonResponse
    {
        $days = $user->isPlatformTeam() ? self::PLATFORM_TOKEN_DAYS : self::TOKEN_DAYS;
        $token = $user->createToken('app:'.Str::limit($device ?: 'android', 60, ''), self::ABILITIES, now()->addDays($days));

        return $this->ok([
            'token' => $token->plainTextToken,
            'expires_at' => $token->accessToken->expires_at?->toIso8601String(),
            ...$this->account($user),
        ], $status);
    }

    /** User dari token aplikasi yang masih berlaku; selain itu dijawab 401/403. */
    protected function appUser(Request $request): User
    {
        $user = $request->user();

        if (! $user->tokenCan('app') || ! $user->isActive()) {
            throw new HttpResponseException($this->fail('Sesi tidak berlaku. Silakan masuk kembali.', 401));
        }

        return $user;
    }

    /**
     * Data akun untuk aplikasi: peran yang dimiliki, anak (peran murid), menu per peran, dan isi dropdown profil web
     * (kode referral, saldo, menu profil).
     * Tim bizbos: semua menu sidebar web yang diizinkan role-nya (Superadmin, Tools, dst.). Pemilik: grup menu aplikasi yang paketnya aktif. Pengajar: menu portal pengajar di branch yang paket Jadwal-nya aktif.
     * Seperti di web, akun tanpa paket tetap bisa masuk sebagai pemilik: Beranda (ajakan buat branch / beli paket) & Akun,
     * menunya muncul sendiri begitu paket aktif. Akun yang hanya murid / pengajar tidak diberi peran pemilik.
     */
    protected function account(User $user): array
    {
        $students = $this->students($user);
        $teaching = $this->teachers($user)->isNotEmpty();
        $platform = $user->isPlatformTeam();
        $owner = $platform ? [] : self::sidebarMenu($user, 'apps');
        $isOwner = ! $platform && ($owner !== [] || UserBranch::where('user_id', $user->getKey())->exists()
            || (! $teaching && $students->isEmpty()));

        $referral = app(ReferralService::class)->codeFor($user);

        return [
            'user' => ['name' => $user->name, 'email' => $user->email],
            'referral' => ['code' => $referral->code, 'link' => $referral->link()],
            'balance' => (int) $user->wallet?->balance,
            'profile_menu' => array_map(fn (array $item) => [...self::item($item[0], $item[1], $item[0]), 'icon' => $item[2]], ProfileMenu::items($user)),
            'deposit_path' => route('account.deposits.create', [], false),
            'roles' => array_values(array_filter([
                $platform ? ['key' => 'platform', 'label' => 'Tim bizbos'] : null,
                $isOwner ? ['key' => 'owner', 'label' => 'Pemilik / Admin'] : null,
                $teaching ? ['key' => 'teacher', 'label' => 'Pengajar'] : null,
                $students->isNotEmpty() ? ['key' => 'student', 'label' => 'Murid / Orang tua'] : null,
            ])),
            'students' => $students->map(fn ($student) => Murid::student($student))->values()->all(),
            'menus' => [
                'platform' => $platform ? [self::dashboard(), ...self::sidebarMenu($user)] : [],
                'owner' => $isOwner ? [self::dashboard(), ...$owner] : [],
                'teacher' => $teaching ? self::teacherMenu() : [],
            ],
        ];
    }

    /**
     * Sidebar web (Menu::visibleSections) sebagai daftar grup (tanpa Dashboard), submenu diratakan dengan nama submenunya.
     * $section: hanya satu bagian sidebar (mis. "apps" untuk pemilik); null = semua bagian yang terlihat (tim bizbos).
     */
    private static function sidebarMenu(User $user, ?string $only = null): array
    {
        $groups = Menu::visibleSections($user)
            ->filter(fn (array $section, string $key) => $only === null || $key === $only)
            ->flatMap(fn (array $section) => $section['groups']->map(fn (array $group, string $key) => [
                'key' => $key,
                'label' => $group['label'],
                'icon' => $group['icon'],
                'items' => $group['items']->map(fn (array $item, string $itemKey) => self::item($itemKey, $item['label'], $item['route']))
                    ->merge($group['submenus']->flatMap(fn (array $submenu) => $submenu['items']->map(
                        fn (array $item, string $itemKey) => self::item($itemKey, $item['label'], $item['route'], $submenu['label'])
                    )))->values()->all(),
            ]))->values()->all();

        return $groups;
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
