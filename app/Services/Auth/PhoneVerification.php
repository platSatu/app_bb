<?php

namespace App\Services\Auth;

use App\Models\User;
use App\Services\Agent\ProspectGreeter;
use App\Services\WhatsApp\WaGateway;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Verifikasi nomor WhatsApp pendaftar lewat kode OTP yang dikirim dari nomor WhatsApp Official bizbos.
 * Keamanan:
 * - Kode 6 digit acak (random_int), disimpan sebagai HMAC (bukan teks asli), dibandingkan dengan hash_equals.
 * - Satu kode per akun, terikat ke nomor yang diminta; kode baru menggantikan yang lama; sekali pakai.
 * - Kedaluwarsa TTL detik: dicek dari waktu tersimpan DAN masa simpan cache, jadi kode lama pasti ditolak.
 * - Salah MAX_ATTEMPTS kali = kode hangus. Pengecekan dikunci per akun supaya tebakan paralel tidak melewati batas.
 * - Kirim ulang paling cepat COOLDOWN detik; per jam maksimal HOURLY kode per akun, per nomor & per IP,
 *   per hari maksimal DAILY kode per nomor. Kiriman yang gagal tidak menghabiskan jatah.
 * - Nomor yang sudah dipakai akun lain ditolak; nomor baru disimpan ke akun hanya setelah kodenya benar.
 */
class PhoneVerification
{
    public const TTL = 300;

    public const COOLDOWN = 60;

    public const MAX_ATTEMPTS = 5;

    public const HOURLY = 5;

    public const DAILY = 10;

    public const PHONE_RULE = '/^62[1-9][0-9]{8,12}$/';

    public function __construct(private readonly WaGateway $wa, private readonly ProspectGreeter $official)
    {
    }

    /** Kirim kode ke $phone (sudah dirapikan User::normalizePhone). Melempar RuntimeException berisi pesan untuk pengguna. */
    public function send(User $user, string $phone, ?string $ip): void
    {
        if (! preg_match(self::PHONE_RULE, $phone)) {
            throw new RuntimeException('Nomor WhatsApp belum benar. Isi 9–13 digit tanpa awalan 0, contoh: 81234567890.');
        }

        if ($this->takenByOther($user, $phone)) {
            throw new RuntimeException('Nomor WhatsApp ini sudah dipakai akun lain. Pakai nomor lain atau masuk dengan akun tersebut.');
        }

        if (($wait = $this->resendIn($user)) > 0) {
            throw new RuntimeException("Tunggu {$wait} detik sebelum minta kode baru.");
        }

        $limits = [
            'otp-user:'.$user->getKey() => [self::HOURLY, 3600],
            'otp-phone:'.$phone => [self::HOURLY, 3600],
            'otp-phone-day:'.$phone => [self::DAILY, 86400],
            'otp-ip:'.sha1((string) $ip) => [self::HOURLY, 3600],
        ];
        foreach ($limits as $key => [$max]) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                throw new RuntimeException('Terlalu banyak permintaan kode. Coba lagi dalam '.max(1, (int) ceil(RateLimiter::availableIn($key) / 60)).' menit.');
            }
        }

        $device = $this->official->officialDevice();
        if (! $device) {
            throw new RuntimeException('Layanan WhatsApp kami sedang gangguan, kode belum bisa dikirim. Coba lagi beberapa saat lagi ya.');
        }

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $minutes = intdiv(self::TTL, 60);
        $result = $this->wa->sendText((string) $device->branch_id, [
            'device_id' => $device->getKey(),
            'to' => $phone,
            'text' => "Kode verifikasi bizbos: *{$code}*\n\nBerlaku {$minutes} menit. Jangan berikan kode ini kepada siapa pun, termasuk yang mengaku dari bizbos.",
            'client_ref' => 'phone-otp:'.Str::uuid(),
        ]);

        if (! ($result['success'] ?? false)) {
            throw new RuntimeException('Kode belum bisa dikirim ke WhatsApp. Pastikan nomornya aktif di WhatsApp, lalu coba lagi.');
        }

        foreach ($limits as $key => [, $decay]) {
            RateLimiter::hit($key, $decay);
        }

        Cache::put($this->key($user), [
            'hash' => $this->hash($code, $user, $phone),
            'phone' => $phone,
            'sent_at' => now()->getTimestamp(),
            'expires_at' => now()->addSeconds(self::TTL)->getTimestamp(),
            'attempts' => 0,
        ], self::TTL);
    }

    /** Periksa kode; benar = nomor tersimpan & terverifikasi. Melempar RuntimeException berisi pesan untuk pengguna. */
    public function verify(User $user, string $code): void
    {
        $lock = Cache::lock('otp-verify:'.$user->getKey(), 10);

        if (! $lock->get()) {
            throw new RuntimeException('Kode sedang diperiksa, coba lagi sebentar.');
        }

        try {
            $otp = $this->current($user);

            if (! $otp) {
                throw new RuntimeException('Kode sudah kedaluwarsa atau belum diminta. Minta kode baru ya.');
            }

            if (! preg_match('/^\d{6}$/', $code) || ! hash_equals($otp['hash'], $this->hash($code, $user, $otp['phone']))) {
                $otp['attempts']++;
                $left = self::MAX_ATTEMPTS - $otp['attempts'];

                if ($left <= 0) {
                    Cache::forget($this->key($user));

                    throw new RuntimeException('Kode salah terlalu banyak. Minta kode baru ya.');
                }

                Cache::put($this->key($user), $otp, Carbon::createFromTimestamp($otp['expires_at']));

                throw new RuntimeException("Kode salah. Sisa {$left} kesempatan.");
            }

            Cache::forget($this->key($user));

            if ($this->takenByOther($user, $otp['phone'])) {
                throw new RuntimeException('Nomor WhatsApp ini sudah dipakai akun lain. Pakai nomor lain.');
            }

            try {
                $user->forceFill(['handphone' => $otp['phone'], 'phone_verified_at' => now()])->save();
            } catch (QueryException) {
                throw new RuntimeException('Nomor WhatsApp ini sudah dipakai akun lain. Pakai nomor lain.');
            }
        } finally {
            $lock->release();
        }
    }

    /** Kode yang masih berlaku untuk halaman verifikasi: nomor tujuan & detik sampai kedaluwarsa. */
    public function pending(User $user): ?array
    {
        $otp = $this->current($user);

        return $otp ? ['phone' => $otp['phone'], 'expires_in' => max(0, $otp['expires_at'] - now()->getTimestamp())] : null;
    }

    /** Detik sampai boleh minta kode baru (0 = boleh sekarang). */
    public function resendIn(User $user): int
    {
        $otp = $this->current($user);

        return $otp ? max(0, $otp['sent_at'] + self::COOLDOWN - now()->getTimestamp()) : 0;
    }

    private function current(User $user): ?array
    {
        $otp = Cache::get($this->key($user));

        return is_array($otp) && ($otp['expires_at'] ?? 0) > now()->getTimestamp() ? $otp : null;
    }

    private function takenByOther(User $user, string $phone): bool
    {
        return User::where('handphone', $phone)->whereKeyNot($user->getKey())->exists();
    }

    private function key(User $user): string
    {
        return 'otp-phone-code:'.$user->getKey();
    }

    /** HMAC terikat ke akun & nomor: kode untuk akun/nomor lain tidak akan pernah cocok. */
    private function hash(string $code, User $user, string $phone): string
    {
        return hash_hmac('sha256', $code.'|'.$user->getKey().'|'.$phone, (string) config('app.key'));
    }
}
