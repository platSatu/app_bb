@extends('layouts.dashboard')

@section('title', $guide->title)

@push('styles')
    <style>
        .guide-body { font-size: 1rem; line-height: 1.75; max-width: 780px; }
        .guide-body h2, .guide-body h3 { margin: 1.75rem 0 .75rem; font-weight: 600; }
        .guide-body img { max-width: 100%; height: auto; border-radius: .5rem; border: 1px solid var(--bs-border-color, #dee2e6); margin: .5rem 0 1rem; }
        .guide-body ol, .guide-body ul { padding-left: 1.25rem; }
        .guide-body li { margin-bottom: .4rem; }
        .guide-body blockquote { border-left: 4px solid var(--bs-primary); background: var(--bs-tertiary-bg, #f8f9fa); padding: .75rem 1rem; border-radius: .375rem; }
        .guide-body blockquote p:last-child { margin-bottom: 0; }
    </style>
@endpush

@section('content')
    <a href="{{ route('guides.index') }}" class="d-inline-block mb-3 text-muted"><i class="ri-arrow-left-line"></i> Semua panduan</a>

    <div class="card">
        <div class="card-body p-4 p-lg-5">
            <h3 class="mb-4">{{ $guide->title }}</h3>
            <div class="guide-body">{!! $body !!}</div>
        </div>
    </div>

    <div class="d-flex flex-wrap justify-content-between gap-2">
        @if ($previous)
            <a href="{{ route('guides.show', $previous->slug) }}" class="btn btn-outline-secondary"><i class="ri-arrow-left-line"></i> {{ $previous->title }}</a>
        @else
            <span></span>
        @endif
        @if ($next)
            <a href="{{ route('guides.show', $next->slug) }}" class="btn btn-primary">{{ $next->title }} <i class="ri-arrow-right-line"></i></a>
        @endif
    </div>
@endsection
