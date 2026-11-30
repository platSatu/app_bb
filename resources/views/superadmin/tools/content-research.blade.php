@extends('layouts.dashboard')

@section('title', 'Riset Konten')
@section('page-section', 'Tools')

@php
    use App\Models\ContentResearchReport;
    use App\Services\Marketing\ContentAgent;

    $days = [1 => 'Senin', 2 => 'Selasa', 3 => 'Rabu', 4 => 'Kamis', 5 => 'Jumat', 6 => 'Sabtu', 7 => 'Minggu'];
    $formats = ['reel' => ['Reel', 'ri-movie-2-line'], 'carousel' => ['Carousel', 'ri-gallery-view-2'], 'image' => ['Gambar', 'ri-image-line']];
    $used = array_map('intval', (array) ($report?->used_ideas ?? []));
@endphp

@section('content')
    <ul class="nav nav-tabs mb-3">
        <li class="nav-item"><a class="nav-link" href="{{ route('superadmin.tools.content.index') }}"><i class="ri-calendar-schedule-line me-1"></i>Konten</a></li>
        <li class="nav-item"><a class="nav-link" href="{{ route('superadmin.tools.content.settings') }}"><i class="ri-robot-2-line me-1"></i>Buat Rencana & Pengaturan</a></li>
        <li class="nav-item"><a class="nav-link active" href="{{ route('superadmin.tools.content.research.index') }}"><i class="ri-search-eye-line me-1"></i>Riset</a></li>
        <li class="nav-item"><a class="nav-link" href="{{ route('superadmin.tools.content.seo.index') }}"><i class="ri-line-chart-line me-1"></i>SEO & Kompetitor</a></li>
        <li class="nav-item"><a class="nav-link" href="{{ route('superadmin.tools.social.index') }}"><i class="ri-share-line me-1"></i>Akun Sosmed</a></li>
    </ul>

    @if ($errors->any())
        <div class="alert alert-danger"><i class="ri-error-warning-line"></i> {{ $errors->first() }}</div>
    @endif

    {{-- Pembuka --}}
    <div class="card mb-3">
        <div class="card-body d-flex flex-wrap align-items-center gap-3">
            <span class="d-inline-flex align-items-center justify-content-center rounded-circle bg-primary-subtle text-primary flex-shrink-0" style="width: 48px; height: 48px;">
                <i class="ri-search-eye-line fs-4"></i>
            </span>
            <div class="flex-grow-1" style="min-width: 240px;">
                <h6 class="mb-1">Riset Mingguan</h6>
                <div class="small text-muted">Agent membaca pertanyaan pelanggan di Inbox & WhatsApp, lalu mencari di web apa yang sedang dibutuhkan dan dibahas pemilik tempat kursus. Setiap temuan dari web disertai sumbernya. Anda tinggal memilih ide, lalu Agent Konten membuat drafnya.</div>
            </div>
            @if ($running)
                <div class="text-center" id="research-running">
                    <div class="spinner-border spinner-border-sm text-primary" role="status"></div>
                    <div class="small text-muted mt-1">Sedang riset…</div>
                </div>
            @else
                <form method="POST" action="{{ route('superadmin.tools.content.research.run') }}" onsubmit="this.querySelector('button').disabled = true;">
                    @csrf
                    <button type="submit" class="btn btn-primary"><i class="ri-play-circle-line"></i> Riset sekarang</button>
                </form>
            @endif
        </div>
    </div>

    @if ($report && $report->status === 'failed' && ! $running)
        <div class="alert alert-warning small"><i class="ri-error-warning-line"></i> Riset {{ $report->created_at?->diffForHumans() }} belum berhasil: {{ $report->error }}</div>
    @endif

    @if ($report && $report->status === 'ready')
        {{-- Ringkasan --}}
        <div class="card mb-3 border-primary-subtle">
            <div class="card-body">
                <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
                    <h6 class="mb-0"><i class="ri-sparkling-line text-primary"></i> Inti minggu ini</h6>
                    <span class="small text-muted ms-auto">{{ $report->finished_at?->locale('id')->translatedFormat('l, d F Y H:i') }} · {{ $report->searches }} pencarian · {{ $report->model }}</span>
                </div>
                <p class="mb-2">{{ $report->summary ?: 'Ringkasan tidak tersedia.' }}</p>
                @if ($report->internal)
                    <div class="small text-muted">
                        Data bizbos yang dibaca: {{ $report->internal['unanswered'] ?? 0 }} pertanyaan belum terjawab, {{ $report->internal['social'] ?? 0 }} pesan sosmed, {{ $report->internal['whatsapp'] ?? 0 }} pesan WhatsApp (30 hari, nomor & email disamarkan).
                    </div>
                @endif
            </div>
        </div>

        <div class="row g-3 mb-3">
            {{-- Temuan --}}
            <div class="col-12 col-xl-6">
                <div class="card h-100">
                    <div class="card-body">
                        <h6 class="mb-3"><i class="ri-lightbulb-line"></i> Yang kami temukan</h6>
                        @foreach ((array) $report->findings as $i => $finding)
                            @php $kind = ContentResearchReport::KINDS[$finding['kind']] ?? ContentResearchReport::KINDS['kebutuhan']; @endphp
                            <div class="border rounded p-3 mb-2" id="temuan-{{ $i }}">
                                <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
                                    <span class="badge {{ $kind[1] }}"><i class="{{ $kind[2] }}"></i> {{ $kind[0] }}</span>
                                    <span class="small text-muted">#{{ $i + 1 }}</span>
                                </div>
                                <div class="fw-semibold">{{ $finding['title'] }}</div>
                                <div class="small text-muted mb-2">{{ $finding['body'] }}</div>
                                @if (! empty($finding['internal']))
                                    <span class="small text-muted"><i class="ri-database-2-line"></i> Dari pesan pelanggan bizbos sendiri</span>
                                @else
                                    <div class="d-flex flex-wrap gap-2">
                                        @foreach ((array) $finding['sources'] as $url)
                                            <a href="{{ $url }}" target="_blank" rel="noopener noreferrer nofollow" class="badge bg-light text-dark border text-decoration-none text-truncate" style="max-width: 100%;" title="{{ $url }}">
                                                <i class="ri-external-link-line"></i> {{ \Illuminate\Support\Str::limit($report->sourceTitle($url), 60) }}
                                            </a>
                                        @endforeach
                                    </div>
                                @endif
                            </div>
                        @endforeach
                        <div class="small text-muted mt-2"><i class="ri-shield-check-line"></i> Sumber sudah dicocokkan dengan hasil pencarian yang benar-benar dibuka agent. Tetap baca sumbernya sebelum mengutip angka.</div>
                    </div>
                </div>
            </div>

            {{-- Ide konten --}}
            <div class="col-12 col-xl-6">
                <div class="card h-100">
                    <div class="card-body">
                        <h6 class="mb-1"><i class="ri-quill-pen-line"></i> Ide konten</h6>
                        <p class="small text-muted mb-3">Centang ide yang cocok, lalu buat rencana. Agent Konten menulis drafnya dan Anda tetap menyetujui sebelum tayang.</p>
                        <form method="POST" action="{{ route('superadmin.tools.content.research.plan', $report) }}" id="plan-form">
                            @csrf
                            @forelse ((array) $report->ideas as $i => $idea)
                                @php $format = $formats[$idea['format']] ?? $formats['carousel']; @endphp
                                <label class="d-flex gap-2 border rounded p-3 mb-2 {{ in_array($i, $used, true) ? 'bg-light' : '' }}" style="cursor: pointer;">
                                    <input class="form-check-input mt-1 idea-check" type="checkbox" name="ideas[]" value="{{ $i }}" @checked(in_array($i, array_map('intval', (array) old('ideas', [])), true))>
                                    <span class="flex-grow-1">
                                        <span class="d-flex flex-wrap align-items-center gap-2">
                                            <span class="fw-semibold">{{ $idea['title'] }}</span>
                                            <span class="badge bg-light text-dark border"><i class="{{ $format[1] }}"></i> {{ $format[0] }}</span>
                                            @if (in_array($i, $used, true))
                                                <span class="badge bg-success-subtle text-success"><i class="ri-check-line"></i> Sudah dijadikan rencana</span>
                                            @endif
                                        </span>
                                        @if ($idea['angle'])
                                            <span class="d-block small mt-1">{{ $idea['angle'] }}</span>
                                        @endif
                                        <span class="d-block small text-muted mt-1">
                                            @if ($idea['reason']) {{ $idea['reason'] }} · @endif
                                            Berdasarkan temuan
                                            @foreach ((array) $idea['findings'] as $ref)
                                                <a href="#temuan-{{ $ref }}">#{{ $ref + 1 }}</a>
                                            @endforeach
                                        </span>
                                    </span>
                                </label>
                            @empty
                                <div class="small text-muted">Belum ada ide yang cukup kuat dari riset ini.</div>
                            @endforelse

                            @if (! empty($report->ideas))
                                <div class="row g-2 align-items-end mt-2">
                                    <div class="col-6 col-md-4">
                                        <label class="form-label small text-muted mb-1" for="start-date">Mulai tayang</label>
                                        <input type="date" name="start_date" id="start-date" class="form-control form-control-sm" min="{{ now()->toDateString() }}" value="{{ old('start_date', now()->addDay()->toDateString()) }}" required>
                                    </div>
                                    <div class="col-6 col-md-4">
                                        <label class="form-label small text-muted mb-1" for="per-day">Konten per hari</label>
                                        <select name="per_day" id="per-day" class="form-select form-select-sm">
                                            @for ($n = 1; $n <= ContentAgent::MAX_PER_DAY; $n++)
                                                <option value="{{ $n }}" @selected((int) old('per_day', 1) === $n)>{{ $n }}</option>
                                            @endfor
                                        </select>
                                    </div>
                                    <div class="col-12 col-md-4">
                                        <button type="submit" class="btn btn-sm btn-primary w-100"><i class="ri-calendar-check-line"></i> Buat rencana (<span id="idea-count">0</span>)</button>
                                    </div>
                                </div>
                                <div class="small text-muted mt-2">Jumlah hari menyesuaikan jumlah ide. Jam tayang & format mengikuti pengaturan Konten Harian.</div>
                            @endif
                        </form>
                    </div>
                </div>
            </div>
        </div>
    @elseif (! $running)
        <div class="card mb-3">
            <div class="card-body text-center py-5 text-muted">
                <i class="ri-compass-3-line fs-1 d-block mb-2"></i>
                Belum ada hasil riset. Klik <b>Riset sekarang</b> untuk laporan pertama, atau aktifkan riset otomatis tiap minggu di bawah.
            </div>
        </div>
    @endif

    <div class="row g-3">
        {{-- Pengaturan --}}
        <div class="col-12 col-xl-7">
            <div class="card h-100">
                <div class="card-body">
                    <h6 class="mb-3"><i class="ri-settings-3-line"></i> Pengaturan riset</h6>
                    <form method="POST" action="{{ route('superadmin.tools.content.research.settings') }}" class="row g-3">
                        @csrf
                        @method('PUT')
                        <div class="col-12">
                            <div class="form-check form-switch">
                                <input type="hidden" name="weekly_enabled" value="0">
                                <input class="form-check-input" type="checkbox" role="switch" name="weekly_enabled" value="1" id="weekly" @checked(old('weekly_enabled', $setting->weekly_enabled))>
                                <label class="form-check-label small fw-semibold" for="weekly">Riset otomatis tiap minggu</label>
                            </div>
                        </div>
                        <div class="col-6 col-md-4">
                            <label class="form-label small text-muted mb-1" for="weekday">Hari</label>
                            <select name="weekday" id="weekday" class="form-select form-select-sm">
                                @foreach ($days as $number => $label)
                                    <option value="{{ $number }}" @selected((int) old('weekday', $setting->weekday) === $number)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-6 col-md-4">
                            <label class="form-label small text-muted mb-1" for="run-at">Jam</label>
                            <input type="time" name="run_at" id="run-at" class="form-control form-control-sm" value="{{ old('run_at', $setting->run_at) }}" required>
                        </div>
                        <div class="col-12 col-md-4">
                            <label class="form-label small text-muted mb-1" for="max-searches">Pencarian per riset</label>
                            <input type="number" name="max_searches" id="max-searches" min="3" max="15" class="form-control form-control-sm" value="{{ old('max_searches', $setting->max_searches) }}" required>
                            <div class="form-text">±$0,01 per pencarian + token.</div>
                        </div>
                        <div class="col-12 col-md-6">
                            <label class="form-label small text-muted mb-1" for="provider">Penyedia AI (Anthropic)</label>
                            <select name="ai_provider_id" id="provider" class="form-select form-select-sm">
                                <option value="">Otomatis (penyedia Anthropic pertama)</option>
                                @foreach ($providers as $provider)
                                    <option value="{{ $provider->id }}" @selected(old('ai_provider_id', $setting->ai_provider_id) === $provider->id)>{{ $provider->name }}{{ $provider->is_active ? ' (aktif)' : '' }}</option>
                                @endforeach
                            </select>
                            @if ($providers->isEmpty())
                                <div class="form-text text-warning-emphasis">Belum ada penyedia Anthropic. Tambahkan di Settings › AI (tidak perlu diaktifkan).</div>
                            @endif
                        </div>
                        <div class="col-12 col-md-6">
                            <label class="form-label small text-muted mb-1" for="model">Model (kosong = model penyedia)</label>
                            <input type="text" name="ai_model" id="model" maxlength="100" class="form-control form-control-sm" value="{{ old('ai_model', $setting->ai_model) }}" placeholder="claude-sonnet-5-5">
                            <div class="form-text">Riset lebih teliti dengan Sonnet; Haiku lebih hemat.</div>
                        </div>
                        <div class="col-12">
                            <label class="form-label small text-muted mb-1" for="focus">Fokus riset</label>
                            <textarea name="focus" id="focus" rows="4" maxlength="2000" class="form-control form-control-sm">{{ old('focus', $setting->focusText()) }}</textarea>
                        </div>
                        <div class="col-12">
                            <button type="submit" class="btn btn-sm btn-primary"><i class="ri-save-line"></i> Simpan</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        {{-- Riwayat --}}
        <div class="col-12 col-xl-5">
            <div class="card h-100">
                <div class="card-body">
                    <h6 class="mb-3"><i class="ri-history-line"></i> Riwayat riset</h6>
                    <div class="list-group list-group-flush">
                        @forelse ($reports as $item)
                            <a href="{{ route('superadmin.tools.content.research.index', ['report' => $item->id]) }}" class="list-group-item list-group-item-action d-flex align-items-center gap-2 px-0 {{ $report?->id === $item->id ? 'fw-semibold' : '' }}">
                                <i class="{{ match (true) { $item->isRunning() => 'ri-loader-4-line text-primary', $item->status === 'ready' => 'ri-checkbox-circle-line text-success', default => 'ri-close-circle-line text-danger' } }}"></i>
                                <span class="flex-grow-1 small">{{ $item->created_at?->locale('id')->translatedFormat('d M Y H:i') }} · {{ $item->trigger === 'weekly' ? 'otomatis' : 'manual' }}</span>
                                <span class="small text-muted">{{ $item->status === 'ready' ? count((array) $item->ideas).' ide' : ($item->isRunning() ? 'berjalan' : 'gagal') }}</span>
                            </a>
                        @empty
                            <div class="small text-muted">Belum ada riwayat.</div>
                        @endforelse
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection

@push('scripts')
    <script>
        (() => {
            // Hitung ide terpilih di tombol "Buat rencana".
            const count = document.getElementById('idea-count');
            const update = () => { if (count) count.textContent = document.querySelectorAll('.idea-check:checked').length; };
            document.querySelectorAll('.idea-check').forEach((c) => c.addEventListener('change', update));
            update();

            document.getElementById('plan-form')?.addEventListener('submit', (event) => {
                if (! document.querySelectorAll('.idea-check:checked').length) {
                    event.preventDefault();
                    alert('Centang dulu ide yang mau dijadikan rencana.');
                }
            });

            // Riset berjalan: cek tiap 10 detik, muat ulang saat selesai.
            @if ($running)
                const timer = setInterval(async () => {
                    try {
                        const response = await fetch(@json(route('superadmin.tools.content.research.status')), { headers: { 'Accept': 'application/json' } });
                        const data = await response.json();
                        if (! data.running) {
                            clearInterval(timer);
                            location.href = @json(route('superadmin.tools.content.research.index'));
                        }
                    } catch (e) { /* coba lagi di putaran berikutnya */ }
                }, 10000);
            @endif
        })();
    </script>
@endpush
