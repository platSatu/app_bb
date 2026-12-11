@extends('layouts.dashboard')

@section('title', 'Panduan & Tutorial')

@section('content')
    <div class="d-flex flex-wrap align-items-end justify-content-between gap-3 mb-3">
        <div>
            <h4 class="mb-1"><i class="ri-book-open-line text-primary me-1"></i> Panduan & Tutorial</h4>
            <p class="text-muted mb-0">Langkah demi langkah memakai {{ config('app.name') }}, dari daftar sampai semua berjalan otomatis.</p>
        </div>
        <form method="GET" class="d-flex gap-2" style="max-width: 360px; width: 100%;">
            <input type="search" name="q" value="{{ $search }}" class="form-control" placeholder="Cari panduan, mis. jadwal, tagihan…">
            <button class="btn btn-primary" type="submit" aria-label="Cari"><i class="ri-search-line"></i></button>
        </form>
    </div>

    @if ($guides->isEmpty())
        <div class="card"><div class="card-body text-center text-muted py-5">
            {{ $search !== '' ? 'Panduan untuk "'.$search.'" belum ada.' : 'Panduan sedang disiapkan.' }}
            Butuh bantuan sekarang? Hubungi tim kami lewat live chat atau WhatsApp.
        </div></div>
    @else
        <div class="row g-3">
            @foreach ($guides as $guide)
                <div class="col-12 col-md-6 col-xl-4">
                    <a href="{{ route('guides.show', $guide->slug) }}" class="card h-100 text-body text-decoration-none mb-0">
                        @if ($guide->images_url)
                            <img src="{{ $guide->images_url }}" class="card-img-top" alt="" loading="lazy" style="aspect-ratio: 16 / 9; object-fit: cover;">
                        @endif
                        <div class="card-body">
                            <h6 class="mb-2">{{ $guide->title }}</h6>
                            <p class="text-muted small mb-0">{{ \Illuminate\Support\Str::limit(trim(preg_replace('/[#*_`>\[\]\(\)!-]+/', ' ', strip_tags((string) $guide->description))), 140) }}</p>
                        </div>
                    </a>
                </div>
            @endforeach
        </div>
    @endif
@endsection
