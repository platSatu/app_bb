{{-- Tab menu Konten (Tools). $active: create | list | settings | research | seo | social --}}
@php
    $tabs = [
        'create' => ['superadmin.tools.content.create', 'ri-add-circle-line', 'Posting Baru'],
        'list' => ['superadmin.tools.content.index', 'ri-calendar-schedule-line', 'Konten'],
        'settings' => ['superadmin.tools.content.settings', 'ri-robot-2-line', 'Buat Rencana & Pengaturan'],
        'research' => ['superadmin.tools.content.research.index', 'ri-search-eye-line', 'Riset'],
        'seo' => ['superadmin.tools.content.seo.index', 'ri-line-chart-line', 'SEO & Kompetitor'],
        'social' => ['superadmin.tools.social.index', 'ri-share-line', 'Akun Sosmed'],
    ];
@endphp
<ul class="nav nav-tabs mb-3">
    @foreach ($tabs as $key => [$route, $icon, $label])
        <li class="nav-item"><a class="nav-link {{ $active === $key ? 'active' : '' }} {{ $key === 'create' && $active !== $key ? 'text-primary fw-semibold' : '' }}" href="{{ route($route) }}"><i class="{{ $icon }} me-1"></i>{{ $label }}</a></li>
    @endforeach
</ul>
