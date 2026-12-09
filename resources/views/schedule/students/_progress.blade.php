{{--
    Riwayat progres murid per Bidang, dipakai admin (detail murid) & portal orang tua.
    $groups: ScheduleProgress::history(); $showStudent: tampilkan nama murid di judul (lebih dari satu anak).
--}}
@forelse ($groups as $reports)
    @php
        $subject = $reports->first()->subject;
        $aspects = $subject->progressAspects();
        $latest = $reports->first()->average();
        $previous = $reports->get(1)?->average();
    @endphp
    <div class="card">
        <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
            <div>
                <h6 class="mb-0">{{ $subject->name }}@if ($showStudent ?? false) · {{ $reports->first()->student?->name }}@endif</h6>
                <div class="small text-muted">{{ $subject->progressIsNumber() ? 'Nilai 0–100' : 'Skala: '.implode(' · ', $subject->progressLevels()) }}</div>
            </div>
            @if ($latest !== null)
                <div class="text-end">
                    <div class="fs-5 fw-semibold lh-1">{{ $latest }}%</div>
                    <div class="small {{ $previous === null ? 'text-muted' : ($latest >= $previous ? 'text-success' : 'text-danger') }}">
                        {{ $reports->first()->period->translatedFormat('F') }}{{ $previous === null ? '' : ($latest >= $previous ? ' ▲ ' : ' ▼ ').abs($latest - $previous).'%' }}
                    </div>
                </div>
            @endif
        </div>
        <div class="card-body">
            <div class="d-flex align-items-end gap-2 mb-3" style="height: 96px" aria-hidden="true">
                @foreach ($reports->reverse() as $report)
                    @php($avg = $report->average() ?? 0)
                    <div class="flex-fill text-center" style="max-width: 56px">
                        <div class="rounded-top mx-auto" style="width: 70%; height: {{ max(4, round($avg * 0.7)) }}px; background: var(--bs-primary); opacity: {{ $loop->last ? 1 : 0.45 }}"></div>
                        <div class="small text-muted mt-1">{{ $report->period->translatedFormat('M') }}</div>
                    </div>
                @endforeach
            </div>

            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead>
                        <tr class="small text-muted">
                            <th>Bulan</th>
                            @foreach ($aspects as $name) <th>{{ $name }}</th> @endforeach
                            <th>Rata-rata</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($reports as $report)
                            <tr>
                                <td class="text-nowrap">{{ $report->period->translatedFormat('M Y') }}</td>
                                @foreach ($aspects as $key => $name)
                                    <td class="small">{{ $subject->progressLabel($report->scores[$key] ?? null) }}</td>
                                @endforeach
                                <td class="fw-semibold">{{ $report->average() !== null ? $report->average().'%' : '-' }}</td>
                            </tr>
                            @if ($report->summary)
                                <tr>
                                    <td colspan="{{ count($aspects) + 2 }}" class="small text-muted border-top-0 pt-0">
                                        <i class="ri-chat-quote-line"></i> {{ $report->summary }}{{ $report->teacher ? ' — '.$report->teacher->name : '' }}
                                    </td>
                                </tr>
                            @endif
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    </div>
@empty
    <div class="card">
        <div class="card-body">
            @include('portal._empty', ['icon' => 'ri-line-chart-line', 'title' => 'Belum ada progres', 'text' => 'Progres muncul setelah pengajar mengisi nilai di akhir bulan.'])
        </div>
    </div>
@endforelse
