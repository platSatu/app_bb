{{-- Peran pengajar & murid/orang tua di dashboard (satu akun bisa punya banyak peran). --}}
@php($roles = $portal['roles'])
@foreach ($portal['requests'] as $item)
    <div class="alert {{ $item->isPending() ? 'alert-warning' : 'alert-secondary' }} d-flex gap-2 align-items-start">
        <i class="{{ $item->isPending() ? 'ri-time-line' : 'ri-close-circle-line' }} fs-5"></i>
        <div>
            @if ($item->isPending())
                Pendaftaran <strong>{{ $item->name }}</strong> sebagai {{ strtolower($item->typeLabel()) }} di <strong>{{ $item->branch?->name }}</strong> sedang diperiksa admin.
            @else
                Pendaftaran <strong>{{ $item->name }}</strong> di {{ $item->branch?->name }} belum bisa disetujui.{{ $item->reject_reason ? ' Alasan: '.$item->reject_reason : '' }}
            @endif
        </div>
    </div>
@endforeach

@if ($roles['teacher'] || $roles['student'])
<div class="row g-3 mb-3">
    @if ($roles['teacher'])
        <div class="col-lg-6">
            <div class="card h-100">
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h6 class="mb-0"><i class="ri-presentation-line text-primary me-1"></i> Mengajar Hari Ini</h6>
                        <a href="{{ route('portal.teaching') }}" class="small">Lihat minggu ini</a>
                    </div>
                    @if ($portal['teaching']->where('status', 'scheduled')->isNotEmpty())
                        <a href="{{ route('portal.scan') }}" class="btn btn-primary w-100 mb-3"><i class="ri-qr-scan-2-line me-1"></i>Scan Absen Murid</a>
                    @endif
                    @if ($portal['toFill'])
                        <a href="{{ route('portal.absen') }}" class="alert alert-danger d-flex align-items-center gap-2 py-2 text-decoration-none">
                            <i class="ri-error-warning-line fs-5"></i>
                            <span><strong>{{ $portal['toFill'] }} sesi</strong> belum diabsen. Isi sekarang</span>
                            <i class="ri-arrow-right-line ms-auto"></i>
                        </a>
                    @endif
                    @if ($portal['progress']['teacher'])
                        <a href="{{ route('portal.progress') }}" class="alert alert-light border d-flex align-items-center gap-2 py-2 text-decoration-none">
                            <i class="ri-bar-chart-box-line fs-5 text-primary"></i>
                            <span>Isi progres murid akhir bulan</span>
                            <i class="ri-arrow-right-line ms-auto"></i>
                        </a>
                    @endif
                    @forelse ($portal['teaching'] as $session)
                        <div class="d-flex align-items-center gap-3 py-2 {{ $loop->last ? '' : 'border-bottom' }}">
                            <div class="text-center bg-light rounded-3 py-1" style="width:52px">
                                <div class="fw-semibold">{{ $session->start_at->format('H:i') }}</div>
                                <div class="small text-muted">{{ $session->end_at->format('H:i') }}</div>
                            </div>
                            <div class="flex-grow-1 min-w-0">
                                <div class="fw-semibold text-truncate">{{ $session->grade?->label() }}</div>
                                <div class="small text-muted text-truncate">{{ $session->attendances->pluck('student.name')->filter()->join(', ') ?: 'Belum ada murid' }} · {{ $session->room?->name }} · {{ $session->branch?->name }}</div>
                            </div>
                            <span class="badge {{ $session->statusBadge() }}">{{ $session->statusLabel() }}</span>
                        </div>
                    @empty
                        @include('portal._empty', ['icon' => 'ri-cup-line', 'title' => 'Tidak ada jadwal mengajar hari ini'])
                    @endforelse
                </div>
            </div>
        </div>
    @endif

    @if ($roles['student'])
        <div class="col-lg-6">
            <div class="card h-100">
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h6 class="mb-0"><i class="ri-calendar-event-line text-primary me-1"></i> Les Berikutnya</h6>
                        <a href="{{ route('portal.schedule') }}" class="small">Lihat semua</a>
                    </div>
                    @if ($portal['progress']['student'])
                        <a href="{{ route('portal.growth') }}" class="alert alert-light border d-flex align-items-center gap-2 py-2 text-decoration-none">
                            <i class="ri-line-chart-line fs-5 text-primary"></i>
                            <span>Lihat perkembangan &amp; cetak raport</span>
                            <i class="ri-arrow-right-line ms-auto"></i>
                        </a>
                    @endif
                    @forelse ($portal['lessons'] as $session)
                        <div class="d-flex align-items-center gap-3 py-2 {{ $loop->last ? '' : 'border-bottom' }}">
                            <div class="text-center bg-primary-subtle text-primary rounded-3 py-1" style="width:52px">
                                <div class="small">{{ $session->start_at->translatedFormat('D') }}</div>
                                <div class="fw-semibold fs-5 lh-1">{{ $session->start_at->format('d') }}</div>
                                <div class="small">{{ $session->start_at->translatedFormat('M') }}</div>
                            </div>
                            <div class="flex-grow-1 min-w-0">
                                <div class="fw-semibold text-truncate">{{ $session->grade?->label() }}</div>
                                <div class="small text-muted text-truncate">
                                    {{ $session->timeRange() }} · {{ $session->teacher?->name }} · {{ $session->room?->name }}
                                </div>
                                @if ($portal['multiChild'])
                                    <div class="small"><i class="ri-user-smile-line"></i> {{ $session->attendances->pluck('student.name')->join(', ') }}</div>
                                @endif
                            </div>
                        </div>
                    @empty
                        @include('portal._empty', ['title' => 'Belum ada jadwal les', 'text' => 'Jadwal akan muncul di sini setelah admin mengaturnya.'])
                    @endforelse
                </div>
            </div>
        </div>

        @if ($portal['cards']->isNotEmpty())
            <div class="col-lg-6">
                <div class="card h-100">
                    <div class="card-body">
                        <h6 class="mb-1"><i class="ri-qr-code-line text-primary me-1"></i> Kartu Absen</h6>
                        <p class="small text-muted mb-3">Tunjukkan QR ini ke pengajar saat les dimulai, kehadiran langsung tercatat.</p>
                        <div class="row g-3">
                            @foreach ($portal['cards'] as $card)
                                <div class="col-6 col-md-4 text-center">
                                    <img src="{{ $card['qr'] }}" alt="QR absen {{ $card['student']->name }}" class="img-fluid border rounded-3 p-1">
                                    <div class="fw-semibold small mt-2 text-truncate">{{ $card['student']->name }}</div>
                                    <a href="{{ $card['student']->cardUrl() }}" target="_blank" rel="noopener" class="small">Perbesar / simpan</a>
                                </div>
                            @endforeach
                        </div>
                    </div>
                </div>
            </div>
        @endif
    @endif
</div>
@endif
