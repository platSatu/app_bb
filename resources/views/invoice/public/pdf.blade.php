@php
    /* Invoice PDF (dompdf) untuk invoice yang sudah lunas: diunduh dari halaman bayar /pay/{token}/pdf. CSS sederhana, tanpa font luar. */
    $rp = fn ($v) => 'Rp '.number_format((int) $v, 0, ',', '.');
    $company = $invoice->company;
    $branch = $invoice->branch;
    $lateFee = (int) $invoice->late_fee;
    $contact = collect([$branch?->address, $branch?->city, $company?->handphone ?: $company?->phone ?: $branch?->handphone, $company?->email])->filter()->implode(' · ');
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Invoice {{ $invoice->number }}</title>
    <style>
        @page { margin: 0; }
        body { margin: 0; font-family: DejaVu Sans, sans-serif; font-size: 11px; color: #1f1235; }
        .band { height: 8px; background: #e11d48; }
        .page { padding: 34px 44px 30px; }
        table { width: 100%; border-collapse: collapse; }
        .muted { color: #6b6478; }
        .brand td { vertical-align: top; }
        .logo { height: 46px; max-width: 150px; }
        .mark { display: inline-block; width: 44px; height: 44px; line-height: 44px; text-align: center; color: #fff; font-size: 20px; font-weight: bold; background: #e11d48; border-radius: 10px; }
        .company { font-size: 16px; font-weight: bold; margin: 6px 0 2px; }
        .title { text-align: right; }
        .title h1 { margin: 0; font-size: 26px; letter-spacing: 2px; color: #e11d48; }
        .title .no { font-size: 12px; font-weight: bold; margin-top: 2px; }
        .paid { display: inline-block; margin-top: 8px; padding: 4px 12px; border: 2px solid #059669; color: #059669; font-weight: bold; font-size: 12px; letter-spacing: 2px; border-radius: 6px; }
        .meta { margin-top: 26px; }
        .meta td { vertical-align: top; width: 50%; }
        .box { background: #fff4f6; border-radius: 10px; padding: 12px 14px; }
        .label { font-size: 9.5px; text-transform: uppercase; letter-spacing: 1px; color: #be123c; font-weight: bold; margin-bottom: 4px; }
        .dates td { padding: 2px 0; }
        .dates td:last-child { text-align: right; font-weight: bold; }
        .items { margin-top: 24px; }
        .items th { background: #1f1235; color: #fff; text-align: left; padding: 9px 12px; font-size: 10px; text-transform: uppercase; letter-spacing: 1px; }
        .items th.r, .items td.r { text-align: right; }
        .items td { padding: 11px 12px; border-bottom: 1px solid #f6e3e7; }
        .sum { margin-top: 10px; }
        .sum td { padding: 5px 12px; }
        .sum .total td { font-size: 14px; font-weight: bold; background: #fff1f3; color: #be123c; padding: 10px 12px; }
        .note { margin-top: 28px; padding: 12px 14px; border-left: 3px solid #059669; background: #ecfdf5; }
        .foot { margin-top: 34px; font-size: 9.5px; text-align: center; color: #a39cae; }
    </style>
</head>
<body>
<div class="band"></div>
<div class="page">
    <table class="brand">
        <tr>
            <td>
                @if ($logo)
                    <img src="{{ $logo }}" class="logo" alt="">
                @else
                    <span class="mark">{{ mb_strtoupper(mb_substr($company?->name ?? 'B', 0, 1)) }}</span>
                @endif
                <div class="company">{{ $company?->name ?? 'bizbos' }}</div>
                @if ($contact) <div class="muted">{{ $contact }}</div> @endif
            </td>
            <td class="title">
                <h1>INVOICE</h1>
                <div class="no">{{ $invoice->number }}</div>
                <div class="paid">LUNAS</div>
            </td>
        </tr>
    </table>

    <table class="meta">
        <tr>
            <td style="padding-right: 10px">
                <div class="box">
                    <div class="label">Ditagihkan kepada</div>
                    <div style="font-size: 13px; font-weight: bold">{{ $invoice->customer_name }}</div>
                    @if ($invoice->customer_phone) <div class="muted">{{ $invoice->customer_phone }}</div> @endif
                    @if ($invoice->customer_email) <div class="muted">{{ $invoice->customer_email }}</div> @endif
                </div>
            </td>
            <td style="padding-left: 10px">
                <div class="box">
                    <div class="label">Rincian</div>
                    <table class="dates">
                        <tr><td class="muted">Tanggal terbit</td><td>{{ $invoice->created_at->translatedFormat('d M Y') }}</td></tr>
                        @if ($invoice->due_date) <tr><td class="muted">Jatuh tempo</td><td>{{ $invoice->due_date->translatedFormat('d M Y') }}</td></tr> @endif
                        <tr><td class="muted">Dibayar</td><td>{{ $invoice->paid_at?->translatedFormat('d M Y, H.i') }}</td></tr>
                    </table>
                </div>
            </td>
        </tr>
    </table>

    <table class="items">
        <thead><tr><th>Deskripsi</th><th class="r" style="width: 32%">Jumlah</th></tr></thead>
        <tbody>
            <tr><td>{{ $invoice->description }}</td><td class="r">{{ $rp($invoice->amount) }}</td></tr>
            @if ($lateFee > 0)
                <tr><td>Denda keterlambatan</td><td class="r">{{ $rp($lateFee) }}</td></tr>
            @endif
        </tbody>
    </table>

    <table class="sum">
        <tr><td style="width: 68%"></td><td class="muted">Subtotal</td><td style="text-align: right">{{ $rp($invoice->amount + $lateFee) }}</td></tr>
        <tr class="total"><td style="background: transparent"></td><td>Total dibayar</td><td style="text-align: right">{{ $rp($invoice->paid_amount) }}</td></tr>
    </table>

    <div class="note">
        <b>Terima kasih!</b> Pembayaran telah diterima pada {{ $invoice->paid_at?->translatedFormat('d F Y, H.i') }}.
        Simpan invoice ini sebagai bukti pembayaran yang sah.
    </div>

    <div class="foot">Invoice ini dibuat otomatis dan sah tanpa tanda tangan · Diproses oleh bizbos &amp; Duitku</div>
</div>
</body>
</html>
