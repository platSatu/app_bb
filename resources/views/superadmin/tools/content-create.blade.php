@extends('layouts.dashboard')

@section('title', 'Posting Baru')
@section('page-section', 'Tools')

{{--
    Posting Baru: unggah konten sendiri seperti di Instagram, lalu diposting sekarang / terjadwal ke beberapa akun
    sekaligus (ContentController@store). Format dikenali dari file: 1 gambar = Gambar, 2+ gambar = Carousel, video = Reels.
    Ukuran gambar (1:1, 4:5, 1.91:1, Asli) dipotong di browser sebelum diunggah; posisi potongan bisa digeser per slide.
--}}
@php
    $privacyLabels = ['PUBLIC_TO_EVERYONE' => 'Publik', 'MUTUAL_FOLLOW_FRIENDS' => 'Teman (saling ikuti)', 'FOLLOWER_OF_CREATOR' => 'Pengikut', 'SELF_ONLY' => 'Hanya saya'];
    $tiktok = $accounts->where('platform', 'tiktok');
    $tiktokOptions = $tiktok->flatMap(fn ($a) => $a->tiktokPrivacyOptions())->unique()->values();
    $formats = collect(\App\Models\ContentPost::FORMATS)->map(fn ($f) => ['label' => $f[0], 'platforms' => $f[2]]);
    $oldAccounts = (array) old('accounts', $accounts->where('is_default', true)->modelKeys() ?: $accounts->modelKeys());
    $profile = $accounts->firstWhere('platform', 'instagram') ?? $accounts->first();
@endphp

