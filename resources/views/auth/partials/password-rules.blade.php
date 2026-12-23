{{--
    Ceklis aturan password yang langsung berubah saat mengetik: abu-abu sebelum diisi, merah kalau belum terpenuhi,
    hijau kalau sudah. Hanya bantuan tampilan; yang menentukan tetap Password::defaults() di AppServiceProvider,
    jadi kedua aturan ini harus sama. $for = name kolom password di form yang sama.
--}}
<ul class="list-unstyled small mt-2 mb-0 password-rules" data-for="{{ $for }}" aria-live="polite">
    <li data-rule="length"><i class="ri-checkbox-blank-circle-line align-middle me-1"></i>Minimal 8 karakter</li>
    <li data-rule="upper"><i class="ri-checkbox-blank-circle-line align-middle me-1"></i>Huruf besar (A-Z)</li>
    <li data-rule="lower"><i class="ri-checkbox-blank-circle-line align-middle me-1"></i>Huruf kecil (a-z)</li>
    <li data-rule="number"><i class="ri-checkbox-blank-circle-line align-middle me-1"></i>Angka (0-9)</li>
</ul>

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

            document.querySelectorAll('.password-rules').forEach(function (list) {
                var form = list.closest('form');
                var input = form && form.querySelector('input[name="' + list.dataset.for + '"]');
                if (! input) return;

                var paint = function () {
                    var value = input.value;
                    list.querySelectorAll('li').forEach(function (item) {
                        var state = value === '' ? 'idle' : (checks[item.dataset.rule](value) ? 'ok' : 'bad');
                        item.classList.toggle('text-muted', state === 'idle');
                        item.classList.toggle('text-success', state === 'ok');
                        item.classList.toggle('text-danger', state === 'bad');
                        item.querySelector('i').className = icons[state] + ' align-middle me-1';
                    });
                };

                input.addEventListener('input', paint);
                paint();
            });
        });
    </script>
@endonce
