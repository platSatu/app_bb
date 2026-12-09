@extends('layouts.dashboard')

@section('title', 'Laporan Jadwal '.$month->translatedFormat('F Y'))
@section('page-section', $isAdmin ? 'Superadmin' : 'Schedules')

{{-- Arsip bulanan: siapa ikut kelas apa (tanggal masuk/keluar), kehadiran per tanggal, tagihan prorata & honor.
     Dikelompokkan pengajar › Grade › jadwal; tab pengajar menyaring tampilan & Excel. --}}
@php
    $codes = [
        \App\Models\ScheduleAttendance::STATUS_PRESENT => ['H', 'bg-success-subtle text-success'],
        \App\Models\ScheduleAttendance::STATUS_ABSENT => ['A', 'bg-danger-subtle text-danger'],
        \App\Models\ScheduleAttendance::STATUS_EXCUSED => ['I', 'bg-warning-subtle text-warning'],
        \App\Models\ScheduleAttendance::STATUS_PENDING => ['·', 'bg-light text-muted'],
    ];
    $rupiah = fn ($n) => 'Rp '.number_format($n, 0, ',', '.');
@endphp

@section('content')
    @include('schedule._tabs')

    <div class="card">
        <div class="card-body">
            <div class="d-flex flex-wrap align-items-center gap-3 mb-4">
                <form method="GET" class="d-flex align-items-center gap-2 me-auto">
                    <label for="month" class="text-muted small text-nowrap mb-0">Bulan</label>
                    <input type="month" id="month" name="month" class="form-control" style="width: 11rem" value="{{ $month->format('Y-m') }}" onchange="this.form.submit()">
                </form>
                <a href="{{ route($routes.'.routines.index', ['month' => $month->format('Y-m')]) }}" class="btn btn-outline-secondary"><i class="ri-arrow-left-line me-1"></i>Kembali ke jadwal</a>
                <a href="{{ route($routes.'.routines.recap', array_filter(['month' => $month->format('Y-m'), 'pengajar' => $active, 'export' => 1])) }}" class="btn btn-success"><i class="ri-file-excel-2-line me-1"></i>Unduh Excel{{ $active ? ' '.$tabs[$active] : '' }}</a>
            </div>

            <div class="d-flex flex-wrap align-items-center gap-3 small text-muted mb-2">
                <span><span class="badge bg-success-subtle text-success me-1">H</span>Hadir</span>
                <span><span class="badge bg-danger-subtle text-danger me-1">A</span>Alpa</span>
                <span><span class="badge bg-warning-subtle text-warning me-1">I</span>Izin</span>
                <span><span class="badge bg-light text-muted me-1">·</span>Belum diisi</span>
                <span><span class="me-1">–</span>Tidak ikut sesi ini</span>
            </div>
            <p class="small text-muted mb-4">Tagihan bulanan dihitung sesuai sesi yang diikuti: harga grade ÷ pertemuan sebulan × sesi diikuti (paling banyak harga sebulan). Kelas paket ditagih harga penuh di bulan paket dimulai. Tagihan dibuat dari menu Murid › Buat Tagihan.</p>

            @include('portal._tabs', ['param' => 'pengajar'])

            @php($sum = fn ($rows, $key) => $rows->sum(fn ($row) => $row['students']->sum($key)))
            @forelse ($groups as $teacherRows)
                @php($teacher = $teacherRows->first()->first()['routine']->teacher)
                <div class="d-flex flex-wrap justify-content-between align-items-end gap-2 border-bottom border-2 pb-2 mb-3 {{ $loop->first ? '' : 'mt-5' }}">
                    <h5 class="mb-0"><i class="ri-user-star-line text-primary me-1"></i>{{ $teacher?->name ?? 'Tanpa pengajar' }}</h5>
                    <div class="small text-muted text-end">
                        Honor <strong class="text-body">{{ $rupiah($sum($teacherRows->flatten(1), 'teacher_fee')) }}</strong> · Tagihan <strong class="text-body">{{ $rupiah($sum($teacherRows->flatten(1), 'charge')) }}</strong>
                    </div>
                </div>

                @foreach ($teacherRows as $gradeRows)
                <div class="border rounded-3 overflow-hidden mb-4">
                    <div class="d-flex flex-wrap justify-content-between gap-2 px-3 py-2 bg-light-subtle border-bottom">
                        <div class="fw-semibold">{{ $gradeRows->first()['routine']->grade?->label() }}</div>
                        <div class="small text-muted text-end">
                            {{ $gradeRows->flatMap(fn ($row) => $row['students']->pluck('student.id'))->unique()->count() }} murid · Honor {{ $rupiah($sum($gradeRows, 'teacher_fee')) }} · Tagihan {{ $rupiah($sum($gradeRows, 'charge')) }}
                        </div>
                    </div>
                @foreach ($gradeRows as $row)
                    @php($routine = $row['routine'])
                    <div class="d-flex flex-wrap align-items-center gap-2 px-3 pt-3 small">
                        <span class="fw-semibold"><i class="ri-time-line me-1"></i>{{ $routine->isPackage() ? $routine->patternLabel() : $routine->dayLabel() }} {{ $routine->timeRange() }}</span>
                        @if ($routine->isPackage())
                            <span class="badge bg-warning-subtle text-warning">Paket · {{ $routine->done_count }} dari {{ $routine->grade?->meetings_per_month }} pertemuan selesai</span>
                        @endif
                    </div>
                    <div class="table-responsive">
                        {{-- Lebar kolom tetap supaya kolom Murid s/d Honor sejajar di semua jadwal. --}}
                        <table class="table table-sm align-middle mb-0 text-nowrap small" style="table-layout: fixed; min-width: 760px">
                            <colgroup>
                                <col style="width: 18%"><col style="width: 15%">
                                @foreach ($row['sessions'] as $session) <col> @endforeach
                                <col style="width: 7%"><col style="width: 6%"><col style="width: 11%"><col style="width: 10%"><col style="width: 11%">
                            </colgroup>
                            <thead>
                                <tr>
                                    <th class="ps-3">Murid</th>
                                    <th>Masuk / Keluar</th>
                                    @foreach ($row['sessions'] as $session)
                                        <th class="text-center {{ $session->status === \App\Models\ScheduleSession::STATUS_CANCELLED ? 'text-decoration-line-through text-muted' : '' }}"
                                            title="{{ $session->status === \App\Models\ScheduleSession::STATUS_CANCELLED ? 'Dibatalkan' : '' }}">{{ $session->start_at->format('d/m') }}</th>
                                    @endforeach
                                    <th class="text-center">Diikuti</th>
                                    <th class="text-center">Hadir</th>
                                    <th class="text-end">Tagihan</th>
                                    <th class="text-center">Bayar</th>
                                    <th class="text-end pe-3">Honor</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($row['students'] as $s)
                                    <tr @class(['table-light text-muted' => $s['left_on']])>
                                        <td class="ps-3 text-truncate">{{ $s['student']->name }}</td>
                                        <td>
                                            {{ $s['joined_on'] ? \Carbon\Carbon::parse($s['joined_on'])->translatedFormat('d M') : 'awal' }}
                                            @if ($s['left_on']) – <span class="text-danger">keluar {{ \Carbon\Carbon::parse($s['left_on'])->translatedFormat('d M') }}</span> @endif
                                        </td>
                                        @foreach ($s['marks'] as $mark)
                                            <td class="text-center">
                                                @if ($mark)
                                                    @php([$code, $badge] = $codes[$mark->status] ?? ['?', 'bg-light'])
                                                    <span class="badge {{ $badge }}" title="{{ $mark->statusLabel() }}">{{ $code }}</span>
                                                @else
                                                    <span class="text-muted">–</span>
                                                @endif
                                            </td>
                                        @endforeach
                                        <td class="text-center">{{ $s['followed'] }}</td>
                                        <td class="text-center">{{ $s['present'] }}</td>
                                        <td class="text-end">{{ $rupiah($s['charge']) }}</td>
                                        <td class="text-center">
                                            @if ($s['bill'])
                                                <span class="badge {{ $s['bill'] === \App\Models\Invoice::STATUS_PAID ? 'bg-success-subtle text-success' : ($s['bill'] === \App\Models\Invoice::STATUS_UNPAID ? 'bg-warning-subtle text-warning' : 'bg-light text-muted') }}">{{ \App\Models\Invoice::STATUS_LABELS[$s['bill']] ?? $s['bill'] }}</span>
                                            @else
                                                <span class="text-muted small">Belum ditagih</span>
                                            @endif
                                        </td>
                                        <td class="text-end pe-3">{{ $rupiah($s['teacher_fee']) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endforeach
                </div>
                @endforeach
            @empty
                <div class="text-center text-muted py-5">Belum ada sesi di {{ $month->translatedFormat('F Y') }}.</div>
            @endforelse
        </div>
    </div>
@endsection
