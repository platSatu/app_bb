{{-- Progres murid per Grade (level), opsional: admin bebas memberi nama aspek & cara menilai sesuai kebutuhan kursusnya. --}}
@use('App\Models\ScheduleGrade')
@php
    $progress = $item->progress ?? [];
    $aspects = array_values(old('aspects', $progress['aspects'] ?? []));
    $levels = array_values(old('levels', $progress['levels'] ?? ScheduleGrade::PROGRESS_LEVELS));
    $scale = old('progress_scale', $progress['scale'] ?? 'level');
@endphp

<div class="col-12">
    <div class="border rounded-3 p-3" data-progress>
        <div class="form-check form-switch mb-1">
            <input type="hidden" name="progress_enabled" value="0">
            <input class="form-check-input" type="checkbox" role="switch" id="progress_enabled" name="progress_enabled" value="1" @checked(old('progress_enabled', $progress['enabled'] ?? false))>
            <label class="form-check-label fw-semibold" for="progress_enabled">Progres &amp; raport murid</label>
        </div>
        <div class="small text-muted mb-3">Opsional. Kalau aktif, pengajar mengisi nilai singkat tiap akhir bulan untuk murid di Bidang ini.</div>

        <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
            <span class="small text-muted">Pakai contoh:</span>
            @foreach (ScheduleGrade::PROGRESS_PRESETS as $name => $preset)
                <button type="button" class="btn btn-sm rounded-pill btn-light" data-preset='@json($preset + ['levels' => ScheduleGrade::PROGRESS_LEVELS])'>{{ $name }}</button>
            @endforeach
        </div>

        <div class="row g-3">
            <div class="col-lg-7">
                <label class="form-label mb-1">Aspek yang dinilai <span class="text-muted small">(1–6, nama bebas)</span></label>
                @for ($i = 0; $i < 6; $i++)
                    <div class="row g-2 mb-2">
                        <input type="hidden" name="aspects[{{ $i }}][key]" value="{{ $aspects[$i]['key'] ?? '' }}">
                        <div class="col-5">
                            <input type="text" name="aspects[{{ $i }}][name]" maxlength="60" class="form-control form-control-sm" value="{{ $aspects[$i]['name'] ?? '' }}"
                                placeholder="Aspek {{ $i + 1 }}" aria-label="Nama aspek {{ $i + 1 }}" data-aspect>
                        </div>
                        <div class="col-7">
                            <input type="text" name="aspects[{{ $i }}][hint]" maxlength="150" class="form-control form-control-sm" value="{{ $aspects[$i]['hint'] ?? '' }}"
                                placeholder="Keterangan untuk pengajar (opsional)" aria-label="Keterangan aspek {{ $i + 1 }}">
                        </div>
                    </div>
                @endfor
                @error('aspects') <div class="small text-danger">{{ $message }}</div> @enderror
                <div class="small text-muted">Mengganti nama aspek aman, nilai lama ikut nama baru. Kosongkan nama untuk menghapus aspek.</div>
            </div>

            <div class="col-lg-5">
                <label class="form-label mb-1">Cara menilai</label>
                @if ($progressLocked ?? false)
                    <div class="small text-muted mb-2"><i class="ri-lock-line"></i> Sudah ada nilai terisi, jadi cara menilai & jumlah tingkat dikunci. Labelnya tetap bisa diganti.</div>
                    <input type="hidden" name="progress_scale" value="{{ $scale }}">
                @endif
                <div class="form-check">
                    <input class="form-check-input" type="radio" name="progress_scale" id="scale_level" value="level" @checked($scale === 'level') @disabled($progressLocked ?? false)>
                    <label class="form-check-label" for="scale_level">Skala bertingkat (2–5 tingkat, label bebas)</label>
                </div>
                <div class="form-check mb-2">
                    <input class="form-check-input" type="radio" name="progress_scale" id="scale_number" value="number" @checked($scale === 'number') @disabled($progressLocked ?? false)>
                    <label class="form-check-label" for="scale_number">Angka 0–100</label>
                </div>
                <div data-levels @class(['d-none' => $scale === 'number'])>
                    @for ($i = 0; $i < 5; $i++)
                        <div class="input-group input-group-sm mb-1">
                            <span class="input-group-text" style="width: 2.5rem">{{ $i + 1 }}</span>
                            <input type="text" name="levels[]" maxlength="40" class="form-control" value="{{ $levels[$i] ?? '' }}" placeholder="{{ $i < 2 ? 'Wajib' : 'Opsional' }}" aria-label="Label nilai {{ $i + 1 }}" data-level>
                        </div>
                    @endfor
                    <div class="small text-muted">Dari terendah ke tertinggi. Kosongkan untuk memakai lebih sedikit tingkat, mis. Belum – Sedang – Sudah.</div>
                </div>
                @error('levels') <div class="small text-danger">{{ $message }}</div> @enderror

                <div class="form-check mt-3">
                    <input type="hidden" name="progress_parent" value="0">
                    <input class="form-check-input" type="checkbox" id="progress_parent" name="progress_parent" value="1" @checked(old('progress_parent', $progress['parent'] ?? true))>
                    <label class="form-check-label" for="progress_parent">Tampilkan di portal murid / orang tua</label>
                </div>
                <div class="form-check mt-1">
                    <input type="hidden" name="progress_apply" value="0">
                    <input class="form-check-input" type="checkbox" id="progress_apply" name="progress_apply" value="1">
                    <label class="form-check-label" for="progress_apply">Terapkan juga ke semua Grade di Kategori ini</label>
                    <div class="small text-muted">Grade yang sudah punya nilai tidak ikut diubah.</div>
                </div>
            </div>
        </div>
    </div>
</div>

@push('scripts')
<script>
    document.addEventListener('DOMContentLoaded', () => {
        const box = document.querySelector('[data-progress]');
        if (!box) return;
        const levels = box.querySelector('[data-levels]');
        const toggle = () => levels.classList.toggle('d-none', box.querySelector('#scale_number').checked);
        box.querySelectorAll('[name="progress_scale"]').forEach((r) => r.addEventListener('change', toggle));
        box.querySelectorAll('[data-preset]').forEach((btn) => btn.addEventListener('click', () => {
            const p = JSON.parse(btn.dataset.preset);
            box.querySelectorAll('[data-aspect]').forEach((input, i) => { input.value = p.aspects[i] || ''; });
            box.querySelectorAll('[data-level]').forEach((input, i) => { input.value = p.levels[i] || ''; });
            const radio = box.querySelector('#scale_' + p.scale);
            if (radio && !radio.disabled) radio.checked = true;
            box.querySelector('#progress_enabled').checked = true;
            toggle();
        }));
    });
</script>
@endpush
