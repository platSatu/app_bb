@extends('layouts.dashboard')

@section('page-section', 'Student')

@section('title', 'Perkembangan')

@section('content')
    <div class="pb-4">
        @include('portal._tabs', ['param' => 'anak'])

        @if (! $hasStudents)
            <div class="card"><div class="card-body">@include('portal._empty', ['icon' => 'ri-user-line', 'title' => 'Belum ada murid yang terhubung'])</div></div>
        @else
            @include('schedule.students._progress', ['showStudent' => count($tabs) > 1 && ! $active])
        @endif
    </div>
@endsection