@push('styles')
    <style>
        .pc-drop { border: 2px dashed var(--bs-border-color, #dee2e6); border-radius: 1rem; padding: 2.25rem 1rem; text-align: center; cursor: pointer; transition: .15s; background: var(--bs-tertiary-bg, #f8f9fa); }
        .pc-drop:hover, .pc-drop.is-over { border-color: var(--bs-primary); background: rgba(var(--bs-primary-rgb), .06); }
        .pc-drop i { font-size: 2.5rem; color: var(--bs-primary); }
        .pc-thumbs { display: flex; flex-wrap: wrap; gap: .5rem; margin-top: .75rem; }
        .pc-thumb { position: relative; width: 76px; height: 95px; border-radius: .5rem; overflow: hidden; background: #111; cursor: grab; border: 2px solid transparent; }
        .pc-thumb.is-active { border-color: var(--bs-primary); }
        .pc-thumb img, .pc-thumb video { width: 100%; height: 100%; object-fit: cover; pointer-events: none; }
        .pc-thumb .pc-no { position: absolute; left: 4px; top: 4px; background: rgba(0,0,0,.6); color: #fff; font-size: .7rem; border-radius: 99px; padding: 0 .4rem; }
        .pc-thumb .pc-del { position: absolute; right: 3px; top: 3px; width: 22px; height: 22px; border: 0; border-radius: 50%; background: rgba(0,0,0,.65); color: #fff; font-size: .8rem; line-height: 22px; padding: 0; }
        .pc-phone { max-width: 380px; margin: 0 auto; border: 1px solid var(--bs-border-color, #dee2e6); border-radius: 1rem; overflow: hidden; background: var(--bs-body-bg, #fff); }
        .pc-phone-head { display: flex; align-items: center; gap: .5rem; padding: .6rem .75rem; font-weight: 600; font-size: .9rem; }
        .pc-ava { width: 32px; height: 32px; border-radius: 50%; object-fit: cover; background: #e2453a; color: #fff; display: grid; place-items: center; font-size: .8rem; }
        .pc-stage { position: relative; aspect-ratio: 4 / 5; background: #111; overflow: hidden; touch-action: none; max-height: 70vh; margin: 0 auto; }
        .pc-stage img, .pc-stage video { width: 100%; height: 100%; object-fit: cover; display: block; user-select: none; -webkit-user-drag: none; }
        .pc-stage.is-movable img { cursor: grab; }
        .pc-stage.is-moving img { cursor: grabbing; }
        .pc-stage video { object-fit: contain; }
        .pc-hint { position: absolute; left: 50%; bottom: 10px; transform: translateX(-50%); background: rgba(0,0,0,.6); color: #fff; font-size: .72rem; border-radius: 99px; padding: .15rem .6rem; pointer-events: none; white-space: nowrap; }
        .pc-ratio .btn { min-width: 64px; }
        .pc-stage .pc-empty { position: absolute; inset: 0; display: grid; place-items: center; color: #9aa; font-size: .9rem; text-align: center; padding: 1rem; }
        .pc-nav { position: absolute; top: 50%; transform: translateY(-50%); width: 30px; height: 30px; border-radius: 50%; border: 0; background: rgba(255,255,255,.85); color: #222; display: none; }
        .pc-nav.prev { left: 8px; } .pc-nav.next { right: 8px; }
        .pc-count { position: absolute; right: 10px; top: 10px; background: rgba(0,0,0,.6); color: #fff; font-size: .75rem; border-radius: 99px; padding: .1rem .55rem; display: none; }
        .pc-dots { display: flex; justify-content: center; gap: 4px; padding: .5rem 0 0; min-height: 14px; }
        .pc-dots span { width: 6px; height: 6px; border-radius: 50%; background: var(--bs-border-color, #ccc); }
        .pc-dots span.on { background: var(--bs-primary); }
        .pc-actions { display: flex; gap: .9rem; padding: .35rem .75rem 0; font-size: 1.35rem; }
        .pc-caption { padding: .4rem .75rem .9rem; font-size: .88rem; white-space: pre-wrap; word-break: break-word; max-height: 9.5rem; overflow: auto; }
        .pc-caption .tags { color: #00376b; }
        .pc-acc { display: flex; align-items: center; gap: .6rem; padding: .55rem .75rem; border: 1px solid var(--bs-border-color, #dee2e6); border-radius: .75rem; cursor: pointer; margin-bottom: .5rem; }
        .pc-acc:has(input:checked) { border-color: var(--bs-primary); background: rgba(var(--bs-primary-rgb), .05); }
        .pc-acc.is-off { opacity: .45; cursor: not-allowed; }
        .pc-acc i { font-size: 1.35rem; }
        .pc-when { display: grid; grid-template-columns: 1fr 1fr; gap: .5rem; }
        .pc-when label { border: 1px solid var(--bs-border-color, #dee2e6); border-radius: .75rem; padding: .65rem .75rem; cursor: pointer; }
        .pc-when label:has(input:checked) { border-color: var(--bs-primary); background: rgba(var(--bs-primary-rgb), .05); }
    </style>
@endpush

@section('content')
    @include('superadmin.tools.partials.content-tabs', ['active' => 'create'])

    @if ($errors->any())
        <div class="alert alert-danger"><i class="ri-error-warning-line"></i> {{ $errors->first() }}</div>
    @endif

    @if ($accounts->isEmpty())
        <div class="alert alert-warning">Belum ada akun sosmed yang tersambung. Sambungkan dulu di <a href="{{ route('superadmin.tools.social.index') }}">Akun Sosmed</a>.</div>
    @endif

    <form method="POST" action="{{ route('superadmin.tools.content.store') }}" enctype="multipart/form-data" id="pc-form">
        @csrf
        <input type="hidden" name="format" id="pc-format" value="{{ old('format') }}">
        <input type="file" name="files[]" id="pc-files" class="d-none" multiple accept="image/jpeg,image/png,image/webp,video/mp4,video/quicktime">

        <div class="row g-4">
            {{-- Kiri: media + pratinjau --}}
            <div class="col-12 col-lg-6">
                <div class="card h-100">
                    <div class="card-body">
                        <h5 class="card-title mb-1">1. Pilih foto atau video</h5>
                        <p class="text-muted small mb-3">Seret file ke sini atau klik. 1 foto = Gambar, 2–{{ $maxSlides }} foto = Carousel, 1 video = Reels. Geser kotak kecil untuk mengubah urutan.</p>

                        <div class="pc-drop" id="pc-drop" role="button" tabindex="0">
                            <i class="ri-image-add-line"></i>
                            <div class="fw-semibold mt-1">Tarik foto / video ke sini</div>
                            <div class="small text-muted">atau klik untuk memilih · JPG, PNG, WEBP (maks 8 MB) · MP4/MOV (maks 300 MB)</div>
                        </div>
                        <div class="pc-thumbs" id="pc-thumbs"></div>
                        <div class="small mt-2" id="pc-format-label"></div>

                        <hr>
                        <div class="d-flex flex-wrap align-items-center justify-content-center gap-2 mb-2">
                            <span class="small text-muted">Pratinjau</span>
                            <div class="btn-group btn-group-sm pc-ratio" id="pc-ratio" role="group" aria-label="Ukuran gambar">
                                <button type="button" class="btn btn-outline-secondary" data-ratio="1:1"><i class="ri-checkbox-blank-line"></i> 1:1</button>
                                <button type="button" class="btn btn-outline-secondary active" data-ratio="4:5"><i class="ri-smartphone-line"></i> 4:5</button>
                                <button type="button" class="btn btn-outline-secondary" data-ratio="1.91:1"><i class="ri-rectangle-line"></i> 1.91:1</button>
                                <button type="button" class="btn btn-outline-secondary" data-ratio="asli"><i class="ri-image-line"></i> Asli</button>
                            </div>
                        </div>
                        <div class="pc-phone">
                            <div class="pc-phone-head">
                                @if ($profile?->avatar_url)
                                    <img class="pc-ava" src="{{ $profile->avatar_url }}" alt="">
                                @else
                                    <span class="pc-ava">bb</span>
                                @endif
                                <span>{{ $profile?->username ?: ($profile?->name ?: config('app.name')) }}</span>
                            </div>
                            <div class="pc-stage" id="pc-stage">
                                <div class="pc-empty">Foto atau video Anda tampil di sini</div>
                                <button type="button" class="pc-nav prev" data-step="-1" aria-label="Sebelumnya"><i class="ri-arrow-left-s-line"></i></button>
                                <button type="button" class="pc-nav next" data-step="1" aria-label="Berikutnya"><i class="ri-arrow-right-s-line"></i></button>
                                <span class="pc-count"></span>
                                <span class="pc-hint" style="display:none"><i class="ri-drag-move-line"></i> Geser untuk atur posisi</span>
                            </div>
                            <div class="pc-dots" id="pc-dots"></div>
                            <div class="pc-actions text-body"><i class="ri-heart-line"></i><i class="ri-chat-3-line"></i><i class="ri-send-plane-line"></i></div>
                            <div class="pc-caption" id="pc-caption-preview"><span class="text-muted">Caption tampil di sini…</span></div>
                        </div>
                    </div>
                </div>
            </div>

            {{-- Kanan: caption, akun, waktu --}}
            <div class="col-12 col-lg-6">
                <div class="card mb-3">
                    <div class="card-body">
                        <h5 class="card-title mb-3">2. Tulis caption</h5>
                        <textarea name="caption" id="pc-caption" rows="7" class="form-control" maxlength="2000" placeholder="Ceritakan isi konten Anda…">{{ old('caption') }}</textarea>
                        <div class="d-flex justify-content-end small text-muted mt-1"><span id="pc-caption-count">0</span>/2000</div>
                        <label class="form-label small text-muted mb-1 mt-2">Hashtag (maks 12)</label>
                        <input type="text" name="hashtags" id="pc-hashtags" class="form-control" maxlength="1000" placeholder="#bizbos #tipskursus" value="{{ old('hashtags') }}">
                    </div>
                </div>

                <div class="card mb-3">
                    <div class="card-body">
                        <h5 class="card-title mb-1">3. Posting ke</h5>
                        <p class="text-muted small mb-3">Satu kali unggah untuk semua akun yang dicentang.</p>
                        @foreach ($accounts as $account)
                            <label class="pc-acc" data-platform="{{ $account->platform }}">
                                <input class="form-check-input m-0" type="checkbox" name="accounts[]" value="{{ $account->id }}" @checked(in_array($account->id, $oldAccounts, true))>
                                <i class="{{ $account->platformIcon() }}" style="color: {{ $account->platformColor() }}"></i>
                                <span class="flex-grow-1"><b>{{ $account->platformLabel() }}</b> <span class="text-muted">· {{ $account->displayName() }}</span></span>
                                <small class="text-muted pc-acc-note"></small>
                            </label>
                        @endforeach

                        @if ($tiktok->isNotEmpty())
                            <div class="border rounded p-2 mt-2 small" id="pc-tiktok">
                                <div class="d-flex flex-wrap align-items-center gap-2">
                                    <span><i class="ri-tiktok-line"></i> Privasi TikTok</span>
                                    <select name="tiktok_privacy" class="form-select form-select-sm w-auto">
                                        <option value="">Pilih…</option>
                                        @foreach ($tiktokOptions as $option)
                                            <option value="{{ $option }}" @selected(old('tiktok_privacy') === $option)>{{ $privacyLabels[$option] ?? $option }}</option>
                                        @endforeach
                                    </select>
                                    <label><input type="checkbox" class="form-check-input" name="tiktok_comment" value="1" @checked(old('tiktok_comment', true))> Izinkan komentar</label>
                                    <span class="pc-video-only"><label><input type="checkbox" class="form-check-input" name="tiktok_duet" value="1"> Duet</label>
                                        <label class="ms-2"><input type="checkbox" class="form-check-input" name="tiktok_stitch" value="1"> Stitch</label></span>
                                </div>
                                <div class="text-muted mt-1">Dengan memposting ke TikTok, Anda menyetujui
                                    <a href="https://www.tiktok.com/legal/page/global/music-usage-confirmation/en" target="_blank" rel="noopener noreferrer">Music Usage Confirmation</a> TikTok.</div>
                            </div>
                        @endif
                    </div>
                </div>

                <div class="card">
                    <div class="card-body">
                        <h5 class="card-title mb-3">4. Kapan diposting?</h5>
                        <div class="pc-when">
                            <label><input class="form-check-input me-1" type="radio" name="when" value="now" @checked(old('when', 'now') === 'now')> <b>Sekarang</b><div class="small text-muted">Tayang dalam 1–2 menit</div></label>
                            <label><input class="form-check-input me-1" type="radio" name="when" value="later" @checked(old('when') === 'later')> <b>Jadwalkan</b><div class="small text-muted">Pilih tanggal &amp; jam</div></label>
                        </div>
                        <input type="datetime-local" name="publish_at" id="pc-at" class="form-control mt-2" value="{{ old('publish_at') }}"
                            min="{{ now()->addMinutes(5)->format('Y-m-d\TH:i') }}" max="{{ now()->addDays(74)->format('Y-m-d\TH:i') }}">
                        <button type="submit" class="btn btn-primary btn-lg w-100 mt-3" id="pc-submit" @disabled($accounts->isEmpty())>
                            <i class="ri-send-plane-2-line me-1"></i> <span>Posting sekarang</span></button>
                        <div class="small text-muted mt-2 text-center">Hasil tiap akun bisa dicek di tab Konten.</div>
                    </div>
                </div>
            </div>
        </div>
    </form>
@endsection

@push('scripts')
    <script>
        (() => {
            const MAX = {{ $maxSlides }};
            const FORMATS = @json($formats);
            const form = document.getElementById('pc-form');
            const input = document.getElementById('pc-files');
            const drop = document.getElementById('pc-drop');
            const thumbs = document.getElementById('pc-thumbs');
            const stage = document.getElementById('pc-stage');
            const dots = document.getElementById('pc-dots');
            const formatInput = document.getElementById('pc-format');
            const formatLabel = document.getElementById('pc-format-label');
            const caption = document.getElementById('pc-caption');
            const hashtags = document.getElementById('pc-hashtags');
            const at = document.getElementById('pc-at');
            const submit = document.getElementById('pc-submit');
            const RATIOS = { '1:1': 1, '4:5': 4 / 5, '1.91:1': 1.91 };
            const MAX_SIDE = 2160;
            let ratio = '4:5';
            let files = [];
            let urls = [];
            let current = 0;
            let dragFrom = null;

            const isVideo = (f) => f.type.startsWith('video/');
            const meta = (f) => (f._pc ??= { x: 0.5, y: 0.5, w: 0, h: 0 });
            const target = (f) => (ratio === 'asli' ? (meta(f).w / meta(f).h || 4 / 5) : RATIOS[ratio]);
            const loadSize = (f, url) => new Promise((done) => {
                if (isVideo(f) || meta(f).w) return done();
                const img = new Image();
                img.onload = () => { meta(f).w = img.naturalWidth; meta(f).h = img.naturalHeight; done(); };
                img.onerror = done;
                img.src = url;
            });
            const format = () => !files.length ? '' : (isVideo(files[0]) ? 'reel' : (files.length > 1 ? 'carousel' : 'image'));

            function add(list) {
                let incoming = Array.from(list).filter((f) => f.type.startsWith('image/') || isVideo(f));
                if (incoming.some(isVideo)) {
                    // Video selalu sendirian (Reels): ganti semua dengan video pertama.
                    files = [incoming.find(isVideo)];
                } else {
                    files = files.filter((f) => !isVideo(f)).concat(incoming).slice(0, MAX);
                }
                current = Math.min(current, Math.max(files.length - 1, 0));
                render();
            }

            /** Potong gambar sesuai ukuran & posisi pilihan, jadi JPEG (video dan "Asli" tidak diubah). */
            function crop(f, url) {
                if (isVideo(f) || ratio === 'asli' || !meta(f).w) return Promise.resolve(f);
                const { w, h, x, y } = meta(f);
                const r = RATIOS[ratio];
                const [cw, ch] = w / h > r ? [h * r, h] : [w, w / r];
                const scale = Math.min(1, MAX_SIDE / Math.max(cw, ch));
                const canvas = document.createElement('canvas');
                canvas.width = Math.round(cw * scale);
                canvas.height = Math.round(ch * scale);
                return new Promise((done) => {
                    const img = new Image();
                    img.onload = () => {
                        const ctx = canvas.getContext('2d');
                        ctx.fillStyle = '#fff';
                        ctx.fillRect(0, 0, canvas.width, canvas.height);
                        ctx.drawImage(img, (w - cw) * x, (h - ch) * y, cw, ch, 0, 0, canvas.width, canvas.height);
                        canvas.toBlob((blob) => done(blob ? new File([blob], f.name.replace(/\.\w+$/, '') + '.jpg', { type: 'image/jpeg' }) : f), 'image/jpeg', 0.92);
                    };
                    img.onerror = () => done(f);
                    img.src = url;
                });
            }

            function sync() {
                const dt = new DataTransfer();
                files.forEach((f) => dt.items.add(f));
                input.files = dt.files;
                formatInput.value = format();
            }

            function render() {
                urls.forEach((u) => URL.revokeObjectURL(u));
                urls = files.map((f) => URL.createObjectURL(f));
                sync();
                Promise.all(files.map((f, i) => loadSize(f, urls[i]))).then(() => {
                    show();
                    thumbs.querySelectorAll('.pc-thumb').forEach((el, i) => { if (!isVideo(files[i])) el.style.aspectRatio = String(target(files[0])); });
                });

                thumbs.innerHTML = '';
                files.forEach((f, i) => {
                    const el = document.createElement('div');
                    el.className = 'pc-thumb' + (i === current ? ' is-active' : '');
                    el.draggable = true;
                    // Kotak kecil mengikuti ukuran pilihan (video selalu potret).
                    el.style.height = 'auto';
                    el.style.aspectRatio = isVideo(f) ? '9 / 16' : String(target(files[0]));
                    el.innerHTML = (isVideo(f) ? `<video src="${urls[i]}" muted></video>` : `<img src="${urls[i]}" alt="">`)
                        + `<span class="pc-no">${i + 1}</span><button type="button" class="pc-del" aria-label="Hapus">✕</button>`;
                    const img = el.querySelector('img');
                    if (img) img.style.objectPosition = `${meta(f).x * 100}% ${meta(f).y * 100}%`;
                    el.addEventListener('click', (e) => {
                        if (e.target.closest('.pc-del')) { files.splice(i, 1); current = Math.max(0, Math.min(current, files.length - 1)); render(); return; }
                        current = i; render();
                    });
                    el.addEventListener('dragstart', () => { dragFrom = i; });
                    el.addEventListener('dragover', (e) => e.preventDefault());
                    el.addEventListener('drop', (e) => {
                        e.preventDefault(); e.stopPropagation();
                        if (dragFrom === null || dragFrom === i) return;
                        const [moved] = files.splice(dragFrom, 1);
                        files.splice(i, 0, moved);
                        current = i; dragFrom = null; render();
                    });
                    thumbs.appendChild(el);
                });

                const fmt = format();
                formatLabel.innerHTML = fmt ? `<span class="badge bg-primary-subtle text-primary">${FORMATS[fmt].label}</span> <span class="text-muted">${files.length} file${fmt === 'carousel' ? ' · maks ' + MAX : ''}</span>` : '';
                show();
                accounts();
            }

            function show() {
                stage.querySelectorAll('img, video').forEach((el) => el.remove());
                stage.querySelector('.pc-empty').style.display = files.length ? 'none' : '';
                const f = files[current];
                const video = f && isVideo(f);
                document.getElementById('pc-ratio').style.display = video ? 'none' : '';
                // Carousel Instagram: semua slide memakai ukuran slide pertama.
                stage.style.aspectRatio = video ? '9 / 16' : String(files.length ? target(files[0]) : 4 / 5);
                let movable = false;
                if (f) {
                    const el = document.createElement(video ? 'video' : 'img');
                    el.src = urls[current];
                    el.draggable = false;
                    if (video) { el.controls = true; el.playsInline = true; el.muted = true; }
                    else {
                        el.style.objectPosition = `${meta(f).x * 100}% ${meta(f).y * 100}%`;
                        el.style.objectFit = ratio === 'asli' ? 'contain' : 'cover';
                        movable = ratio !== 'asli' && meta(f).w > 0 && Math.abs(meta(f).w / meta(f).h - RATIOS[ratio]) > 0.01;
                    }
                    stage.prepend(el);
                }
                stage.classList.toggle('is-movable', movable);
                stage.querySelector('.pc-hint').style.display = movable ? '' : 'none';
                const many = files.length > 1;
                stage.querySelectorAll('.pc-nav').forEach((b) => { b.style.display = many ? 'block' : 'none'; });
                const count = stage.querySelector('.pc-count');
                count.style.display = many ? 'block' : 'none';
                count.textContent = `${current + 1}/${files.length}`;
                dots.innerHTML = many ? files.map((_, i) => `<span class="${i === current ? 'on' : ''}"></span>`).join('') : '';
            }

            function accounts() {
                const fmt = format();
                document.querySelectorAll('.pc-acc').forEach((row) => {
                    const ok = !fmt || FORMATS[fmt].platforms.includes(row.dataset.platform);
                    const box = row.querySelector('input');
                    row.classList.toggle('is-off', !ok);
                    box.disabled = !ok;
                    if (!ok) box.checked = false;
                    row.querySelector('.pc-acc-note').textContent = ok ? '' : 'hanya video';
                });
                const tiktok = document.getElementById('pc-tiktok');
                if (tiktok) {
                    const on = !!document.querySelector('.pc-acc[data-platform="tiktok"] input:checked');
                    tiktok.style.display = on ? '' : 'none';
                    tiktok.querySelector('select').required = on;
                    tiktok.querySelector('.pc-video-only').style.display = fmt === 'reel' ? '' : 'none';
                }
            }

            function preview() {
                const esc = (s) => s.replace(/[&<>]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;' }[c]));
                const text = caption.value.trim();
                const tags = hashtags.value.trim();
                document.getElementById('pc-caption-count').textContent = caption.value.length;
                document.getElementById('pc-caption-preview').innerHTML = text || tags
                    ? `<b>{{ e($profile?->username ?: config('app.name')) }}</b> ${esc(text)}${tags ? `\n\n<span class="tags">${esc(tags)}</span>` : ''}`
                    : '<span class="text-muted">Caption tampil di sini…</span>';
            }

            function when() {
                const later = form.querySelector('input[name="when"]:checked')?.value === 'later';
                at.style.display = later ? '' : 'none';
                at.required = later;
                submit.querySelector('span').textContent = later ? 'Jadwalkan' : 'Posting sekarang';
            }

            document.querySelectorAll('#pc-ratio [data-ratio]').forEach((b) => b.addEventListener('click', () => {
                ratio = b.dataset.ratio;
                document.querySelectorAll('#pc-ratio .btn').forEach((x) => x.classList.toggle('active', x === b));
                render();
            }));

            // Geser posisi potongan: tarik gambar di pratinjau (mouse / jari).
            let drag = null;
            stage.addEventListener('pointerdown', (e) => {
                const f = files[current];
                if (!stage.classList.contains('is-movable') || e.target.closest('.pc-nav')) return;
                const box = stage.getBoundingClientRect();
                const scale = Math.max(box.width / meta(f).w, box.height / meta(f).h);
                drag = { f, sx: e.clientX, sy: e.clientY, x: meta(f).x, y: meta(f).y,
                    ox: meta(f).w * scale - box.width, oy: meta(f).h * scale - box.height };
                stage.classList.add('is-moving');
                stage.setPointerCapture(e.pointerId);
            });
            stage.addEventListener('pointermove', (e) => {
                if (!drag) return;
                const clamp = (v) => Math.min(1, Math.max(0, v));
                if (drag.ox > 1) meta(drag.f).x = clamp(drag.x - (e.clientX - drag.sx) / drag.ox);
                if (drag.oy > 1) meta(drag.f).y = clamp(drag.y - (e.clientY - drag.sy) / drag.oy);
                const img = stage.querySelector('img');
                if (img) img.style.objectPosition = `${meta(drag.f).x * 100}% ${meta(drag.f).y * 100}%`;
            });
            ['pointerup', 'pointercancel'].forEach((ev) => stage.addEventListener(ev, () => {
                if (drag) render(); // kotak kecil ikut posisi baru
                drag = null;
                stage.classList.remove('is-moving');
            }));

            drop.addEventListener('click', () => input.click());
            drop.addEventListener('keydown', (e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); input.click(); } });
            ['dragenter', 'dragover'].forEach((ev) => drop.addEventListener(ev, (e) => { e.preventDefault(); drop.classList.add('is-over'); }));
            ['dragleave', 'drop'].forEach((ev) => drop.addEventListener(ev, (e) => { e.preventDefault(); drop.classList.remove('is-over'); }));
            drop.addEventListener('drop', (e) => add(e.dataTransfer.files));
            input.addEventListener('change', () => add(input.files));
            stage.querySelectorAll('.pc-nav').forEach((b) => b.addEventListener('click', () => {
                current = (current + Number(b.dataset.step) + files.length) % files.length; render();
            }));
            document.querySelectorAll('.pc-acc input').forEach((b) => b.addEventListener('change', accounts));
            form.querySelectorAll('input[name="when"]').forEach((r) => r.addEventListener('change', when));
            caption.addEventListener('input', preview);
            hashtags.addEventListener('input', preview);

            form.addEventListener('submit', (e) => {
                if (!files.length) { e.preventDefault(); alert('Pilih foto atau video dulu.'); return; }
                if (!form.querySelector('input[name="accounts[]"]:checked')) { e.preventDefault(); alert('Centang minimal satu akun tujuan.'); return; }
                e.preventDefault();
                submit.disabled = true;
                submit.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Menyiapkan & mengunggah…';
                // Potong sesuai ukuran pilihan, lalu kirim file hasil potongan (urutan tetap).
                Promise.all(files.map((f, i) => crop(f, urls[i]))).then((ready) => {
                    const dt = new DataTransfer();
                    ready.forEach((f) => dt.items.add(f));
                    input.files = dt.files;
                    formatInput.value = format();
                    form.submit();
                });
            });

            render();
            preview();
            when();
        })();
    </script>
@endpush
