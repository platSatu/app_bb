<?php

use App\Models\BranchSubscription;
use App\Models\CategoryApplication;
use App\Models\Package;
use App\Models\User;
use App\Models\UserBranch;
use App\Models\UserCompany;
use App\Models\Voucher;
use App\Models\WalletTransaction;
use App\Services\Subscription\PlanLimits;
use App\Services\Subscription\SubscriptionService;
use App\Services\Wallet\WalletService;
use Illuminate\Support\Str;

/**
 * Turun paket selama paket yang lebih besar masih aktif ditolak (SubscriptionService::downgradeReason).
 * Celah yang ditutup: beli Unlimited/Pro sekali, lalu perpanjang dengan Starter sebelum habis -> kuota besar tetap terpakai.
 */
const DG_APPS = ['schedules', 'invoices', 'whatsapp'];

function dgBranch(): UserBranch
{
    $owner = User::factory()->create();
    $company = tap((new UserCompany())->forceFill(['user_id' => $owner->id, 'name' => 'PT Uji', 'slug' => 'dg-'.Str::lower(Str::random(6))]))->save();

    return tap((new UserBranch())->forceFill(['user_id' => $owner->id, 'company_id' => $company->id, 'name' => 'Pusat', 'status' => 'active']))->save();
}

/** Satu kategori = satu tingkat paket (mis. Kursus Starter); beda durasi = paket lain di kategori yang sama. */
function dgPackage(string $tier, ?int $students, int $invoices, int $messages, array $extra = []): Package
{
    $category = CategoryApplication::firstOrCreate(['name' => $tier], ['status' => 'active']);
    $limits = ['invoices' => ['monthly' => $invoices], 'whatsapp' => ['monthly' => $messages], 'schedules' => $students === null ? [] : ['students' => $students]];

    return Package::create([
        'category_application_id' => $category->id, 'name' => $tier.' - '.Str::random(4), 'price' => 0, 'duration' => 30,
        'apps' => DG_APPS, 'limits' => $limits, 'status' => 'active', ...$extra,
    ]);
}

function dgActivate(UserBranch $branch, Package $package): void
{
    app(SubscriptionService::class)->purchase(User::find($branch->user_id), $package, $branch);
}

function dgLimit(UserBranch $branch, string $app, string $key): ?int
{
    return app(PlanLimits::class)->limit($branch->id, $app, $key);
}

it('Unlimited lalu Starter sebelum habis ditolak: kuota & masa aktif tetap, tidak ada voucher terpakai', function () {
    $branch = dgBranch();
    dgActivate($branch, dgPackage('Kursus Unlimited', null, 2000, 20000));
    $ends = BranchSubscription::where('branch_id', $branch->id)->where('app_key', 'schedules')->value('ends_at');

    expect(fn () => dgActivate($branch, dgPackage('Kursus Starter', 50, 100, 1500)))
        ->toThrow(RuntimeException::class, 'kuota yang lebih besar');

    expect(dgLimit($branch, 'schedules', 'students'))->toBeNull()
        ->and(dgLimit($branch, 'invoices', 'monthly'))->toBe(2000)
        ->and(BranchSubscription::where('branch_id', $branch->id)->where('app_key', 'schedules')->value('ends_at'))->toEqual($ends)
        ->and(Voucher::count())->toBe(1);
});

it('Pro lalu Starter ditolak, Starter lalu Pro (naik paket) boleh dan kuotanya naik', function () {
    $pro = dgPackage('Kursus Pro', 400, 800, 12000);
    $starter = dgPackage('Kursus Starter', 50, 100, 1500);

    $big = dgBranch();
    dgActivate($big, $pro);
    expect(fn () => dgActivate($big, $starter))->toThrow(RuntimeException::class, 'Paket yang lebih kecil baru bisa diaktifkan setelah masa aktifnya habis');
    expect(dgLimit($big, 'schedules', 'students'))->toBe(400);

    $small = dgBranch();
    dgActivate($small, $starter);
    dgActivate($small, $pro);
    expect(dgLimit($small, 'schedules', 'students'))->toBe(400)
        ->and(dgLimit($small, 'whatsapp', 'monthly'))->toBe(12000);
});

