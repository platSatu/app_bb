{{--
    Ceklis aturan password yang langsung berubah saat mengetik: abu-abu sebelum diisi, merah kalau belum terpenuhi,
    hijau kalau sudah. Ditambah tanda "password sama/belum sama" di bawah kolom ulangi password ({$for}_confirmation).
    Hanya bantuan tampilan; yang menentukan tetap Password::defaults() di AppServiceProvider & aturan 'confirmed',
    jadi keduanya harus sama. $for = name kolom password di form yang sama.
--}}
<div class="row row-cols-2 g-0 small mt-2 password-rules" data-for="{{ $for }}" aria-live="polite">
    <div class="col" data-rule="length"><i class="ri-checkbox-blank-circle-line align-middle me-1"></i>Minimal 8 karakter</div>
    <div class="col" data-rule="upper"><i class="ri-checkbox-blank-circle-line align-middle me-1"></i>Huruf besar (A-Z)</div>
    <div class="col" data-rule="number"><i class="ri-checkbox-blank-circle-line align-middle me-1"></i>Angka (0-9)</div>
    <div class="col" data-rule="lower"><i class="ri-checkbox-blank-circle-line align-middle me-1"></i>Huruf kecil (a-z)</div>
</div>

@once
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            var checks = {
                length: function (v) { return Array.from(v).length >= 8; },
                upper: function (v) { return /\p{Lu}/u.test(v); },
                lower: function (v) { return /\p{Ll}/u.test(v); },
                number: function (v) { return /\p{N}/u.test(v); },
            };
            var icons = { idle: 'ri-checkbox-blank-circle-line', ok: 'ri-checkbox-circle-fill', bad: 'ri-close-circle-fill' };
            var mark = function (el, state, text) {
                el.classList.toggle('text-muted', state === 'idle');
                el.classList.toggle('text-success', state === 'ok');
                el.classList.toggle('text-danger', state === 'bad');
                el.querySelector('i').className = icons[state] + ' align-middle me-1';
                if (text !== undefined) el.querySelector('span').textContent = text;
            };

            document.querySelectorAll('.password-rules').forEach(function (list) {
                var form = list.closest('form');
                var input = form && form.querySelector('input[name="' + list.dataset.for + '"]');
                if (! input) return;
                var again = form.querySelector('input[name="' + list.dataset.for + '_confirmation"]');

                // Tanda cocok/tidak, diletakkan tepat di bawah kolom ulangi password (setelah tombol mata kalau ada).
                var match = null;
                if (again) {
                    match = document.createElement('div');
                    match.className = 'small mt-2 d-none';
                    match.setAttribute('aria-live', 'polite');
                    match.innerHTML = '<i></i><span></span>';
                    (again.closest('.position-relative') || again).insertAdjacentElement('afterend', match);
                }

                var paint = function () {
                    var value = input.value;
                    list.querySelectorAll('[data-rule]').forEach(function (item) {
                        mark(item, value === '' ? 'idle' : (checks[item.dataset.rule](value) ? 'ok' : 'bad'));
                    });
                    if (match) {
                        match.classList.toggle('d-none', again.value === '');
                        var same = again.value === value;
                        mark(match, same ? 'ok' : 'bad', same ? 'Password sudah sama' : 'Password belum sama');
                    }
                };

                input.addEventListener('input', paint);
                if (again) again.addEventListener('input', paint);
                paint();
            });
        });
    </script>
@endonce
