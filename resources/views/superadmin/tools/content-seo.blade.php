@extends('layouts.dashboard')

@section('title', 'SEO & Kompetitor')
@section('page-section', 'Tools')

@php
    use App\Models\MarketingStudy;

    $draftStatus = [
        'writing' => ['Sedang ditulis', 'bg-info-subtle text-info-emphasis'],
        'ready' => ['Siap ditinjau', 'bg-success-subtle text-success'],
        'failed' => ['Gagal', 'bg-danger-subtle text-danger'],
        'exported' => ['Sudah di Website', 'bg-primary-subtle text-primary'],
    ];
    $host = fn (?string $url) => preg_replace('/^www\./', '', (string) parse_url((string) $url, PHP_URL_HOST));
@endphp

@section('content')
    <ul class="nav nav-tabs mb-3">
        <li class="nav-item"><a class="nav-link" href="{{ route('superadmin.tools.content.index') }}"><i class="ri-calendar-schedule-line me-1"></i>Konten</a></li>
        <li class="nav-item"><a class="nav-link" href="{{ route('superadmin.tools.content.settings') }}"><i class="ri-robot-2-line me-1"></i>Buat Rencana & Pengaturan</a></li>
        <li class="nav-item"><a class="nav-link" href="{{ route('superadmin.tools.content.research.index') }}"><i class="ri-search-eye-line me-1"></i>Riset</a></li>
        <li class="nav-item"><a class="nav-link active" href="{{ route('superadmin.tools.content.seo.index') }}"><i class="ri-line-chart-line me-1"></i>SEO & Kompetitor</a></li>
        <li class="nav-item"><a class="nav-link" href="{{ route('superadmin.tools.social.index') }}"><i class="ri-share-line me-1"></i>Akun Sosmed</a></li>
    </ul>

    @if ($errors->any())
        <div class="alert alert-danger"><i class="ri-error-warning-line"></i> {{ $errors->first() }}</div>
    @endif

    <div class="card mb-3">
        <div class="card-body d-flex flex-wrap align-items-center gap-3">
            <span class="d-inline-flex align-items-center justify-content-center rounded-circle bg-primary-subtle text-primary flex-shrink-0" style="width: 48px; height: 48px;">
                <i class="ri-line-chart-line fs-4"></i>
            </span>
            <div class="flex-grow-1" style="min-width: 240px;">
                <h6 class="mb-1">SEO & Kompetitor</h6>
                <div class="small text-muted">Agent mencari kata kunci yang diketik pemilik kursus & bimbel di Google, menulis draf artikel blog, dan membandingkan bizbos dengan aplikasi lain.
                    Setiap temuan disertai sumber yang benar-benar dibuka; yang tidak bisa dibuktikan dibuang. Semua hanya usulan: tidak ada yang tayang sebelum Anda periksa.</div>
            </div>
            @if ($running)
                <div class="text-center">
                    <div class="spinner-border spinner-border-sm text-primary" role="status"></div>
                    <div class="small text-muted mt-1">Agent sedang bekerja…</div>
                </div>
            @endif
        </div>
    </div>

    <div class="row g-3">
        {{-- ============================================================ 2b · Kata kunci SEO --}}
        <div class="col-xl-6">
            <div class="card h-100">
                <div class="card-body">
                    <div class="d-flex align-items-center gap-2 mb-1">
                        <h6 class="mb-0"><i class="ri-key-2-line text-primary"></i> Kata kunci SEO</h6>
                        @if ($seoList->count() > 1)
                            <div class="dropdown ms-auto">
                                <button class="btn btn-sm btn-light dropdown-toggle" data-bs-toggle="dropdown">Riwayat</button>
                                <ul class="dropdown-menu dropdown-menu-end small">
                                    @foreach ($seoList as $item)
                                        <li><a class="dropdown-item {{ $seoStudy?->id === $item->id ? 'active' : '' }}" href="{{ route('superadmin.tools.content.seo.index', ['seo' => $item->id, 'competitor' => $competitorStudy?->id]) }}">
                                            {{ $item->created_at->locale('id')->translatedFormat('d M Y H:i') }} · {{ $item->status === 'ready' ? count((array) $item->items).' kata kunci' : ($item->isRunning() ? 'berjalan' : 'gagal') }}</a></li>
                                    @endforeach
                                </ul>
                            </div>
                        @endif
                    </div>
                    <p class="small text-muted">Apa yang dicari calon pelanggan di Google, lalu dijadikan artikel blog bizbos.id supaya mereka menemukan kita.</p>

                    <form method="POST" action="{{ route('superadmin.tools.content.seo.run') }}" class="d-flex gap-2 mb-3" onsubmit="this.querySelector('button').disabled = true;">
                        @csrf
                        <input type="hidden" name="type" value="seo">
                        <input type="text" name="input" maxlength="500" class="form-control form-control-sm" value="{{ old('type') === 'seo' ? old('input') : '' }}"
                            placeholder="Fokus (opsional), mis. bimbel SD, les musik, tagihan SPP">
                        <button type="submit" class="btn btn-sm btn-primary text-nowrap" @disabled($seoList->contains(fn ($s) => $s->isRunning()))><i class="ri-search-line"></i> Cari kata kunci</button>
                    </form>

                    @if ($seoStudy?->isRunning())
                        <div class="text-center text-muted small py-4"><div class="spinner-border spinner-border-sm text-primary"></div> Sedang mencari kata kunci…</div>
                    @elseif ($seoStudy?->status === 'failed' || ($seoStudy?->status === 'running'))
                        <div class="alert alert-warning small mb-0"><i class="ri-error-warning-line"></i> Riset {{ $seoStudy->created_at?->diffForHumans() }} belum berhasil: {{ $seoStudy->error ?: 'berhenti di tengah jalan.' }}</div>
                    @elseif ($seoStudy?->status === 'ready')
                        @if ($seoStudy->summary)
                            <div class="p-2 rounded bg-primary-subtle small mb-2"><i class="ri-sparkling-line"></i> {{ $seoStudy->summary }}</div>
                        @endif
                        <div class="small text-muted mb-2">
                            {{ $seoStudy->finished_at?->locale('id')->translatedFormat('d M Y H:i') }} · {{ $seoStudy->searches }} pencarian ·
                            <span title="Perkiraan AI dari banyaknya halaman yang membahas, bukan data volume pencarian Google.">"Minat" = perkiraan <i class="ri-information-line"></i></span>
                        </div>
                        <div class="list-group list-group-flush">
                            @foreach ((array) $seoStudy->items as $item)
                                @php
                                    $intent = MarketingStudy::INTENTS[$item['intent']] ?? MarketingStudy::INTENTS['informasi'];
                                    $interest = MarketingStudy::INTEREST[$item['interest']] ?? MarketingStudy::INTEREST['sedang'];
                                    $drafted = isset($draftedKeywords[$item['keyword']]);
                                @endphp
                                <div class="list-group-item px-0">
                                    <div class="d-flex flex-wrap align-items-center gap-2">
                                        <span class="fw-semibold">{{ $item['keyword'] }}</span>
                                        <span class="badge {{ $intent[1] }}">{{ $intent[0] }}</span>
                                        <span class="badge {{ $interest[1] }}">{{ $interest[0] }}</span>
                                        <form method="POST" action="{{ route('superadmin.tools.content.seo.write') }}" class="ms-auto"
                                            onsubmit="return {{ $drafted ? "confirm('Kata kunci ini sudah pernah dibuatkan draf. Tulis lagi?')" : 'true' }} && (this.querySelector('button').disabled = true);">
                                            @csrf
                                            <input type="hidden" name="keyword" value="{{ $item['keyword'] }}">
                                            <input type="hidden" name="title" value="{{ $item['title'] }}">
                                            <input type="hidden" name="study_id" value="{{ $seoStudy->id }}">
                                            <button type="submit" class="btn btn-sm {{ $drafted ? 'btn-outline-secondary' : 'btn-outline-primary' }}">
                                                <i class="ri-quill-pen-line"></i> {{ $drafted ? 'Tulis lagi' : 'Tulis artikel' }}
                                            </button>
                                        </form>
                                    </div>
                                    <div class="small mt-1"><i class="ri-article-line text-muted"></i> {{ $item['title'] }}</div>
                                    @if ($item['reason'])
                                        <div class="small text-muted">{{ $item['reason'] }}</div>
                                    @endif
                                    <div class="small mt-1">
                                        @foreach ($item['sources'] as $url)
                                            <a href="{{ $url }}" target="_blank" rel="noopener nofollow" class="badge bg-light text-dark border text-decoration-none me-1" title="{{ $seoStudy->sourceTitle($url) }}"><i class="ri-links-line"></i> {{ $host($url) }}</a>
                                        @endforeach
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    @else
                        <div class="text-center text-muted small py-4"><i class="ri-key-2-line fs-2 d-block mb-1"></i> Belum ada riset kata kunci. Klik <b>Cari kata kunci</b>.</div>
                    @endif

                    <details class="mt-3 small">
                        <summary class="text-muted">Punya kata kunci sendiri?</summary>
                        <form method="POST" action="{{ route('superadmin.tools.content.seo.write') }}" class="d-flex gap-2 mt-2" onsubmit="this.querySelector('button').disabled = true;">
                            @csrf
                            <input type="text" name="keyword" required minlength="3" maxlength="150" class="form-control form-control-sm" placeholder="mis. cara menagih spp les privat">
                            <button type="submit" class="btn btn-sm btn-outline-primary text-nowrap"><i class="ri-quill-pen-line"></i> Tulis artikel</button>
                        </form>
                    </details>
                </div>
            </div>
        </div>

        {{-- ============================================================ 2c · Banding kompetitor --}}
        <div class="col-xl-6">
            <div class="card h-100">
                <div class="card-body">
                    <div class="d-flex align-items-center gap-2 mb-1">
                        <h6 class="mb-0"><i class="ri-scales-3-line text-primary"></i> Banding kompetitor</h6>
                        @if ($competitorList->count() > 1)
                            <div class="dropdown ms-auto">
                                <button class="btn btn-sm btn-light dropdown-toggle" data-bs-toggle="dropdown">Riwayat</button>
                                <ul class="dropdown-menu dropdown-menu-end small">
                                    @foreach ($competitorList as $item)
                                        <li><a class="dropdown-item {{ $competitorStudy?->id === $item->id ? 'active' : '' }}" href="{{ route('superadmin.tools.content.seo.index', ['competitor' => $item->id, 'seo' => $seoStudy?->id]) }}">
                                            {{ $item->created_at->locale('id')->translatedFormat('d M Y H:i') }} · {{ $item->status === 'ready' ? count((array) $item->items).' aplikasi' : ($item->isRunning() ? 'berjalan' : 'gagal') }}</a></li>
                                    @endforeach
                                </ul>
                            </div>
                        @endif
                    </div>
                    <p class="small text-muted">Fitur & harga aplikasi lain dari situs mereka sendiri, dibandingkan dengan bizbos. Bisa disimpan sebagai bekal Agent Bizbos menjawab "apa bedanya?".</p>

                    <form method="POST" action="{{ route('superadmin.tools.content.seo.run') }}" class="d-flex gap-2 mb-3" onsubmit="this.querySelector('button').disabled = true;">
                        @csrf
                        <input type="hidden" name="type" value="competitor">
                        <input type="text" name="input" maxlength="500" class="form-control form-control-sm" value="{{ old('type') === 'competitor' ? old('input') : '' }}"
                            placeholder="Nama aplikasi (opsional, pisahkan koma). Kosong = agent mencari sendiri">
                        <button type="submit" class="btn btn-sm btn-primary text-nowrap" @disabled($competitorList->contains(fn ($s) => $s->isRunning()))><i class="ri-scales-3-line"></i> Bandingkan</button>
                    </form>

                    @if ($competitorStudy?->isRunning())
                        <div class="text-center text-muted small py-4"><div class="spinner-border spinner-border-sm text-primary"></div> Sedang membuka situs aplikasi lain…</div>
                    @elseif ($competitorStudy?->status === 'failed' || ($competitorStudy?->status === 'running'))
                        <div class="alert alert-warning small mb-0"><i class="ri-error-warning-line"></i> Riset {{ $competitorStudy->created_at?->diffForHumans() }} belum berhasil: {{ $competitorStudy->error ?: 'berhenti di tengah jalan.' }}</div>
                    @elseif ($competitorStudy?->status === 'ready')
                        @if ($competitorStudy->summary)
                            <div class="p-2 rounded bg-primary-subtle small mb-2"><i class="ri-sparkling-line"></i> {{ $competitorStudy->summary }}</div>
                        @endif
                        <div class="small text-muted mb-2">{{ $competitorStudy->finished_at?->locale('id')->translatedFormat('d M Y H:i') }} · {{ $competitorStudy->searches }} pencarian · info pihak lain bisa berubah sewaktu-waktu</div>

                        @foreach ((array) $competitorStudy->items as $item)
                            <div class="border rounded p-2 mb-2">
                                <div class="d-flex flex-wrap align-items-center gap-2">
                                    <span class="fw-semibold">{{ $item['name'] }}</span>
                                    @if ($item['site'])
                                        <a href="{{ $item['site'] }}" target="_blank" rel="noopener nofollow" class="small">{{ $host($item['site']) }}</a>
                                    @endif
                                    @if ($item['price'])
                                        <span class="badge bg-light text-dark border ms-auto" title="Seperti tertulis di sumber"><i class="ri-price-tag-3-line"></i> {{ $item['price'] }}</span>
                                    @endif
                                </div>
                                @if ($item['focus'])
                                    <div class="small text-muted">{{ $item['focus'] }}</div>
                                @endif
                                @if ($item['features'])
                                    <div class="small mt-1">@foreach ($item['features'] as $feature)<span class="badge bg-secondary-subtle text-secondary-emphasis me-1 mb-1">{{ $feature }}</span>@endforeach</div>
                                @endif
                                @if ($item['strengths'])
                                    <div class="small mt-1"><span class="text-muted">Keunggulan menurut sumber:</span> {{ implode(' · ', $item['strengths']) }}</div>
                                @endif
                                @if ($item['difference'])
                                    <div class="small mt-1"><i class="ri-arrow-left-right-line text-primary"></i> {{ $item['difference'] }}</div>
                                @endif
                                <div class="small mt-1">
                                    @foreach ($item['sources'] as $url)
                                        <a href="{{ $url }}" target="_blank" rel="noopener nofollow" class="badge bg-light text-dark border text-decoration-none me-1" title="{{ $competitorStudy->sourceTitle($url) }}"><i class="ri-links-line"></i> {{ $host($url) }}</a>
                                    @endforeach
                                </div>
                            </div>
                        @endforeach

                        @php
                            $extra = (array) $competitorStudy->extra;
                        @endphp
                        @if (! empty($extra['positioning']))
                            <div class="small fw-semibold mt-3">Pembeda bizbos</div>
                            <ul class="small mb-2">@foreach ($extra['positioning'] as $point)<li>{{ $point }}</li>@endforeach</ul>
                        @endif
                        @if (! empty($extra['answer']))
                            <div class="small fw-semibold">Contoh jawaban CS: "apa bedanya dengan aplikasi lain?"</div>
                            <div class="p-2 rounded bg-light small mb-2" style="white-space: pre-line">{{ $extra['answer'] }}</div>
                        @endif

                        <form method="POST" action="{{ route('superadmin.tools.content.seo.knowledge', $competitorStudy) }}" class="d-flex flex-wrap align-items-center gap-2"
                            onsubmit="return confirm('Simpan ringkasan ini ke pengetahuan Agent Bizbos? Agent akan memakainya saat ditanya soal aplikasi lain.')">
                            @csrf
                            <button type="submit" class="btn btn-sm btn-outline-primary"><i class="ri-brain-line"></i> {{ $competitorStudy->knowledge_note_id ? 'Perbarui di pengetahuan Agent' : 'Simpan ke pengetahuan Agent' }}</button>
                            @if ($competitorStudy->knowledge_note_id)
                                <span class="small text-success"><i class="ri-check-line"></i> Sudah dipakai Agent Bizbos</span>
                            @endif
                        </form>
                    @else
                        <div class="text-center text-muted small py-4"><i class="ri-scales-3-line fs-2 d-block mb-1"></i> Belum ada banding kompetitor. Klik <b>Bandingkan</b>.</div>
                    @endif
                </div>
            </div>
        </div>

        {{-- ============================================================ Draf artikel --}}
        <div class="col-12" id="drafts">
            <div class="card">
                <div class="card-body">
                    <h6 class="mb-1"><i class="ri-quill-pen-line text-primary"></i> Draf artikel blog</h6>
                    <p class="small text-muted">Periksa isinya, lalu <b>Salin ke Website</b>: artikel masuk ke Website › Artikel sebagai <b>nonaktif</b>. Tambahkan gambar sampul di sana, lalu aktifkan untuk menayangkan.</p>

                    @if ($drafts->isEmpty())
                        <div class="text-center text-muted small py-3">Belum ada draf. Pilih kata kunci di atas, lalu klik <b>Tulis artikel</b>.</div>
                    @else
                        <div class="table-responsive">
                            <table class="table table-sm align-middle small mb-0">
                                <thead><tr><th>Kata kunci</th><th>Judul</th><th>Status</th><th class="text-end">Kata</th><th>Dibuat</th><th class="text-end">Aksi</th></tr></thead>
                                <tbody>
                                    @foreach ($drafts as $item)
                                        @php
                                            $badge = $item->status === 'writing' && ! $item->isWriting() ? ['Berhenti', 'bg-danger-subtle text-danger'] : ($draftStatus[$item->status] ?? $draftStatus['failed']);
                                        @endphp
                                        <tr @class(['table-active' => $draft?->id === $item->id])>
                                            <td>{{ $item->keyword }}</td>
                                            <td>{{ $item->title ?: '—' }}
                                                @if ($item->status === 'failed' && $item->error)
                                                    <div class="text-danger">{{ $item->error }}</div>
                                                @endif
                                            </td>
                                            <td><span class="badge {{ $badge[1] }}">@if ($item->isWriting())<span class="spinner-border spinner-border-sm" style="width:.7rem;height:.7rem"></span> @endif{{ $badge[0] }}</span></td>
                                            <td class="text-end">{{ $item->body ? number_format($item->wordCount(), 0, ',', '.') : '—' }}</td>
                                            <td class="text-nowrap">{{ $item->created_at->locale('id')->translatedFormat('d M H:i') }}</td>
                                            <td class="text-end text-nowrap">
                                                @if (in_array($item->status, ['ready', 'exported'], true))
                                                    <a href="{{ route('superadmin.tools.content.seo.index', ['draft' => $item->id, 'seo' => $seoStudy?->id, 'competitor' => $competitorStudy?->id, '_fragment' => 'preview']) }}" class="btn btn-sm btn-light"><i class="ri-eye-line"></i> Lihat</a>
                                                @endif
                                                @if ($item->status === 'exported' && $item->web_article_id)
                                                    <a href="{{ route('superadmin.web.articles.edit', $item->web_article_id) }}" class="btn btn-sm btn-outline-primary"><i class="ri-external-link-line"></i> Buka artikel</a>
                                                @endif
                                                @unless ($item->isWriting())
                                                    <form method="POST" action="{{ route('superadmin.tools.content.seo.drafts.destroy', $item) }}" class="d-inline" onsubmit="return confirm('Hapus draf ini?')">
                                                        @csrf @method('DELETE')
                                                        <button type="submit" class="btn btn-sm btn-light text-danger" title="Hapus draf"><i class="ri-delete-bin-line"></i></button>
                                                    </form>
                                                @endunless
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </div>
            </div>
        </div>

        @if ($draft && in_array($draft->status, ['ready', 'exported'], true))
            <div class="col-12" id="preview">
                <div class="card border-primary-subtle">
                    <div class="card-body">
                        <div class="d-flex flex-wrap align-items-start gap-2 mb-2">
                            <div class="flex-grow-1">
                                <div class="small text-muted">Pratinjau draf · kata kunci "{{ $draft->keyword }}" · {{ number_format($draft->wordCount(), 0, ',', '.') }} kata</div>
                                <h4 class="mb-1">{{ $draft->title }}</h4>
                                <div class="small"><span class="text-muted">Meta deskripsi ({{ mb_strlen((string) $draft->meta_description) }} karakter):</span> {{ $draft->meta_description }}</div>
                                <div class="small"><span class="text-muted">Kata kunci meta:</span> {{ $draft->meta_keywords }}</div>
                            </div>
                            @if ($draft->status === 'ready')
                                <form method="POST" action="{{ route('superadmin.tools.content.seo.export', $draft) }}" class="d-flex gap-2 align-items-center"
                                    onsubmit="return confirm('Salin ke Website › Artikel sebagai NONAKTIF? Artikel belum tayang sampai Anda aktifkan.')">
                                    @csrf
                                    <select name="category_id" class="form-select form-select-sm" required>
                                        <option value="">Pilih kategori…</option>
                                        @foreach ($categories as $category)
                                            <option value="{{ $category->id }}">{{ $category->name }}</option>
                                        @endforeach
                                    </select>
                                    <button type="submit" class="btn btn-sm btn-primary text-nowrap" @disabled($categories->isEmpty())><i class="ri-upload-2-line"></i> Salin ke Website</button>
                                </form>
                                @if ($categories->isEmpty())
                                    <div class="small text-danger w-100 text-end">Buat kategori dulu di Website › Kategori Artikel.</div>
                                @endif
                            @endif
                        </div>
                        <hr>
                        <div class="article-preview" style="max-width: 760px;">{!! $draft->body !!}</div>
                    </div>
                </div>
            </div>
        @endif
    </div>
@endsection

@push('scripts')
    <script>
        (() => {
            // Ada riset / artikel yang berjalan: cek tiap 10 detik, muat ulang saat selesai.
            @if ($running)
                const timer = setInterval(async () => {
                    try {
                        const response = await fetch(@json(route('superadmin.tools.content.seo.status')), { headers: { 'Accept': 'application/json' } });
                        const data = await response.json();
                        if (! data.running) {
                            clearInterval(timer);
                            location.reload();
                        }
                    } catch (e) { /* coba lagi di putaran berikutnya */ }
                }, 10000);
            @endif
        })();
    </script>
@endpush
