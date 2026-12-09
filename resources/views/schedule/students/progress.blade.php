@extends('layouts.dashboard')

@section('title', 'Progres '.$student->name)
@section('page-section', $isAdmin ? 'Superadmin' : 'Schedules')

@section('content')
    @include('schedule._tabs')

    <div class="mb-3">
        <a href="{{ route($routes.'.students.index') }}" class="small text-muted"><i class="ri-arrow-left-line"></i> Murid</a>
        <h5 class="mb-0">Perkembangan {{ $student->name }}</h5>
        <div class="small text-muted">{{ $student->branch?->name }} · 12 bulan terakhir</div>
    </div>

    @if ($canManage)
        <div class="card">
            <div class="card-header"><h6 class="mb-0">Isi / ubah nilai</h6></div>
            <div class="card-body">
                @if ($grades->isEmpty())
                    <div class="text-muted small">Murid ini belum ikut Grade yang progresnya aktif. Aktifkan lewat menu Grade › Edit › Progres &amp; raport murid.</div>
                @else
                    <form method="GET" class="row g-2 align-items-end mb-3">
                        <div class="col-md-6">
                            <label for="grade" class="form-label small mb-1">Grade</label>
                            <select id="grade" name="grade" class="form-select" onchange="this.form.submit()">
                                <option value="">-- Pilih Grade --</option>
                                @foreach ($grades as $option)
                                    <option value="{{ $option->id }}" @selected($grade?->id === $option->id)>{{ $option->label() }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label for="bulan" class="form-label small mb-1">Bulan</label>
                            <select id="bulan" name="bulan" class="form-select" onchange="this.form.submit()">
                                @foreach ($months as $option)
                                    <option value="{{ $option->format('Y-m') }}" @selected($option->equalTo($month))>{{ $option->translatedFormat('F Y') }}</option>
                                @endforeach
                            </select>
                        </div>
                        <noscript><div class="col-md-2"><button class="btn btn-light w-100">Tampilkan</button></div></noscript>
                    </form>

                    @if ($grade)
                        @include('schedule.students._progress-form', [
                            'action' => route($routes.'.students.progress.save', $student),
                            'hidden' => ['grade' => $grade->id, 'bulan' => $month->format('Y-m')],
                        ])
                    @endif
                @endif
            </div>
        </div>
    @endif

    @include('schedule.students._progress', ['showStudent' => false])
@endsection
