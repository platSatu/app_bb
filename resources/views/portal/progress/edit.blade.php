@extends('layouts.dashboard')

@section('page-section', 'Pengajar')

@section('title', 'Isi Progres')

@use('App\Models\ScheduleAttendance')

@php
    $counts = $attendances->countBy('status');
    $levels = $subject->progressLevels();
    $hints = $subject->progressHints();
@endphp

@section('content')
    <div class="pb-4">
        <a href="{{ route('portal.progress', ['bulan' => $month->format('Y-m')]) }}" class="d-inline-block text-muted mb-3"><i class="ri-arrow-left-line"></i> Kembali</a>

        <div class="row g-3">
            <div class="col-lg-5">
                <div class="card mb-3">
                    <div class="card-body">
                        <h5 class="mb-1">{{ $student?->name }}</h5>
                        <div class="text-muted small mb-3">{{ $subject->name }} · {{ $attendances->first()->session->grade?->name }} · {{ $month->translatedFormat('F Y') }}</div>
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
                <div class="card mb-0">
                    <div class="card-body">
                        <form method="POST" action="{{ route('portal.progress.save', ['subject' => $subject->id, 'student' => $student?->id]) }}">
                            @csrf
                            @method('PUT')
                            <input type="hidden" name="bulan" value="{{ $month->format('Y-m') }}">

                            @foreach ($subject->progressAspects() as $key => $name)
                                @php($current = old('scores.'.$key, $report?->scores[$key] ?? null))
                                <div class="mb-3">
                                    <label class="form-label fw-semibold mb-1" for="score-{{ $key }}">{{ $name }}</label>
                                    @isset($hints[$key]) <div class="small text-muted mb-1">{{ $hints[$key] }}</div> @endisset
                                    @if ($subject->progressIsNumber())
                                        <input type="number" id="score-{{ $key }}" name="scores[{{ $key }}]" min="0" max="100" step="1" inputmode="numeric" class="form-control" value="{{ $current }}" required>
                                    @else
                                        <div class="d-flex flex-wrap gap-2" role="radiogroup" aria-label="{{ $name }}">
                                            @foreach ($levels as $value => $label)
                                                <input type="radio" class="btn-check" name="scores[{{ $key }}]" value="{{ $value }}" id="score-{{ $key }}-{{ $value }}" @checked((string) $current === (string) $value) required>
                                                <label class="btn btn-outline-primary" for="score-{{ $key }}-{{ $value }}">{{ $label }}</label>
                                            @endforeach
                                        </div>
                                    @endif
                                    @error('scores.'.$key) <div class="small text-danger mt-1">{{ $message }}</div> @enderror
                                </div>
                            @endforeach

                            <label class="form-label fw-semibold mb-1" for="summary">Kesimpulan singkat</label>
                            <input type="text" id="summary" name="summary" maxlength="255" class="form-control" value="{{ old('summary', $report?->summary) }}"
                                placeholder="Satu kalimat untuk orang tua, mis. kemajuan bagus, perlu latihan di rumah">

                            <button type="submit" class="btn btn-primary w-100 mt-4">Simpan Progres</button>
                            @if ($subject->progress['parent'] ?? false)
                                <div class="small text-muted text-center mt-2">Nilai & kesimpulan terlihat oleh orang tua di portal.</div>
                            @endif
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection
