@extends('layouts.dashboard')

@section('title', 'Agent Bizbos')
@section('page-section', 'Tools')

@php
    use App\Models\AiKnowledgeNote;
    use App\Models\SocialAccount;
    use App\Models\SocialInboxSetting;
    use App\Services\Agent\BizbosKnowledge;
    use App\Services\Social\Inbox\SocialAgent;

    $chosen = $providers->firstWhere('id', $setting->ai_provider_id);
    $used = $chosen ?? $activeProvider;
@endphp

@section('content')
    @if ($errors->any())
        <div class="alert alert-danger"><i class="ri-error-warning-line"></i> {{ $errors->first() }}</div>
    @endif

    @include('superadmin.tools._inbox-tabs', ['active' => 'agent'])

    <div class="row g-3">
        {{-- Pengaturan --}}
        <div class="col-12 col-xl-7">
            <div class="card h-100">
                <div class="card-body">
                    <h6 class="mb-1"><i class="ri-settings-3-line"></i> Pengaturan agent</h6>
                    <p class="small text-muted mb-3">Satu agent untuk semua channel: Inbox sosmed (Instagram, Facebook, YouTube) dan WhatsApp Bizbos Official, dengan otak & pengetahuan yang sama.</p>

                    <form method="POST" action="{{ route('superadmin.tools.inbox.agent.settings') }}" class="row g-3">
                        @csrf
                        @method('PUT')
                        <div class="col-12 col-md-6">
                            <label class="form-label small text-muted mb-1" for="persona">Nama agent (cara memperkenalkan diri)</label>
                            <input type="text" name="persona_name" id="persona" maxlength="60" class="form-control form-control-sm" value="{{ old('persona_name', $setting->personaName()) }}" placeholder="{{ SocialInboxSetting::DEFAULT_PERSONA }}">
                        </div>
                        <div class="col-12 col-md-6">
                            <label class="form-label small text-muted mb-1" for="ai-max">Batas balasan AI otomatis per jam</label>
                            <input type="number" name="ai_max_per_hour" id="ai-max" min="1" max="200" class="form-control form-control-sm" value="{{ old('ai_max_per_hour', $setting->ai_max_per_hour) }}" required>
                        </div>

                        <div class="col-12 col-md-6">
                            <label class="form-label small text-muted mb-1" for="provider">Penyedia AI untuk agent</label>
                            <select name="ai_provider_id" id="provider" class="form-select form-select-sm">
                                <option value="">Ikuti penyedia aktif{{ $activeProvider ? ' ('.$activeProvider->name.')' : '' }}</option>
                                @foreach ($providers as $provider)
                                    <option value="{{ $provider->id }}" @selected(old('ai_provider_id', $setting->ai_provider_id) === $provider->id)>
                                        {{ $provider->name }} · {{ $provider->driverLabel() }}{{ $provider->is_active ? ' (aktif)' : '' }}
                                    </option>
                                @endforeach
                            </select>
                            <div class="form-text">Penyedia aktif di Settings › AI tidak berubah, jadi Konten Harian tetap memakai Classai.</div>
                        </div>
                        <div class="col-12 col-md-6">
                            <label class="form-label small text-muted mb-1" for="model">Model (kosong = model bawaan penyedia)</label>
                            <input type="text" name="ai_model" id="model" maxlength="100" class="form-control form-control-sm" value="{{ old('ai_model', $setting->ai_model) }}" placeholder="{{ $used?->model ?: 'claude-haiku-5-5' }}">
                            <div class="form-text">
                                Dipakai sekarang: <b>{{ $used?->name ?? 'belum ada penyedia' }}</b> · {{ $setting->ai_model ?: ($used?->model ?: '-') }}
                                @if ($used?->driver === 'anthropic')
                                    · <span class="text-success">prompt caching aktif (1 jam)</span>
                                @endif
                                {{-- Token balasan agent hari ini (bandingkan dengan tagihan di console penyedia). --}}
                                @php($usage = \App\Services\Agent\BizbosBrain::usageOn())
                                <div class="mt-1">
                                    Hari ini: <b>{{ number_format($usage['calls'], 0, ',', '.') }}</b> balasan AI ·
                                    masuk {{ number_format($usage['input'], 0, ',', '.') }} token ·
                                    cache dibaca {{ number_format($usage['cache_read'], 0, ',', '.') }} · ditulis {{ number_format($usage['cache_write'], 0, ',', '.') }} ·
                                    keluar {{ number_format($usage['output'], 0, ',', '.') }}
                                </div>
                            </div>
                        </div>

                        <div class="col-12 col-md-6">
                            <label class="form-label small text-muted mb-1">Mode balasan</label>
                            @foreach (SocialInboxSetting::AI_MODES as $mode => $label)
                                <div class="form-check">
                                    <input class="form-check-input" type="radio" name="ai_mode" id="ai-{{ $mode }}" value="{{ $mode }}" @checked(old('ai_mode', $setting->ai_mode) === $mode)>
                                    <label class="form-check-label small" for="ai-{{ $mode }}">{{ $label }}</label>
                                </div>
                            @endforeach
                        </div>
                        <div class="col-12 col-md-6">
                            <label class="form-label small text-muted mb-1">Channel yang dibalas otomatis</label>
                            @foreach (SocialInboxSetting::AI_PLATFORMS as $platform)
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox" name="ai_platforms[]" id="aip-{{ $platform }}" value="{{ $platform }}" @checked(in_array($platform, old('ai_platforms', (array) $setting->ai_platforms), true))>
                                    <label class="form-check-label small" for="aip-{{ $platform }}"><i class="{{ SocialAccount::PLATFORMS[$platform][1] }}" style="color: {{ SocialAccount::PLATFORMS[$platform][2] }}"></i> {{ SocialAccount::PLATFORMS[$platform][0] }}</label>
                                </div>
                            @endforeach
                            <div class="form-check mt-2">
                                <input type="hidden" name="comment_prices" value="0">
                                <input class="form-check-input" type="checkbox" name="comment_prices" id="comment-prices" value="1" @checked(old('comment_prices', $setting->comment_prices))>
                                <label class="form-check-label small" for="comment-prices">Boleh menyebut harga di komentar publik</label>
                            </div>
                        </div>

                        <div class="col-12">
                            <div class="border rounded p-3">
                                <div class="form-check form-switch mb-2">
                                    <input type="hidden" name="wa_enabled" value="0">
                                    <input class="form-check-input" type="checkbox" role="switch" name="wa_enabled" value="1" id="wa-enabled" @checked(old('wa_enabled', $setting->wa_enabled))>
                                    <label class="form-check-label small fw-semibold" for="wa-enabled"><i class="ri-whatsapp-line" style="color:#25D366"></i> Agent membalas WhatsApp Bizbos Official</label>
                                </div>
                                @forelse ($officialDevices as $device)
                                    <div class="small"><i class="ri-smartphone-line"></i> {{ $device->name }}{{ $device->phone ? ' · '.$device->phone : '' }}
                                        <span class="badge {{ $device->status === 'connected' ? 'bg-success-subtle text-success' : 'bg-secondary-subtle text-secondary' }}">{{ $device->status }}</span></div>
                                @empty
                                    <div class="small text-warning-emphasis">Belum ada nomor WhatsApp di branch superadmin. Sambungkan nomor Bizbos Official di Tools › WhatsApp › Device & Inbox.</div>
                                @endforelse
                                <div class="mt-2">
                                    <label class="form-label small text-muted mb-1" for="notify-wa">Nomor WA Anda untuk kabar (24 jam): prospek tertarik, error aplikasi, laporan per jam</label>
                                    <input type="tel" name="notify_wa" id="notify-wa" maxlength="20" class="form-control form-control-sm @error('notify_wa') is-invalid @enderror" value="{{ old('notify_wa', $setting->notify_wa) }}" placeholder="08xxxxxxxxxx (kosong = tidak dikirim)">
                                    @error('notify_wa') <div class="invalid-feedback">{{ $message }}</div> @enderror
                                </div>
                                <ul class="small text-muted mt-2 mb-0 ps-3">
                                    <li>Hanya nomor di branch milik superadmin. Nomor WhatsApp customer tidak terpengaruh.</li>
                                    <li>Matikan Chatbot Flow, Auto Reply, dan AI Bot di nomor ini, karena mereka menjawab lebih dulu dari agent.</li>
                                    <li>Agent membalas dengan jeda 5–15 detik, menandai dibaca, dan diam {{ \App\Services\Agent\WhatsAppAgent::humanHoldHours() }} jam di chat yang baru dibalas admin sendiri.</li>
                                    <li>Uji dulu dari HP Anda sendiri sebelum dibiarkan berjalan.</li>
                                </ul>
                            </div>
                        </div>

                        <div class="col-12">
                            <label class="form-label small text-muted mb-1" for="ai-info">Arahan gaya (cara bicara & tujuan). Fakta produk diambil dari Basis Pengetahuan.</label>
                            <textarea name="ai_instructions" id="ai-info" rows="4" maxlength="5000" class="form-control form-control-sm">{{ old('ai_instructions', $setting->ai_instructions) }}</textarea>
                        </div>

                        <div class="col-12">
                            <ul class="small text-muted mb-3 ps-3">
                                <li>Aturan tetap: hanya menjawab dari basis pengetahuan, jujur kalau ditanya "ini bot?", tidak pernah meminta password/OTP/rekening.</li>
                                <li>Komplain, refund, pembayaran, atau pertanyaan di luar pengetahuan: diserahkan ke admin dan dicatat di <b>Belum terjawab</b>.</li>
                                <li>AI hanya membalas pesan baru (maks {{ SocialAgent::FRESH_HOURS }} jam). Admin membalas = AI berhenti di percakapan itu.</li>
                            </ul>
                            <button type="submit" class="btn btn-sm btn-primary"><i class="ri-save-line"></i> Simpan pengaturan</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        {{-- Coba tanya AI --}}
        <div class="col-12 col-xl-5">
            <div class="card h-100">
                <div class="card-body d-flex flex-column">
                    <h6 class="mb-1"><i class="ri-chat-smile-3-line"></i> Coba tanya AI</h6>
                    <p class="small text-muted mb-3">Uji jawaban agent sebagai calon pelanggan. Tidak dikirim ke mana pun.</p>
                    <form id="test-form" data-url="{{ route('superadmin.tools.inbox.agent.test') }}">
                        <textarea id="test-question" rows="3" maxlength="1000" class="form-control form-control-sm" placeholder="Contoh: Kak, paket untuk tempat les berapa ya per bulan?" required></textarea>
                        <button type="submit" class="btn btn-sm btn-outline-primary mt-2" id="test-button"><i class="ri-send-plane-line"></i> Tanya</button>
                    </form>
                    <div id="test-answer" class="small mt-3 p-3 rounded bg-light d-none" style="white-space: pre-wrap;"></div>
                </div>
            </div>
        </div>

        {{-- Basis pengetahuan --}}
        <div class="col-12">
            <div class="card">
                <div class="card-body">
                    <h6 class="mb-1"><i class="ri-book-open-line"></i> Basis pengetahuan</h6>
                    <p class="small text-muted mb-3">Dibaca ulang setiap kali agent menjawab, jadi perubahan langsung berlaku. Paket, FAQ, dan Fitur diambil dari menu yang sudah ada (hanya dibaca).</p>
                    <div class="d-flex flex-wrap gap-2 mb-3 small">
                        <a href="{{ route('superadmin.packages.index') }}" class="badge bg-light text-dark border text-decoration-none p-2"><i class="ri-price-tag-3-line"></i> {{ $knowledge['counts']['packages'] }} paket aktif</a>
                        <a href="{{ route('superadmin.web.faqs.index') }}" class="badge bg-light text-dark border text-decoration-none p-2"><i class="ri-question-answer-line"></i> {{ $knowledge['counts']['faqs'] }} FAQ aktif</a>
                        <a href="{{ route('superadmin.web.features.index') }}" class="badge bg-light text-dark border text-decoration-none p-2"><i class="ri-star-line"></i> {{ $knowledge['counts']['features'] }} fitur aktif</a>
                        <span class="badge bg-light text-dark border p-2"><i class="ri-sticky-note-line"></i> {{ $knowledge['counts']['notes'] }} catatan aktif</span>
                        <span class="badge bg-light text-dark border p-2">{{ number_format(mb_strlen($knowledge['text']), 0, ',', '.') }} / {{ number_format(BizbosKnowledge::MAX_CHARS, 0, ',', '.') }} karakter</span>
                    </div>
                    @if ($knowledge['truncated'])
                        <div class="alert alert-warning small py-2">Basis pengetahuan terlalu panjang dan dipotong. Ringkas catatan atau FAQ supaya semua terbaca agent.</div>
                    @endif
                    <details class="small">
                        <summary class="text-primary">Lihat isi lengkap yang dibaca agent</summary>
                        <pre class="mt-2 p-3 bg-light rounded small" style="white-space: pre-wrap; max-height: 420px; overflow-y: auto;">{{ $knowledge['text'] }}</pre>
                    </details>
                </div>
            </div>
        </div>

        {{-- Belum terjawab --}}
        <div class="col-12" id="unanswered">
            <div class="card">
                <div class="card-body">
                    <h6 class="mb-1"><i class="ri-questionnaire-line"></i> Belum terjawab <span class="badge bg-warning-subtle text-warning-emphasis">{{ $unanswered->count() }}</span></h6>
                    <p class="small text-muted mb-3">Pertanyaan yang AI serahkan ke admin karena infonya belum ada. Jawab di percakapannya, lalu jadikan pengetahuan supaya berikutnya AI bisa menjawab sendiri.</p>
                    @forelse ($unanswered as $item)
                        <div class="border rounded p-2 mb-2 small">
                            <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
                                @if ($item->thread?->account)
                                    <i class="{{ $item->thread->account->platformIcon() }}" style="color: {{ $item->thread->account->platformColor() }}"></i>
                                    <a href="{{ route('superadmin.tools.inbox.show', $item->thread) }}">{{ $item->thread->displayName() }}</a>
                                @elseif ($item->waChat)
                                    <i class="ri-whatsapp-line" style="color:#25D366"></i>
                                    <a href="{{ route('whatsapp.inbox.show', $item->waChat->device_id) }}">{{ $item->waChat->displayName() }}</a>
                                @endif
                                <span class="text-muted ms-auto">{{ $item->updated_at?->diffForHumans() }}</span>
                            </div>
                            <div class="mb-2" style="white-space: pre-wrap;">{{ \Illuminate\Support\Str::limit($item->question, 400) }}</div>
                            <div class="d-flex flex-wrap gap-2">
                                <button type="button" class="btn btn-sm btn-outline-primary js-suggest" data-url="{{ route('superadmin.tools.inbox.agent.unanswered.suggest', $item) }}" data-id="{{ $item->id }}"><i class="ri-magic-line"></i> Jadikan pengetahuan</button>
                                <form method="POST" action="{{ route('superadmin.tools.inbox.agent.unanswered.ignore', $item) }}">
                                    @csrf
                                    <button type="submit" class="btn btn-sm btn-outline-secondary">Abaikan</button>
                                </form>
                            </div>
                        </div>
                    @empty
                        <div class="small text-muted">Belum ada. Bagus, semua pertanyaan tercakup pengetahuan.</div>
                    @endforelse
                </div>
            </div>
        </div>

        {{-- Catatan pengetahuan --}}
        <div class="col-12" id="notes">
            <div class="card">
                <div class="card-body">
                    <div class="d-flex align-items-center mb-1">
                        <h6 class="mb-0"><i class="ri-sticky-note-line"></i> Catatan pengetahuan</h6>
                        <button type="button" class="btn btn-sm btn-primary ms-auto" data-bs-toggle="modal" data-bs-target="#note-modal" data-mode="create"><i class="ri-add-line"></i> Tambah catatan</button>
                    </div>
                    <p class="small text-muted mb-3">Satu topik per catatan, mis. "Cara daftar", "Cara bayar paket", "Cara sambung nomor WhatsApp", "Kebijakan refund".</p>
                    @forelse ($notes as $note)
                        <div class="border rounded p-2 mb-2 small {{ $note->is_active ? '' : 'opacity-50' }}">
                            <div class="d-flex flex-wrap align-items-center gap-2">
                                <span class="fw-semibold">{{ $note->title }}</span>
                                @if (! $note->is_active)
                                    <span class="badge bg-secondary">Nonaktif</span>
                                @endif
                                @if ($note->source === 'suggested')
                                    <span class="badge bg-info-subtle text-info-emphasis">Dari pertanyaan pelanggan</span>
                                @endif
                                <div class="ms-auto d-flex gap-2">
                                    <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-toggle="modal" data-bs-target="#note-modal" data-mode="edit"
                                        data-action="{{ route('superadmin.tools.inbox.agent.notes.update', $note) }}" data-title="{{ $note->title }}" data-content="{{ $note->content }}"
                                        data-active="{{ $note->is_active ? 1 : 0 }}" data-sort="{{ $note->sort_order }}"><i class="ri-edit-line"></i></button>
                                    <form method="POST" action="{{ route('superadmin.tools.inbox.agent.notes.destroy', $note) }}" onsubmit="return confirm('Hapus catatan ini?')">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="btn btn-sm btn-outline-danger"><i class="ri-delete-bin-line"></i></button>
                                    </form>
                                </div>
                            </div>
                            <div class="text-muted mt-1" style="white-space: pre-wrap;">{{ \Illuminate\Support\Str::limit($note->content, 300) }}</div>
                        </div>
                    @empty
                        <div class="small text-muted">Belum ada catatan. Tambahkan info yang sering ditanyakan tapi belum ada di FAQ.</div>
                    @endforelse
                </div>
            </div>
        </div>
    </div>

    {{-- Modal catatan (tambah / edit / dari pertanyaan belum terjawab) --}}
    <div class="modal fade" id="note-modal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-lg">
            <form method="POST" class="modal-content" id="note-form" data-create="{{ route('superadmin.tools.inbox.agent.notes.store') }}">
                @csrf
                <input type="hidden" name="_method" value="POST" id="note-method">
                <input type="hidden" name="unanswered_id" value="" id="note-unanswered">
                <div class="modal-header">
                    <h6 class="modal-title" id="note-heading">Tambah catatan</h6>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
                </div>
                <div class="modal-body">
                    <div class="alert alert-info small py-2 d-none" id="note-hint"></div>
                    <label class="form-label small text-muted mb-1" for="note-title">Judul topik</label>
                    <input type="text" name="title" id="note-title" maxlength="{{ AiKnowledgeNote::MAX_TITLE }}" class="form-control form-control-sm mb-3" required>
                    <label class="form-label small text-muted mb-1" for="note-content">Isi (fakta yang boleh dipakai agent)</label>
                    <textarea name="content" id="note-content" rows="7" maxlength="{{ AiKnowledgeNote::MAX_CONTENT }}" class="form-control form-control-sm mb-3" required></textarea>
                    <div class="d-flex flex-wrap gap-3 align-items-center">
                        <div class="form-check">
                            <input type="hidden" name="is_active" value="0">
                            <input class="form-check-input" type="checkbox" name="is_active" value="1" id="note-active" checked>
                            <label class="form-check-label small" for="note-active">Aktif (dipakai agent)</label>
                        </div>
                        <div class="d-flex align-items-center gap-2">
                            <label class="small text-muted" for="note-sort">Urutan</label>
                            <input type="number" name="sort_order" id="note-sort" min="0" max="9999" value="0" class="form-control form-control-sm" style="width: 90px">
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Batal</button>
                    <button type="submit" class="btn btn-sm btn-primary"><i class="ri-save-line"></i> Simpan</button>
                </div>
            </form>
        </div>
    </div>
