@extends('layouts.dashboard')

@section('title', 'Antrean Sapa')
@section('page-section', 'Tools')

@php
    use App\Models\Prospect;

    $days = [1 => 'Sen', 2 => 'Sel', 3 => 'Rab', 4 => 'Kam', 5 => 'Jum', 6 => 'Sab', 7 => 'Min'];
    $chosenDays = old('greet_days', $setting->greetDays());
    $queuedTotal = (int) ($counts['queued'] ?? 0);
@endphp

@section('content')
    @if ($errors->any())
        <div class="alert alert-danger"><i class="ri-error-warning-line"></i> {{ $errors->first() }}</div>
    @endif

    @include('superadmin.tools._inbox-tabs', ['active' => 'greet'])

    {{-- Status singkat --}}
    <div class="d-flex flex-wrap gap-2 mb-3 small">
        <span class="badge p-2 {{ $setting->greet_enabled ? 'bg-success-subtle text-success' : 'bg-secondary-subtle text-secondary' }}"><i class="ri-toggle-line"></i> Sapa prospek {{ $setting->greet_enabled ? 'aktif' : 'nonaktif' }}</span>
        <span class="badge p-2 {{ $setting->wa_enabled ? 'bg-success-subtle text-success' : 'bg-warning-subtle text-warning-emphasis' }}"><i class="ri-whatsapp-line"></i> Agent WhatsApp {{ $setting->wa_enabled ? 'aktif' : 'belum aktif' }}</span>
        <span class="badge p-2 {{ $device ? 'bg-success-subtle text-success' : 'bg-warning-subtle text-warning-emphasis' }}"><i class="ri-smartphone-line"></i> {{ $device ? 'Nomor Official: '.($device->phone ?: $device->name) : 'Nomor Official belum tersambung' }}</span>
        <span class="badge p-2 bg-light text-dark border"><i class="ri-send-plane-line"></i> Hari ini {{ $sentToday }} / {{ $setting->greet_daily }} sapaan</span>
        <span class="badge p-2 bg-light text-dark border"><i class="ri-time-line"></i> {{ $inWindow ? 'Dalam jam menyapa' : 'Di luar jam menyapa' }}</span>
        @if ($setting->greet_next_at?->isFuture())
            <span class="badge p-2 bg-light text-dark border">Sapaan berikutnya ±{{ $setting->greet_next_at->format('H:i') }}</span>
        @endif
    </div>
    @if (! $setting->wa_enabled)
        <div class="alert alert-warning small py-2">Sapaan baru berjalan kalau <b>Agent membalas WhatsApp Bizbos Official</b> aktif (tab Agent Bizbos), supaya prospek yang membalas pasti dijawab.</div>
    @endif

    <div class="row g-3">
        {{-- Pengaturan --}}
        <div class="col-12 col-xl-5">
            <div class="card h-100">
                <div class="card-body">
                    <h6 class="mb-3"><i class="ri-settings-3-line"></i> Pengaturan sapa</h6>
                    <form method="POST" action="{{ route('superadmin.tools.inbox.greet.settings') }}" class="row g-3">
                        @csrf
                        @method('PUT')
                        <div class="col-12">
                            <div class="form-check form-switch">
                                <input type="hidden" name="greet_enabled" value="0">
                                <input class="form-check-input" type="checkbox" role="switch" name="greet_enabled" value="1" id="greet-enabled" @checked(old('greet_enabled', $setting->greet_enabled))>
                                <label class="form-check-label small fw-semibold" for="greet-enabled">Agent menyapa prospek di antrean</label>
                            </div>
                        </div>
                        <div class="col-6">
                            <label class="form-label small text-muted mb-1" for="greet-daily">Sapaan per hari</label>
                            <input type="number" name="greet_daily" id="greet-daily" min="1" max="100" class="form-control form-control-sm" value="{{ old('greet_daily', $setting->greet_daily) }}" required>
                            <div class="form-text">Maksimal 100. Naikkan bertahap (mis. 60 → 80 → 100) sambil memantau yang menolak.</div>
                        </div>
                        <div class="col-6">
                            <label class="form-label small text-muted mb-1" for="greet-followup">Sapaan ulang setelah (hari)</label>
                            <input type="number" name="greet_followup_days" id="greet-followup" min="0" max="14" class="form-control form-control-sm" value="{{ old('greet_followup_days', $setting->greet_followup_days) }}" required>
                            <div class="form-text">Sekali saja kalau tidak dibalas. 0 = tanpa sapaan ulang.</div>
                        </div>
                        <div class="col-6">
                            <label class="form-label small text-muted mb-1" for="greet-start">Jam mulai</label>
                            <input type="time" name="greet_start" id="greet-start" class="form-control form-control-sm" value="{{ old('greet_start', $setting->greet_start) }}" required>
                        </div>
                        <div class="col-6">
                            <label class="form-label small text-muted mb-1" for="greet-end">Jam selesai</label>
                            <input type="time" name="greet_end" id="greet-end" class="form-control form-control-sm" value="{{ old('greet_end', $setting->greet_end) }}" required>
                        </div>
                        <div class="col-12">
                            <label class="form-label small text-muted mb-1">Hari menyapa</label>
                            <div class="d-flex flex-wrap gap-3">
                                @foreach ($days as $number => $label)
                                    <div class="form-check">
                                        <input class="form-check-input" type="checkbox" name="greet_days[]" value="{{ $number }}" id="gd-{{ $number }}" @checked(in_array($number, array_map('intval', (array) $chosenDays), true))>
                                        <label class="form-check-label small" for="gd-{{ $number }}">{{ $label }}</label>
                                    </div>
                                @endforeach
                            </div>
                        </div>
                        <div class="col-12">
                            <ul class="small text-muted ps-3 mb-3">
                                @php
                                    [$gapMin, $gapMax] = app(\App\Services\Agent\ProspectGreeter::class)->gapRange($setting);
                                @endphp
                                <li>Hanya prospek di antrean, skor tertinggi dulu, jeda acak {{ $gapMin }}–{{ $gapMax }} menit antar sapaan (menyesuaikan kuota & jam).</li>
                                <li>Sapaan pendek tanpa link: "Selamat siang, betul ini dengan …?". Balasan dilanjutkan Agent Bizbos.</li>
                                <li>Dilewati otomatis: status bukan Baru, telepon kantor, nomor sudah pernah chat di nomor Official, nomor sudah terdaftar di bizbos.</li>
                                <li>Menolak / STOP = tidak disapa lagi. Pendaftar baru dengan nomor yang sama = Jadi Pelanggan.</li>
                            </ul>
                            <button type="submit" class="btn btn-sm btn-primary"><i class="ri-save-line"></i> Simpan</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        {{-- Nomor yang sudah pernah dihubungi --}}
        <div class="col-12 col-xl-7">
            <div class="card h-100">
                <div class="card-body">
                    <h6 class="mb-1"><i class="ri-shield-check-line"></i> Nomor yang sudah pernah saya hubungi</h6>
                    <p class="small text-muted mb-3">Tempel nomor yang dulu sudah Anda sapa dari HP (satu per baris, 08… atau 62… sama saja). Prospek dengan nomor itu ditandai sudah pernah dihubungi dan tidak akan disapa agent.</p>
                    <form method="POST" action="{{ route('superadmin.tools.inbox.greet.numbers') }}">
                        @csrf
                        <textarea name="numbers" rows="6" maxlength="100000" class="form-control form-control-sm font-monospace" placeholder="081234567890&#10;6281298765432" required></textarea>
                        <button type="submit" class="btn btn-sm btn-outline-primary mt-2"><i class="ri-check-double-line"></i> Tandai</button>
                    </form>
                    <div class="d-flex flex-wrap gap-2 mt-3 small">
                        @foreach (Prospect::WA_STATUSES as $key => [$label, $badge])
                            <span class="badge {{ $badge }}">{{ $label }}: {{ number_format((int) ($counts[$key] ?? 0), 0, ',', '.') }}</span>
                        @endforeach
                    </div>
                </div>
            </div>
        </div>

        {{-- Rencana hari ini --}}
        <div class="col-12">
            <div class="card">
                <div class="card-body">
                    <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
                        <h6 class="mb-0"><i class="ri-calendar-todo-line"></i> Antrean ({{ number_format($queuedTotal, 0, ',', '.') }})</h6>
                        <a href="{{ route('superadmin.tools.prospects.index') }}" class="btn btn-sm btn-outline-primary ms-auto"><i class="ri-add-line"></i> Tambah dari Prospek</a>
                    </div>
                    <p class="small text-muted mb-3">Sisa kuota hari ini: {{ $plan['remaining'] }}. Urutan teratas disapa lebih dulu. Keluarkan siapa pun yang Anda kenali sudah pernah disapa.</p>

                    @if ($plan['followups']->isNotEmpty())
                        <div class="small fw-semibold mb-1">Sapaan ulang yang jatuh tempo</div>
                        <ul class="small mb-3">
                            @foreach ($plan['followups'] as $item)
                                <li>{{ $item->name }} · {{ $item->wa_number }} · disapa {{ $item->wa_greeted_at?->diffForHumans() }}</li>
                            @endforeach
                        </ul>
                    @endif

                    <form method="POST" action="{{ route('superadmin.tools.inbox.greet.bulk') }}" id="queue-form">
                        @csrf
                        <div class="table-responsive">
                            <table class="table table-sm align-middle mb-2">
                                <thead class="table-light"><tr>
                                    <th style="width: 1%"><input class="form-check-input" type="checkbox" title="Pilih semua" onclick="document.querySelectorAll('.queue-check').forEach(c => c.checked = this.checked)"></th>
                                    <th>Prospek</th><th>Nomor</th><th>Kota</th><th class="text-end">Skor</th><th>Masuk antrean</th>
                                </tr></thead>
                                <tbody>
                                    @forelse ($plan['queued'] as $index => $item)
                                        <tr>
                                            <td><input class="form-check-input queue-check" type="checkbox" name="ids[]" value="{{ $item->id }}"></td>
                                            <td>
                                                @if ($index < $plan['remaining'])
                                                    <span class="badge bg-info-subtle text-info">Hari ini</span>
                                                @endif
                                                {{ $item->name }} <span class="text-muted small">{{ $item->category }}</span>
                                            </td>
                                            <td class="small">{{ Prospect::mobileNumber($item->whatsapp, $item->phone) ?? 'bukan HP' }}</td>
                                            <td class="small">{{ $item->city }}</td>
                                            <td class="text-end small">{{ $item->score ?? '-' }}</td>
                                            <td class="small text-muted">{{ $item->wa_queued_at?->diffForHumans() }}</td>
                                        </tr>
                                    @empty
                                        <tr><td colspan="6" class="text-center text-muted small py-4">Antrean kosong. Pilih prospek di Tools › Prospek, lalu klik "Sapa lewat WhatsApp".</td></tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                        @if ($plan['queued']->isNotEmpty())
                            <div class="d-flex flex-wrap gap-2">
                                <button type="submit" name="action" value="unqueue" class="btn btn-sm btn-outline-secondary">Keluarkan dari antrean</button>
                                <button type="submit" name="action" value="manual" class="btn btn-sm btn-outline-secondary">Sudah disapa (manual)</button>
                                <button type="submit" name="action" value="exclude" class="btn btn-sm btn-outline-danger">Jangan disapa</button>
                            </div>
                            @if ($queuedTotal > $plan['queued']->count())
                                <div class="small text-muted mt-2">Menampilkan {{ $plan['queued']->count() }} teratas dari {{ number_format($queuedTotal, 0, ',', '.') }}.</div>
                            @endif
                        @endif
                    </form>
                </div>
            </div>
        </div>

        {{-- Aktivitas terbaru --}}
        <div class="col-12">
            <div class="card">
                <div class="card-body">
                    <h6 class="mb-3"><i class="ri-history-line"></i> Aktivitas terbaru</h6>
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0">
                            <thead class="table-light"><tr><th>Prospek</th><th>Status WA</th><th>Catatan</th><th>Disapa</th><th>Dibalas</th></tr></thead>
                            <tbody>
                                @forelse ($recent as $item)
                                    <tr>
                                        <td>{{ $item->name }} <span class="text-muted small">{{ $item->wa_number }}</span></td>
                                        <td><span class="badge {{ $item->waBadge() }}">{{ $item->waLabel() }}</span></td>
                                        <td class="small text-muted">{{ $item->wa_note }}</td>
                                        <td class="small">{{ $item->wa_greeted_at?->format('d/m H:i') ?? '-' }}{{ $item->wa_followed_at && $item->wa_followed_at->gt($item->wa_greeted_at ?? now()->subYear()) ? ' · ulang '.$item->wa_followed_at->format('d/m') : '' }}</td>
                                        <td class="small">{{ $item->wa_replied_at?->format('d/m H:i') ?? '-' }}</td>
                                    </tr>
                                @empty
                                    <tr><td colspan="5" class="text-center text-muted small py-4">Belum ada aktivitas.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection
