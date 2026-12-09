<?php

use App\Mail\InvoiceMail;
use App\Models\BranchSubscription;
use App\Models\Invoice;
use App\Models\InvoiceCategory;
use App\Models\User;
use App\Models\UserBranch;
use App\Models\UserCompany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/*
| Pengingat invoice: sebelum, di hari, dan (baru) sesudah jatuh tempo. Hari sesudah jatuh tempo disimpan negatif di
| reminder_days kategori, jadi kategori lama yang tidak mengisinya tetap bekerja seperti sebelumnya.
*/

function reminderSetup(array $days): array
{
    $owner = User::factory()->create();
    $company = (new UserCompany())->forceFill(['user_id' => $owner->id, 'name' => 'Kursus Contoh', 'slug' => 'kursus-'.Str::lower(Str::random(6))]);
    $company->save();
    $branch = (new UserBranch())->forceFill(['user_id' => $owner->id, 'company_id' => $company->id, 'name' => 'Pusat', 'status' => 'active']);
    $branch->save();
    (new BranchSubscription())->forceFill(['branch_id' => $branch->id, 'app_key' => 'invoices', 'starts_at' => now()->subDay(), 'ends_at' => now()->addMonth()])->save();

    $category = new InvoiceCategory(['name' => 'SPP', 'prefix' => 'SPP', 'late_fee_mode' => 'none', 'status' => 'active', 'email_enabled' => true, 'reminder_days' => $days]);
    $category->branch_id = $branch->id;
    $category->save();

    return [$branch, $category];
}

function reminderInvoice(UserBranch $branch, InvoiceCategory $category, string $due, string $status = 'unpaid'): Invoice
{
    $invoice = new Invoice();
    $invoice->forceFill([
        'branch_id' => $branch->id, 'company_id' => $branch->company_id, 'category_id' => $category->id, 'source' => 'dashboard',
        'number' => 'SPP-'.Str::upper(Str::random(8)), 'token' => Str::random(48), 'description' => 'SPP Desember',
        'customer_name' => 'Budi', 'customer_email' => 'budi@example.test', 'amount' => 250000, 'due_date' => $due, 'status' => $status,
    ])->save();

    return $invoice;
}

it('mengirim pengingat sesudah jatuh tempo hanya untuk invoice yang belum dibayar, sekali per hari pengingat', function () {
    Mail::fake();
    [$branch, $category] = reminderSetup([1, 0, -3]);
    $overdue = reminderInvoice($branch, $category, today()->subDays(3)->toDateString());
    reminderInvoice($branch, $category, today()->subDays(3)->toDateString(), 'paid');
    reminderInvoice($branch, $category, today()->subDays(2)->toDateString()); // H+2: tidak diatur

    $this->artisan('invoices:remind')->assertSuccessful();
    $this->artisan('invoices:remind')->assertSuccessful(); // jalan dua kali tetap sekali kirim

    Mail::assertQueued(InvoiceMail::class, 1);
    expect(DB::table('invoice_reminder_logs')->where('invoice_id', $overdue->id)->value('days_before'))->toBe(-3);
});

it('kategori lama tanpa pengingat sesudah jatuh tempo tidak mengirim apa pun untuk invoice yang lewat', function () {
    Mail::fake();
    [$branch, $category] = reminderSetup([3, 1, 0]);
    reminderInvoice($branch, $category, today()->subDays(3)->toDateString());
    reminderInvoice($branch, $category, today()->addDay()->toDateString()); // H-1 tetap jalan

    $this->artisan('invoices:remind')->assertSuccessful();

    Mail::assertQueued(InvoiceMail::class, 1);
});

it('form kategori menyimpan pengingat sesudah jatuh tempo sebagai hari negatif', function () {
    [$branch, $category] = reminderSetup([3, 1, 0]);

    $this->actingAs($branch->user)->put(route('invoices.categories.update', $category), [
        'name' => 'SPP', 'prefix' => 'SPP', 'late_fee_mode' => 'none', 'late_fee_period' => 'day', 'status' => 'active',
        'email_enabled' => 1, 'reminder_days' => '3, 1, 0', 'reminder_after' => '1, 3, 7',
    ])->assertSessionHasNoErrors();

    expect($category->refresh()->reminder_days)->toBe([3, 1, 0, -1, -3, -7]);
});
