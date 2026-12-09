{{--
    Form nilai progres satu murid di satu Grade, dipakai pengajar (portal) & admin.
    $grade, $report (nilai yang sudah ada / null), $action (URL PUT), $hidden ([nama => nilai]).
--}}
@php
    $levels = $grade->progressLevels();
    $hints = $grade->progressHints();
@endphp
<form method="POST" action="{{ $action }}">
    @csrf
    @method('PUT')
    @foreach ($hidden as $name => $value) <input type="hidden" name="{{ $name }}" value="{{ $value }}"> @endforeach

    @foreach ($grade->progressAspects() as $key => $name)
        @php($current = old('scores.'.$key, $report?->scores[$key] ?? null))
        <div class="mb-3">
            <label class="form-label fw-semibold mb-1" for="score-{{ $key }}">{{ $name }}</label>
            @isset($hints[$key]) <div class="small text-muted mb-1">{{ $hints[$key] }}</div> @endisset
            @if ($grade->progressIsNumber())
                <input type="number" id="score-{{ $key }}" name="scores[{{ $key }}]" min="0" max="100" step="1" inputmode="numeric" class="form-control" value="{{ $current }}" required>
            @else
                <div class="d-flex flex-wrap gap-2" role="radiogroup" aria-label="{{ $name }}">
                    @foreach ($levels as $value => $label)
                        <input type="radio" class="btn-check" name="scores[{{ $key }}]" value="{{ $value }}" id="score-{{ $key }}-{{ $value }}" @checked((string) $current === (string) $value) required>
                        <label class="btn btn-outline-primary" for="score-{{ $key }}-{{ $value }}">{{ $label }}</label>
                    @endforeach
                </div>
            @endif
            @error('scores.'.$key) <div class="small text-danger mt-1">{{ $message }}</div> @enderror
        </div>
    @endforeach

    <label class="form-label fw-semibold mb-1" for="summary">Kesimpulan singkat</label>
    <input type="text" id="summary" name="summary" maxlength="255" class="form-control" value="{{ old('summary', $report?->summary) }}"
        placeholder="Satu kalimat untuk murid / orang tua, mis. kemajuan bagus, perlu latihan di rumah">

    <button type="submit" class="btn btn-primary w-100 mt-4">{{ $report ? 'Simpan Perubahan' : 'Simpan Progres' }}</button>
    @if ($grade->progress['parent'] ?? false)
        <div class="small text-muted text-center mt-2">Nilai & kesimpulan terlihat oleh murid / orang tua di portal.</div>
    @endif
</form>
