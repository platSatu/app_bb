@extends('layouts.dashboard')

@section('title', 'Progres '.$student->name)
@section('page-section', $isAdmin ? 'Superadmin' : 'Schedules')

@section('content')
    @include('schedule._tabs')

    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <div>
            <a href="{{ route($routes.'.students.index') }}" class="small text-muted"><i class="ri-arrow-left-line"></i> Murid</a>
            <h5 class="mb-0">Perkembangan {{ $student->name }}</h5>
            <div class="small text-muted">{{ $student->branch?->name }} · 12 bulan terakhir</div>
        </div>
    </div>

    @include('schedule.students._progress', ['showStudent' => false])
@endsection
