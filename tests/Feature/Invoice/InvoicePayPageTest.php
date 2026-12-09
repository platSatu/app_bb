<?php

use App\Models\BranchSubscription;
use App\Models\Invoice;
use App\Models\User;
use App\Models\UserBranch;
use App\Models\UserCompany;
use Illuminate\Support\Str;

/* Halaman bayar publik: menyebut untuk siapa & bayar apa, menampilkan batas berlaku, dan invoice PDF hanya untuk yang lunas. */

function payPageInvoice(array $extra = []): Invoice
{
    $owner = User::factory()->create();
    $company = tap((new UserCompany())->forceFill(['user_id' => $owner->id, 'name' => 'Kursus Musik Harmoni', 'slug' => 'harmoni-'.Str::lower(Str::random(5))]))->save();
    $branch = tap((new UserBranch())->forceFill(['user_id' => $owner->id, 'company_id' => $company->id, 'name' => 'Pusat', 'status' => 'active']))->save();
    (new BranchSubscription())->forceFill(['branch_id' => $branch->id, 'app_key' => 'invoices', 'starts_at' => now()->subDay(), 'ends_at' => now()->addMonth()])->save();

    $invoice = new Invoice();
    $invoice->forceFill([
        'branch_id' => $branch->id, 'company_id' => $branch->company_id, 'source' => 'dashboard',
        'number' => 'INV-'.Str::upper(Str::random(8)), 'token' => Str::random(48), 'description' => 'Klasik · D · Januari 2027',
        'customer_name' => 'Nathania', 'amount' => 400000, 'due_date' => today()->addMonth()->toDateString(), 'status' => 'unpaid', ...$extra,
    ])->save();

    return $invoice;
}

it('halaman bayar menyebut untuk siapa, bayar apa, dan sampai kapan link berlaku', function () {
    $invoice = payPageInvoice();

    $this->get(route('invoice.pay', $invoice->token))->assertOk()
        ->assertSee('Tagihan untuk')->assertSee('Nathania')->assertSee('Klasik · D · Januari 2027', false)
        ->assertSee('Berlaku sampai')->assertSee('Kursus Musik Harmoni')
        ->assertDontSee('Lewat tanggal jatuh tempo, link pembayaran ditutup.')
        ->assertDontSee('Unduh Invoice (PDF)');
});

it('invoice PDF hanya bisa diunduh setelah lunas', function () {
    $unpaid = payPageInvoice();
    $paid = payPageInvoice(['status' => 'paid', 'paid_amount' => 400000, 'paid_at' => now()]);

    $this->get(route('invoice.pay.pdf', $unpaid->token))->assertNotFound();
    $this->get(route('invoice.pay', $paid->token))->assertOk()->assertSee('Unduh Invoice (PDF)');
    $this->get(route('invoice.pay.pdf', $paid->token))->assertOk()->assertDownload('invoice-'.$paid->number.'.pdf');
});
