@extends('layouts.dashboard')

@section('page-section', 'Pengajar')

@section('title', 'Isi Progres')

@use('App\Models\ScheduleAttendance')

@php($counts = $attendances->countBy('status'))

@section('content')
    <div class="pb-4">
        <a href="{{ route('portal.progress', ['bulan' => $month->format('Y-m')]) }}" class="d-inline-block text-muted mb-3"><i class="ri-arrow-left-line"></i> Kembali</a>

        <div class="row g-3">
            <div class="col-lg-5">
                <div class="card mb-3">
                    <div class="card-body">
                        <h5 class="mb-1">{{ $student?->name }}</h5>
                        <div class="text-muted small mb-3">{{ $grade->label() }} · {{ $month->translatedFormat('F Y') }}</div>
                        <div class="d-flex flex-wrap gap-2">
                            <span class="badge bg-success-subtle text-success">Hadir {{ $counts[ScheduleAttendance::STATUS_PRESENT] ?? 0 }}</span>
                            <span class="badge bg-warning-subtle text-warning">Izin {{ $counts[ScheduleAttendance::STATUS_EXCUSED] ?? 0 }}</span>
                            <span class="badge bg-danger-subtle text-danger">Tidak hadir {{ $counts[ScheduleAttendance::STATUS_ABSENT] ?? 0 }}</span>
                            @if ($counts[ScheduleAttendance::STATUS_PENDING] ?? 0)
                                <span class="badge bg-light text-dark">Belum diabsen {{ $counts[ScheduleAttendance::STATUS_PENDING] }}</span>
                            @endif
                        </div>
                    </div>
                </div>
                <div class="card mb-0">
                    <div class="card-body">
                        <h6 class="mb-2">Catatan sesi bulan ini</h6>
                        @foreach ($attendances as $attendance)
                            <div class="d-flex gap-3 small py-1">
                                <span class="text-muted text-nowrap" style="width: 3.5rem">{{ $attendance->session->start_at->translatedFormat('d M') }}</span>
                                <span>{{ $attendance->notes ?: ($attendance->status === ScheduleAttendance::STATUS_PENDING ? '-' : $attendance->statusLabel()) }}</span>
                            </div>
                        @endforeach
                    </div>
                </div>
            </div>

            <div class="col-lg-7">
                <div class="card">
                    <div class="card-body">
                        @include('schedule.students._progress-form', [
                            'action' => route('portal.progress.save', ['grade' => $grade->id, 'student' => $student?->id]),
                            'hidden' => ['bulan' => $month->format('Y-m')],
                        ])
                    </div>
                </div>
            </div>
        </div>

        <h6 class="mt-4 mb-2">Riwayat {{ $student?->name }}</h6>
        @include('schedule.students._progress', ['groups' => $history, 'showStudent' => false])
    </div>
@endsection
