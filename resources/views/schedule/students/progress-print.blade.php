{{--
    Raport progres siap cetak (A4), dipakai admin & portal murid / orang tua lewat ?cetak=1.
    $groups: ScheduleProgress::history() (biasanya satu Grade). Satu Grade satu halaman.
--}}
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Raport Perkembangan</title>
    <style>
        @page { size: A4; margin: 16mm; }
        * { box-sizing: border-box; }
        body { margin: 0; font-family: Arial, Helvetica, sans-serif; color: #1f2937; font-size: 12pt; background: #f3f4f6; }
        .sheet { background: #fff; max-width: 210mm; margin: 16px auto; padding: 16mm; }
        .head { display: flex; justify-content: space-between; align-items: flex-end; border-bottom: 3px solid #e11d48; padding-bottom: 10px; margin-bottom: 16px; }
        h1 { font-size: 18pt; margin: 0; } h2 { font-size: 13pt; margin: 18px 0 8px; }
        .muted { color: #6b7280; font-size: 10pt; }
        .info { display: grid; grid-template-columns: 1fr 1fr; gap: 6px 24px; margin-bottom: 8px; }
        .chart { display: flex; align-items: flex-end; gap: 10px; height: 120px; border-bottom: 1px solid #d1d5db; padding: 0 4px; }
        .bar { flex: 1; max-width: 48px; text-align: center; font-size: 9pt; }
        .bar div { background: #e11d48; border-radius: 3px 3px 0 0; margin: 0 auto 2px; width: 70%; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        .labels { display: flex; gap: 10px; padding: 4px 4px 0; } .labels span { flex: 1; max-width: 48px; text-align: center; font-size: 9pt; color: #6b7280; }
        table { width: 100%; border-collapse: collapse; font-size: 11pt; }
        th, td { border-bottom: 1px solid #e5e7eb; padding: 6px 8px; text-align: left; vertical-align: top; }
        th { background: #fff1f2; color: #9f1239; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        .note { color: #4b5563; font-size: 10pt; }
        .sign { display: grid; grid-template-columns: 1fr 1fr; gap: 24px; text-align: center; margin-top: 40px; }
        .sign div { padding-top: 60px; }
        .toolbar { text-align: center; margin: 16px; }
        .toolbar button { background: #e11d48; color: #fff; border: 0; border-radius: 8px; padding: 10px 20px; font-size: 12pt; cursor: pointer; }
        .page + .page { page-break-before: always; }
        @media print { body { background: #fff; } .sheet { margin: 0; padding: 0; max-width: none; } .toolbar { display: none; } }
    </style>
</head>
<body>
    <div class="toolbar"><button type="button" onclick="window.print()">Cetak / Simpan PDF</button></div>

    @forelse ($groups as $reports)
        @php
            $first = $reports->first();
            $grade = $first->grade;
            $aspects = $grade->progressAspects();
            $averages = $reports->map->average()->filter(fn ($v) => $v !== null);
        @endphp
        <div class="sheet page">
            <div class="head">
                <div>
                    <div class="muted">Raport Perkembangan</div>
                    <h1>{{ $first->student?->branch?->name }}</h1>
                </div>
                <div class="muted">Dicetak {{ now()->translatedFormat('d F Y') }}</div>
            </div>

            <div class="info">
                <div><span class="muted">Nama murid</span><br><strong>{{ $first->student?->name }}</strong></div>
                <div><span class="muted">Level</span><br><strong>{{ $grade->label() }}</strong></div>
                <div><span class="muted">Periode</span><br><strong>{{ $reports->last()->period->translatedFormat('F Y') }} – {{ $first->period->translatedFormat('F Y') }}</strong></div>
                <div><span class="muted">Rata-rata</span><br><strong>{{ $averages->isEmpty() ? '-' : round($averages->avg()).'%' }}</strong></div>
            </div>

            <h2>Grafik rata-rata per bulan</h2>
            <div class="chart">
                @foreach ($reports->reverse() as $report)
                    <div class="bar">{{ $report->average() ?? 0 }}%<div style="height: {{ max(2, round(($report->average() ?? 0) * 0.95)) }}px"></div></div>
                @endforeach
            </div>
            <div class="labels">@foreach ($reports->reverse() as $report)<span>{{ $report->period->translatedFormat('M') }}</span>@endforeach</div>

            <h2>Nilai per aspek</h2>
            <table>
                <thead><tr><th>Bulan</th>@foreach ($aspects as $name)<th>{{ $name }}</th>@endforeach</tr></thead>
                <tbody>
                    @foreach ($reports as $report)
                        <tr>
                            <td>{{ $report->period->translatedFormat('M Y') }}</td>
                            @foreach ($aspects as $key => $name)<td>{{ $grade->progressLabel($report->scores[$key] ?? null) }}</td>@endforeach
                        </tr>
                        @if ($report->summary)
                            <tr><td colspan="{{ count($aspects) + 1 }}" class="note">{{ $report->summary }}{{ $report->teacher ? ' — '.$report->teacher->name : '' }}</td></tr>
                        @endif
                    @endforeach
                </tbody>
            </table>
            <p class="note">Skala: {{ $grade->progressIsNumber() ? 'angka 0–100' : collect($grade->progressLevels())->map(fn ($label, $value) => $value.' '.$label)->join(' · ') }}</p>

            <div class="sign">
                <div>Pengajar<br><br>{{ $first->teacher?->name ?? '(....................)' }}</div>
                <div>Admin / Kepala Kursus<br><br>(....................)</div>
            </div>
        </div>
    @empty
        <div class="sheet"><p>Belum ada progres untuk dicetak.</p></div>
    @endforelse
</body>
</html>
