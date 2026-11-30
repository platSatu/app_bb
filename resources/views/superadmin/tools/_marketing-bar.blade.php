{{--
    Bar alur marketing di atas halaman Tools superadmin (hanya tampilan, dibaca dari App\Support\MarketingPulse):
    langkah Cari → Pilih → Sapa → Ngobrol → Deal + status 3 agent. Tidak menjalankan apa pun.
--}}
@php
    $pulse = \App\Support\MarketingPulse::snapshot();
    $stateStyle = [
        'working' => ['bg-success', 'text-success', 'Bekerja'],
        'on' => ['bg-primary', 'text-primary', 'Siaga'],
        'problem' => ['bg-warning', 'text-warning-emphasis', 'Perlu dicek'],
        'off' => ['bg-secondary', 'text-secondary', 'Mati'],
    ];
    $ago = function ($value) {
        try {
            return $value ? \Illuminate\Support\Carbon::parse($value)->locale('id')->diffForHumans() : null;
        } catch (\Throwable) {
            return null;
        }
    };
@endphp

<div class="mkt-bar mb-3">
    {{-- Langkah --}}
    @if (! empty($pulse['steps']))
        <div class="mkt-steps d-flex flex-wrap align-items-stretch gap-1 mb-2" role="navigation" aria-label="Alur marketing">
            @foreach ($pulse['steps'] as $key => $step)
                @php
                    $current = $step['active'] && request()->routeIs($step['active']);
                @endphp
                <a href="{{ route($step['route']) }}" class="mkt-step {{ $current ? 'is-current' : '' }}" title="{{ $step['hint'] }}">
                    <span class="mkt-step-num">{{ $loop->iteration }}</span>
                    <span class="mkt-step-body">
                        <span class="mkt-step-label"><i class="{{ $step['icon'] }}"></i> {{ $step['label'] }}</span>
                        <span class="mkt-step-count">{{ number_format($step['count'], 0, ',', '.') }} <small>{{ $step['hint'] }}</small></span>
                    </span>
                </a>
                @unless ($loop->last)
                    <i class="ri-arrow-right-s-line mkt-step-arrow align-self-center"></i>
                @endunless
            @endforeach
        </div>
    @endif

    {{-- Status agent --}}
    <div class="row g-2">
        @foreach ($pulse['agents'] as $agent)
            @php
                [$dot, $text, $word] = $stateStyle[$agent['state']] ?? $stateStyle['off'];
                $last = $ago($agent['last'] ?? null);
            @endphp
            <div class="col-md-4">
                <a href="{{ $agent['route'] ? route($agent['route']) : '#' }}" class="mkt-agent d-block h-100 {{ $agent['state'] === 'off' ? 'is-off' : '' }}" title="Buka pengaturan {{ $agent['name'] }}">
                    <div class="d-flex align-items-center gap-2">
                        <i class="{{ $agent['icon'] }} fs-5 {{ $text }}"></i>
                        <span class="fw-semibold small text-body">{{ $agent['name'] }}</span>
                        <span class="ms-auto d-inline-flex align-items-center gap-1 small {{ $text }}">
                            <span class="mkt-dot {{ $dot }} {{ $agent['state'] === 'working' ? 'is-pulse' : '' }}"></span>{{ $word }}
                        </span>
                    </div>
                    <div class="small text-body mt-1">{{ $agent['status'] }}</div>
                    @foreach ($agent['lines'] as $line)
                        <div class="small text-muted text-truncate" title="{{ $line }}">{{ $line }}</div>
                    @endforeach
                    @if ($last)
                        <div class="small text-muted mt-1"><i class="ri-time-line"></i> Terakhir bekerja {{ $last }}</div>
                    @endif
                </a>
            </div>
        @endforeach
    </div>
</div>

@once
        <style>
            .mkt-step { display: flex; align-items: center; gap: .5rem; padding: .4rem .7rem; border: 1px solid var(--bs-border-color); border-radius: .5rem; background: var(--bs-body-bg); color: inherit; text-decoration: none; flex: 1 1 140px; min-width: 120px; }
            .mkt-step:hover { border-color: var(--bs-primary); }
            .mkt-step.is-current { border-color: var(--bs-primary); background: rgba(var(--bs-primary-rgb), .08); }
            .mkt-step-num { width: 1.5rem; height: 1.5rem; border-radius: 50%; display: inline-flex; align-items: center; justify-content: center; font-size: .75rem; font-weight: 600; background: var(--bs-secondary-bg); }
            .mkt-step.is-current .mkt-step-num { background: var(--bs-primary); color: #fff; }
            .mkt-step-body { display: flex; flex-direction: column; line-height: 1.2; }
            .mkt-step-label { font-size: .8rem; font-weight: 600; }
            .mkt-step-count { font-size: .95rem; font-weight: 600; }
            .mkt-step-count small { font-size: .7rem; font-weight: 400; color: var(--bs-secondary-color); }
            .mkt-step-arrow { color: var(--bs-secondary-color); }
            .mkt-agent { padding: .6rem .75rem; border: 1px solid var(--bs-border-color); border-radius: .5rem; background: var(--bs-body-bg); text-decoration: none; }
            .mkt-agent:hover { border-color: var(--bs-primary); }
            .mkt-agent.is-off { opacity: .75; }
            .mkt-dot { width: .55rem; height: .55rem; border-radius: 50%; display: inline-block; }
            .mkt-dot.is-pulse { animation: mkt-pulse 1.6s ease-in-out infinite; }
            @keyframes mkt-pulse { 0%, 100% { opacity: 1; } 50% { opacity: .35; } }
            @media (max-width: 767.98px) { .mkt-step-arrow { display: none; } }
        </style>
@endonce
