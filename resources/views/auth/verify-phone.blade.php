@extends('layouts.auth')

@section('title', 'Verifikasi WhatsApp')
@section('image', 'login_new.jpg')

@php
    // Nomor disamarkan di layar (mis. +62 812****7890); kodenya sendiri tidak pernah ditampilkan.
    $mask = fn (string $phone) => '+62 '.substr($phone, 2, 3).str_repeat('*', max(0, strlen($phone) - 9)).substr($phone, -4);
    $target = $pending['phone'] ?? $user->handphone;
@endphp

@section('content')
    <div class="mb-4">
        <h5 class="mb-2">Verifikasi nomor WhatsApp</h5>
        <p class="text-muted mb-0">
            @if ($pending)
                Kami sudah mengirim kode 6 digit ke WhatsApp <b>{{ $mask($pending['phone']) }}</b>. Masukkan kodenya di bawah ini.
            @else
                Masukkan nomor WhatsApp aktif Anda. Kami akan mengirim kode 6 digit untuk memastikan nomornya benar milik Anda.
            @endif
        </p>
    </div>

    @if (session('success'))
        <div class="alert alert-success">{{ session('success') }}</div>
    @endif
    @if (session('error'))
        <div class="alert alert-danger">{{ session('error') }}</div>
    @endif

    @if ($pending)
        <form method="POST" action="{{ route('phone.check') }}" class="mb-3" data-once>
            @csrf
            <input type="text" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" pattern="[0-9]{6}" required autofocus
                class="form-control form-control-lg text-center fw-semibold @error('code') is-invalid @enderror" style="letter-spacing: .5em" placeholder="••••••">
            @error('code') <div class="invalid-feedback d-block">{{ $message }}</div> @enderror
            <div class="small text-muted mt-2" data-countdown="{{ $pending['expires_in'] }}" data-done="Kode sudah kedaluwarsa. Minta kode baru di bawah ini.">
                Kode berlaku <b data-clock></b> lagi.
            </div>
            <button type="submit" class="btn btn-primary w-100 mt-3">Verifikasi</button>
        </form>
    @elseif ($errors->has('code'))
        <div class="alert alert-danger">{{ $errors->first('code') }}</div>
    @endif

    <form method="POST" action="{{ route('phone.send') }}" class="mb-3" data-once>
        @csrf
        @if ($target)
            <input type="hidden" name="handphone" value="{{ $target }}">
        @else
            <div class="input-group">
                <span class="input-group-text">+62</span>
                <input type="text" inputmode="numeric" name="handphone" maxlength="16" required autocomplete="tel-national" placeholder="81234567890"
                    value="{{ preg_replace('/^62/', '', (string) old('handphone')) }}" class="form-control @error('handphone') is-invalid @enderror">
            </div>
            <div class="form-text">Nomor WhatsApp aktif, tanpa angka 0 di depan.</div>
        @endif
        @error('handphone') <div class="text-danger fs-13 mt-1">{{ $message }}</div> @enderror
        <button type="submit" class="btn {{ $pending ? 'btn-light' : 'btn-primary' }} w-100 mt-2" data-resend="{{ $target ? $resendIn : 0 }}" data-label="{{ $target ? 'Kirim ulang kode' : 'Kirim kode' }}">
            {{ $target ? 'Kirim ulang kode' : 'Kirim kode' }}
        </button>
    </form>

    @if ($target)
        <details class="mb-3 small">
            <summary class="text-muted" style="cursor: pointer">Nomor salah? Ganti nomor WhatsApp</summary>
            <form method="POST" action="{{ route('phone.send') }}" class="mt-2" data-once>
                @csrf
                <div class="input-group input-group-sm">
                    <span class="input-group-text">+62</span>
                    <input type="text" inputmode="numeric" name="handphone" maxlength="16" required autocomplete="tel-national" placeholder="81234567890" class="form-control">
                    <button type="submit" class="btn btn-outline-primary" data-resend="{{ $resendIn }}" data-label="Kirim kode">Kirim kode</button>
                </div>
            </form>
        </details>
    @endif

    <form method="POST" action="{{ route('logout') }}">
        @csrf
        <button type="submit" class="btn btn-link text-muted w-100">Keluar</button>
    </form>
@endsection

@push('scripts')
    <script>
        (function () {
            // Hitung mundur ke jam target dari sisa detik server: tetap akurat walau tab ditinggal / HP terkunci.
            // Server tetap penentu: kirim ulang terlalu cepat & kode kedaluwarsa ditolak di sana.
            var fmt = function (s) { return Math.floor(s / 60) + ':' + String(s % 60).padStart(2, '0'); };
            var timers = [];

            document.querySelectorAll('[data-countdown]').forEach(function (el) {
                timers.push({ end: Date.now() + Number(el.dataset.countdown) * 1000, tick: function (left) {
                    if (left > 0) { el.querySelector('[data-clock]').textContent = fmt(left); }
                    else { el.textContent = el.dataset.done; el.classList.add('text-danger'); }
                } });
            });

            document.querySelectorAll('[data-resend]').forEach(function (btn) {
                timers.push({ end: Date.now() + Number(btn.dataset.resend) * 1000, tick: function (left) {
                    btn.disabled = left > 0;
                    btn.textContent = left > 0 ? btn.dataset.label + ' (' + fmt(left) + ')' : btn.dataset.label;
                } });
            });

            var run = function () {
                timers.forEach(function (t) { t.tick(Math.max(0, Math.ceil((t.end - Date.now()) / 1000))); });
            };
            run();
            setInterval(run, 250);

            // Cegah klik ganda (kode terkirim dua kali / verifikasi dobel).
            document.querySelectorAll('form[data-once]').forEach(function (form) {
                form.addEventListener('submit', function () {
                    form.querySelectorAll('button[type=submit]').forEach(function (b) { b.disabled = true; });
                });
            });
        })();
    </script>
@endpush
