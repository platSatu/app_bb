@extends('layouts.dashboard')

@section('page-section', 'Pengajar')

@section('title', 'Progres Murid')

@section('content')
    <div class="pb-4">
        <div class="d-flex flex-wrap gap-2 mb-3">
            @foreach ($months as $option)
                <a href="{{ route('portal.progress', ['bulan' => $option->format('Y-m')]) }}" class="btn btn-sm rounded-pill {{ $option->equalTo($month) ? 'btn-primary' : 'btn-light' }}">
                    {{ $option->translatedFormat('F Y') }}
                </a>
            @endforeach
        </div>

        @php($total = $groups->flatten()->count())
        @php($done = $groups->flatten()->filter(fn ($a) => isset($filled[$a->student_id.'|'.$a->session->grade->category->subject_id]))->count())

        @if ($total)
            <div class="alert alert-light border d-flex flex-wrap justify-content-between gap-2 py-2">
                <span>Sudah diisi <strong>{{ $done }} dari {{ $total }}</strong> murid untuk {{ $month->translatedFormat('F Y') }}.</span>
                <span class="text-muted small">Isi di akhir bulan, paling lambat tanggal 5 bulan berikutnya.</span>
            </div>
        @endif

        @forelse ($groups as $subjectName => $rows)
            <div class="card">
                <div class="card-header"><h6 class="mb-0">{{ $subjectName }}</h6></div>
                <div class="list-group list-group-flush">
                    @foreach ($rows as $row)
                        @php($isFilled = isset($filled[$row->student_id.'|'.$row->session->grade->category->subject_id]))
                        <a href="{{ route('portal.progress.edit', ['subject' => $row->session->grade->category->subject_id, 'student' => $row->student_id, 'bulan' => $month->format('Y-m')]) }}"
                            class="list-group-item list-group-item-action d-flex justify-content-between align-items-center py-3">
                            <span>
                                <span class="fw-semibold">{{ $row->student?->name }}</span>
                                <span class="d-block small text-muted">{{ $row->session->grade->name }}</span>
                            </span>
                            <span class="badge {{ $isFilled ? 'bg-success-subtle text-success' : 'bg-warning-subtle text-warning' }}">{{ $isFilled ? 'Sudah diisi' : 'Belum diisi' }}</span>
                        </a>
                    @endforeach
                </div>
            </div>
        @empty
            <div class="card"><div class="card-body">
                @include('portal._empty', ['icon' => 'ri-line-chart-line', 'title' => 'Tidak ada murid untuk dinilai', 'text' => 'Muncul untuk murid yang Anda ajar bulan ini, di Bidang yang progresnya diaktifkan admin.'])
            </div></div>
        @endforelse
    </div>
@endsection
