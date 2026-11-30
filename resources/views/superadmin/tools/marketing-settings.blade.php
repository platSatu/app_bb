@extends('layouts.dashboard')

@section('title', 'Pengaturan marketing')
@section('page-section', 'Marketing')

@php
    // Semua tautan menuju halaman pengaturan yang sudah ada; halaman ini tidak menyimpan apa pun.
    $groups = [
        [
            'title' => 'Agent 1 · Layani & sapa',
            'icon' => 'ri-customer-service-2-line',
            'desc' => 'Membalas chat WhatsApp, DM & komentar sosmed, lalu menyapa prospek satu per satu.',
            'links' => [
                ['Gaya bicara, pengetahuan & mode balas', 'Nama agent, arahan gaya, channel yang dibalas, catatan pengetahuan', 'superadmin.tools.inbox.agent.index', 'ri-chat-settings-line'],
                ['Jam & kuota sapa prospek', 'Nyala/mati, sapaan per hari, jam & hari menyapa, nomor yang sudah dihubungi', 'superadmin.tools.inbox.greet.index', 'ri-hand'],
                ['Sambungan Instagram, Facebook & YouTube', 'Webhook pesan & komentar (di bagian bawah halaman Percakapan)', 'superadmin.tools.inbox.index', 'ri-links-line'],
            ],
        ],
        [
            'title' => 'Agent 2 · Konten & riset',
            'icon' => 'ri-quill-pen-line',
            'desc' => 'Menyusun rencana konten, membuat media, riset mingguan, kata kunci SEO, artikel & banding kompetitor.',
            'links' => [
                ['Pilar, gaya & jam tayang konten', 'Topik utama, gaya bahasa, format, jam posting, model gambar/video', 'superadmin.tools.content.settings', 'ri-palette-line'],
                ['Jadwal & fokus riset', 'Riset otomatis mingguan, fokus riset, penyedia AI riset (juga untuk SEO & kompetitor)', 'superadmin.tools.content.research.index', 'ri-search-eye-line'],
                ['Akun sosmed untuk posting', 'Instagram, Facebook Page, TikTok & YouTube resmi bizbos', 'superadmin.tools.social.index', 'ri-share-line'],
            ],
        ],
        [
            'title' => 'Agent 3 · Cari pelanggan',
            'icon' => 'ri-radar-line',
            'desc' => 'Mencari tempat usaha baru setiap hari dan menyiapkan email penawaran.',
            'links' => [
                ['Kategori, kota & jadwal pencarian', 'Segmen usaha, kata kunci, kota, kuota harian, skor minimal', 'superadmin.tools.prospects.agent', 'ri-map-2-line'],
                ['Email penawaran', 'Akun email pengirim, batas kirim & template', 'superadmin.tools.email-blast.index', 'ri-mail-settings-line'],
            ],
        ],
        [
            'title' => 'Umum',
            'icon' => 'ri-settings-3-line',
            'desc' => 'Dipakai bersama oleh semua agent.',
            'links' => [
                ['Penyedia AI & API key', 'Classai Router untuk balas chat & konten; Anthropic untuk riset web', 'superadmin.ai.index', 'ri-cpu-line'],
                ['Nomor WhatsApp Official', 'Device & sambungan nomor bizbos (menu WhatsApp)', 'whatsapp.devices.index', 'ri-whatsapp-line'],
            ],
        ],
    ];
@endphp

@section('content')
    <div class="row g-3">
        @foreach ($groups as $group)
            <div class="col-lg-6">
                <div class="card h-100">
                    <div class="card-body">
                        <div class="d-flex align-items-center gap-2 mb-1">
                            <span class="d-inline-flex align-items-center justify-content-center rounded-circle bg-primary-subtle text-primary flex-shrink-0" style="width: 36px; height: 36px;">
                                <i class="{{ $group['icon'] }} fs-5"></i>
                            </span>
                            <h6 class="mb-0">{{ $group['title'] }}</h6>
                        </div>
                        <p class="small text-muted mb-2">{{ $group['desc'] }}</p>
                        <div class="list-group list-group-flush">
                            @foreach ($group['links'] as [$label, $hint, $route, $icon])
                                @if (\Illuminate\Support\Facades\Route::has($route))
                                    <a href="{{ route($route) }}" class="list-group-item list-group-item-action d-flex align-items-center gap-3 px-0">
                                        <i class="{{ $icon }} fs-5 text-muted"></i>
                                        <span class="flex-grow-1">
                                            <span class="d-block">{{ $label }}</span>
                                            <span class="d-block small text-muted">{{ $hint }}</span>
                                        </span>
                                        <i class="ri-arrow-right-s-line text-muted"></i>
                                    </a>
                                @endif
                            @endforeach
                        </div>
                    </div>
                </div>
            </div>
        @endforeach
    </div>
@endsection