@endsection

@push('scripts')
    <script>
        (() => {
            const csrf = document.querySelector('meta[name="csrf-token"]').content;
            const post = async (url, body = null) => {
                const response = await fetch(url, {
                    method: 'POST',
                    headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf },
                    body: body ? JSON.stringify(body) : null,
                });
                const data = await response.json().catch(() => ({}));
                return { ok: response.ok, data };
            };

            // Coba tanya AI
            const testForm = document.getElementById('test-form');
            const answer = document.getElementById('test-answer');
            testForm?.addEventListener('submit', async (event) => {
                event.preventDefault();
                const button = document.getElementById('test-button');
                button.disabled = true;
                answer.classList.remove('d-none', 'text-warning-emphasis');
                answer.textContent = 'Agent sedang menjawab...';
                try {
                    const { ok, data } = await post(testForm.dataset.url, { question: document.getElementById('test-question').value });
                    answer.textContent = ok ? data.text : (data.message || 'Gagal mendapat jawaban.');
                    if (!ok || data.handoff) answer.classList.add('text-warning-emphasis');
                } catch (e) {
                    answer.textContent = 'Koneksi terputus. Coba lagi.';
                } finally {
                    button.disabled = false;
                }
            });

            // Modal catatan
            const modalEl = document.getElementById('note-modal');
            const form = document.getElementById('note-form');
            const fill = ({ action, method, heading, title = '', content = '', active = true, sort = 0, unanswered = '', hint = '' }) => {
                form.action = action;
                document.getElementById('note-method').value = method;
                document.getElementById('note-heading').textContent = heading;
                document.getElementById('note-title').value = title;
                document.getElementById('note-content').value = content;
                document.getElementById('note-active').checked = active;
                document.getElementById('note-sort').value = sort;
                document.getElementById('note-unanswered').value = unanswered;
                const hintEl = document.getElementById('note-hint');
                hintEl.textContent = hint;
                hintEl.classList.toggle('d-none', !hint);
            };

            modalEl?.addEventListener('show.bs.modal', (event) => {
                const trigger = event.relatedTarget;
                if (!trigger) return; // dibuka dari "Jadikan pengetahuan"
                if (trigger.dataset.mode === 'edit') {
                    fill({ action: trigger.dataset.action, method: 'PUT', heading: 'Edit catatan', title: trigger.dataset.title,
                        content: trigger.dataset.content, active: trigger.dataset.active === '1', sort: trigger.dataset.sort });
                } else {
                    fill({ action: form.dataset.create, method: 'POST', heading: 'Tambah catatan' });
                }
            });

            document.querySelectorAll('.js-suggest').forEach((button) => button.addEventListener('click', async () => {
                button.disabled = true;
                try {
                    const { ok, data } = await post(button.dataset.url);
                    if (!ok) throw new Error(data.message || 'Gagal');
                    fill({ action: form.dataset.create, method: 'POST', heading: 'Jadikan pengetahuan', title: data.title || '', content: data.content || '',
                        unanswered: button.dataset.id,
                        hint: data.has_answer ? 'Draf disusun AI dari jawaban admin. Periksa dan rapikan dulu sebelum disimpan.' : 'Belum ada jawaban admin di percakapan ini. Tulis jawabannya sendiri di bawah.' });
                    bootstrap.Modal.getOrCreateInstance(modalEl).show();
                } catch (e) {
                    alert('Belum bisa membuat draf: ' + e.message);
                } finally {
                    button.disabled = false;
                }
            }));
        })();
    </script>
@endpush
