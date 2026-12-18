{{-- Bagian sidebar per peran: muncul kalau akun terhubung sebagai pengajar, murid/orang tua, dan/atau punya tagihan. Daftarnya di App\Support\PortalMenu (dipakai juga aplikasi Android). --}}
@foreach (\App\Support\PortalMenu::sections(auth()->user()) as $section)
    <li class="pe-menu-title">{{ $section['label'] }}</li>
    @foreach ($section['items'] as [$route, $label, $icon])
        <li class="pe-slide">
            <a href="{{ route($route) }}" class="pe-nav-link {{ request()->routeIs($route.'*') ? 'active' : '' }}">
                <i class="{{ $icon }} pe-nav-icon"></i>
                <span class="pe-nav-content">{{ $label }}</span>
            </a>
        </li>
    @endforeach
@endforeach
