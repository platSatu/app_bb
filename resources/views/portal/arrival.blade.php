<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ $admin ? 'Setujui absen datang' : 'Absen datang' }} · {{ $session->branch?->name }}</title>
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 24px 16px;
            font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; color: #1f2937; background: #f3f4f6; }
        .card { width: 100%; max-width: 380px; background: #fff; border-radius: 20px; overflow: hidden; box-shadow: 0 10px 30px rgba(0, 0, 0, .08); }
        .head { padding: 20px 24px; background: #e25c5a; color: #fff; }
        .head small { display: block; opacity: .8; font-size: 13px; letter-spacing: .04em; text-transform: uppercase; }
        .head strong { display: block; font-size: 18px; margin-top: 4px; }
        .body { padding: 24px; }
        dl { margin: 0 0 16px; display: grid; grid-template-columns: auto 1fr; gap: 6px 12px; font-size: 14px; }
        dt { color: #6b7280; } dd { margin: 0; font-weight: 600; }
        p { margin: 0 0 12px; color: #6b7280; font-size: 14px; line-height: 1.5; }
        .note { padding: 12px; border-radius: 12px; font-size: 14px; line-height: 1.5; margin-bottom: 16px; }
        .ok { background: #e7f6ec; color: #1e6b3a; } .err { background: #fdeeee; color: #9b2c2c; } .info { background: #f3f4f6; color: #374151; }
        button { width: 100%; padding: 14px; border-radius: 12px; border: 1px solid #e25c5a; background: #e25c5a; color: #fff;
            font: inherit; font-size: 15px; font-weight: 600; cursor: pointer; }
        button.light { background: #fff; color: #c94442; border-color: #f5c2c1; margin-top: 12px; font-size: 14px; }
        button:disabled { opacity: .6; cursor: wait; }
    </style>
</head>
<body>
    <div class="card">
        <div class="head">
            <small>{{ $admin ? 'Persetujuan absen datang' : 'Absen datang pengajar' }}</small>
            <strong>{{ $session->branch?->name }}</strong>
        </div>
        <div class="body">
            <dl>
                <dt>Pengajar</dt><dd>{{ $session->teacher?->name }}</dd>
                <dt>Kelas</dt><dd>{{ $session->grade?->label() }}</dd>
                <dt>Jadwal</dt><dd>{{ $session->start_at->translatedFormat('l, d M') }} · {{ $session->timeRange() }}</dd>
                <dt>Ruang</dt><dd>{{ $session->room?->name }}</dd>
            </dl>

            @if (session('done'))
                <div class="note ok">{{ session('done') }}</div>
            @endif
            @if (session('error'))
                <div class="note err">{{ session('error') }}</div>
            @endif

            @if ($session->teacher_checked_in_at)
                <div class="note ok">Absen datang sudah tercatat pukul {{ $session->teacher_checked_in_at->format('H:i') }}.
                    {{ $session->status === 'scheduled' ? 'Daftar murid dikirim ke WhatsApp pengajar.' : '' }}</div>
            @elseif ($session->status !== 'scheduled')
                <div class="note info">Sesi ini sudah {{ mb_strtolower($session->statusLabel()) }}, absen datang tidak diperlukan lagi.</div>
            @elseif ($admin)
                <p>Pengajar tidak bisa mengirim lokasi untuk sesi ini. Setujui hanya kalau Anda yakin pengajar memang mengajar.
                    Di detail sesi akan tercatat <strong>"tanpa cek lokasi, disetujui admin"</strong>.</p>
                <form method="POST" action="{{ $approveUrl }}" onsubmit="this.querySelector('button').disabled = true">
                    @csrf
                    <button type="submit">Setujui absen datang</button>
                </form>
            @else
                @if ($canLocate)
                    <p>Pastikan Anda sudah berada di tempat les, GPS menyala, lalu tekan tombol di bawah.</p>
                    <form method="POST" action="{{ $locateUrl }}" id="locate-form">
                        @csrf
                        <input type="hidden" name="lat"><input type="hidden" name="lng"><input type="hidden" name="accuracy">
                        <button type="submit">📍 Kirim lokasi saya</button>
                    </form>
                    <div class="note err" id="locate-error" style="display: none; margin-top: 12px"></div>
                @else
                    <p>{{ $session->room?->is_online ? 'Kelas online: absen datang cukup balas "1" di WhatsApp saat mulai mengajar.' : 'Sesi sudah selesai, absen datang lewat lokasi sudah ditutup.' }}
                        Kalau Anda sudah mengajar, minta persetujuan admin.</p>
                @endif
                <form method="POST" action="{{ $askUrl }}" onsubmit="this.querySelector('button').disabled = true">
                    @csrf
                    <button type="submit" class="{{ $canLocate ? 'light' : '' }}">{{ $canLocate ? 'Lokasi bermasalah? Minta persetujuan admin' : 'Minta persetujuan admin' }}</button>
                </form>
            @endif
        </div>
    </div>

    @if (! $admin && $canLocate && ! $session->teacher_checked_in_at && $session->status === 'scheduled')
        <script>
            (function () {
                var form = document.getElementById('locate-form');
                var error = document.getElementById('locate-error');
                var button = form.querySelector('button');
                var fail = function (message) { error.textContent = message; error.style.display = 'block'; button.disabled = false; };

                form.addEventListener('submit', function (event) {
                    if (form.lat.value) { return; }
                    event.preventDefault();
                    if (!navigator.geolocation) { fail('HP ini tidak bisa membaca lokasi. Minta persetujuan admin ya.'); return; }
                    button.disabled = true;
                    error.style.display = 'none';
                    navigator.geolocation.getCurrentPosition(function (pos) {
                        form.lat.value = pos.coords.latitude;
                        form.lng.value = pos.coords.longitude;
                        form.accuracy.value = pos.coords.accuracy;
                        form.submit();
                    }, function () {
                        fail('Lokasi belum bisa dibaca. Izinkan akses lokasi untuk browser ini dan nyalakan GPS, lalu coba lagi.');
                    }, { enableHighAccuracy: true, timeout: 15000, maximumAge: 0 });
                });
            })();
        </script>
    @endif
</body>
</html>
