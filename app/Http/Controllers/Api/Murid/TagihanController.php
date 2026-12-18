<?php

namespace App\Http\Controllers\Api\Murid;

use App\Models\Invoice;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Tagihan les dari menu Murid › Buat Tagihan. Invoice itu bertanda external_id "jadwal:{id murid}:…"
 * (ScheduleBillingService::key), jadi hanya tagihan milik murid ini yang tampil. Invoice manual tidak terhubung ke murid.
 * Belum lunas tampil lebih dulu; tombol bayar memakai halaman bayar invoice yang sudah ada.
 */
class TagihanController extends BaseController
{
    public function __invoke(Request $request): JsonResponse
    {
        $students = $this->myStudents($request);
        $ids = $this->pick($request, $students);

        $invoices = self::query($students->whereIn('id', $ids))
            ->with('category')
            ->orderByRaw('status = ? desc', [Invoice::STATUS_UNPAID])
            ->orderByDesc('created_at')
            ->paginate(20);

        return $this->page($invoices, fn (Invoice $invoice) => self::invoice($invoice, $students));
    }

    /** Invoice les (bukan yang dibatalkan) milik murid-murid ini, masing-masing di branch-nya sendiri. */
    public static function query(Collection $students): Builder
    {
        return Invoice::where('source', Invoice::SOURCE_SCHEDULE)
            ->where('status', '!=', Invoice::STATUS_CANCELLED)
            ->where(function (Builder $query) use ($students) {
                $query->whereRaw('1 = 0');

                foreach ($students as $student) {
                    $query->orWhere(fn (Builder $q) => $q->where('branch_id', $student->branch_id)->where('external_id', 'like', 'jadwal:'.$student->getKey().':%'));
                }
            });
    }

    private static function invoice(Invoice $invoice, Collection $students): array
    {
        $studentId = explode(':', (string) $invoice->external_id)[1] ?? null;
        $payable = $invoice->isUnpaid() && ! $invoice->isPastDueClosed();

        return [
            'id' => $invoice->getKey(),
            'number' => $invoice->number,
            'description' => $invoice->description,
            'student' => ['id' => $studentId, 'name' => $students->firstWhere('id', $studentId)?->name],
            'amount' => $invoice->amount,
            'late_fee' => $invoice->currentLateFee(),
            'total' => $invoice->isPaid() ? $invoice->paid_amount : $invoice->totalDue(),
            'status' => $invoice->status,
            'status_label' => $invoice->statusLabel(),
            'is_overdue' => $invoice->isOverdue(),
            'due_date' => $invoice->due_date?->toDateString(),
            'paid_at' => $invoice->paid_at?->toIso8601String(),
            'pay_url' => $payable ? $invoice->payUrl() : null,
        ];
    }
}