it('perpanjang paket sekategori tetap boleh, termasuk setelah superadmin mengetatkan batasnya', function () {
    $branch = dgBranch();
    $monthly = dgPackage('Kursus Starter', 50, 100, 1500);
    dgActivate($branch, $monthly);
    dgActivate($branch, dgPackage('Kursus Starter', 50, 100, 1500, ['duration' => 365]));

    // Superadmin menurunkan batas Starter: pelanggan lama tetap bisa memperpanjang (batas lamanya tidak dipotong).
    $monthly->update(['limits' => ['invoices' => ['monthly' => 80], 'whatsapp' => ['monthly' => 1000], 'schedules' => ['students' => 40]]]);
    dgActivate($branch, $monthly);

    expect(dgLimit($branch, 'schedules', 'students'))->toBe(50);
});

it('setelah masa aktif habis, paket yang lebih kecil boleh dan batasnya ikut paket baru', function () {
    $branch = dgBranch();
    dgActivate($branch, dgPackage('Kursus Pro', 400, 800, 12000));
    $this->travel(31)->days();

    dgActivate($branch, dgPackage('Kursus Starter', 50, 100, 1500));

    expect(dgLimit($branch, 'schedules', 'students'))->toBe(50)
        ->and(dgLimit($branch, 'invoices', 'monthly'))->toBe(100);
});

it('voucher paket kecil boleh dibeli, tapi baru bisa dipakai setelah paket besar habis', function () {
    $branch = dgBranch();
    $owner = User::find($branch->user_id);
    dgActivate($branch, dgPackage('Kursus Pro', 400, 800, 12000));

    $voucher = app(SubscriptionService::class)->purchase($owner, dgPackage('Kursus Starter', 50, 100, 1500), null);
    expect(fn () => app(SubscriptionService::class)->redeem($voucher, $branch, $owner))->toThrow(RuntimeException::class, 'kuota yang lebih besar');
    expect($voucher->fresh()->redeemed_at)->toBeNull();

    $this->travel(31)->days();
    app(SubscriptionService::class)->redeem($voucher->fresh(), $branch, $owner);
    expect(dgLimit($branch, 'schedules', 'students'))->toBe(50);
});

it('trial tidak bisa dipakai menurunkan paket yang sedang aktif', function () {
    $branch = dgBranch();
    dgActivate($branch, dgPackage('Kursus Starter', 50, 100, 1500));

    expect(fn () => dgActivate($branch, dgPackage('Kursus Starter', 30, 60, 300, ['is_trial' => true])))
        ->toThrow(RuntimeException::class, 'kuota yang lebih besar');
    expect(dgLimit($branch, 'schedules', 'students'))->toBe(50);
});

it('langganan lama tanpa batas tercatat tetap bisa pindah ke paket baru', function () {
    $branch = dgBranch();
    foreach (DG_APPS as $app) {
        (new BranchSubscription())->forceFill(['branch_id' => $branch->id, 'app_key' => $app, 'starts_at' => now()->subDay(), 'ends_at' => now()->addMonth()])->save();
    }

    dgActivate($branch, dgPackage('Kursus Starter', 50, 100, 1500));

    expect(dgLimit($branch, 'schedules', 'students'))->toBe(50);
});

it('halaman beli: tombol ditahan dengan alasannya, dan beli lewat form ditolak tanpa memotong saldo', function () {
    $branch = dgBranch();
    $owner = User::find($branch->user_id);
    dgActivate($branch, dgPackage('Kursus Pro', 400, 800, 12000));
    $starter = dgPackage('Kursus Starter', 50, 100, 1500);
    $starter->update(['price' => 99000]);
    app(WalletService::class)->credit($owner, 500000, WalletTransaction::TYPE_DEPOSIT, 'tes-topup:'.$owner->id);

    $this->actingAs($owner)->get(route('packages.show', $starter))
        ->assertOk()->assertSee('downgrade-note', false)->assertSee('Paket yang lebih kecil baru bisa diaktifkan');

    $this->actingAs($owner)->from(route('packages.show', $starter))
        ->post(route('packages.purchase', $starter), ['mode' => 'activate', 'branch_id' => $branch->id])
        ->assertRedirect(route('packages.show', $starter))->assertSessionHas('error');

    expect(app(WalletService::class)->balanceOf($owner))->toBe(500000)
        ->and(dgLimit($branch, 'schedules', 'students'))->toBe(400);
});
