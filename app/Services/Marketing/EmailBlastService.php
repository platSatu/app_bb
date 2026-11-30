<?php

namespace App\Services\Marketing;

use App\Jobs\SendEmailBlast;
use App\Models\EmailBlast;
use App\Models\EmailBlastSetting;
use App\Models\User;
use Illuminate\Mail\Mailer;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Throwable;
use Webklex\PHPIMAP\Client;
use Webklex\PHPIMAP\ClientManager;
use Webklex\PHPIMAP\Message as ImapMessage;

/**
 * Tools › Email Blast: kirim (SMTP) & baca inbox (IMAP) akun email hosting tersendiri, terpisah dari MAIL_* di .env.
 * Tiap penerima dikirimi email sendiri-sendiri (alamat penerima lain tidak terlihat), lewat antrean, dengan batas harian.
 */
class EmailBlastService
{
    public const MAX_RECIPIENTS = 200;

    /** Penerima per putaran job: tiap putaran selesai jauh di bawah timeout job. */
    public const BATCH = 5;

    public const INBOX_PER_PAGE = 20;

    /** Ambil alamat email dari teks tempelan (koma, titik koma, spasi, baris baru, atau "Nama <email>"), tanpa dobel. */
    public static function parseRecipients(string $text): array
    {
        preg_match_all('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $text, $matches);

        return array_values(array_unique(array_filter(
            array_map('strtolower', $matches[0]),
            fn ($email) => filter_var($email, FILTER_VALIDATE_EMAIL) !== false
        )));
    }

    /** Jumlah email yang sudah diantrekan hari ini (dasar batas harian). */
    public function usedToday(): int
    {
        return (int) EmailBlast::where('created_at', '>=', today())->get(['recipients'])->sum(fn ($b) => count($b->recipients ?? []));
    }

    /** $user null = dikirim sistem (Agent Prospek, draf yang sudah disetujui). */
    public function queue(string $subject, string $body, array $recipients, ?User $user): EmailBlast
    {
        $setting = EmailBlastSetting::current();

        if (! $setting->isConfigured()) {
            throw new RuntimeException('Akun email pengirim belum diatur. Isi dulu tab Pengaturan.');
        }

        if ($recipients === []) {
            throw new RuntimeException('Tidak ada alamat email penerima yang valid.');
        }

        if (count($recipients) > self::MAX_RECIPIENTS) {
            throw new RuntimeException('Maksimal '.self::MAX_RECIPIENTS.' penerima per kiriman.');
        }

        $blast = DB::transaction(function () use ($setting, $subject, $body, $recipients, $user) {
            // Kunci baris pengaturan: dua kiriman bersamaan tidak bisa sama-sama lolos batas harian.
            EmailBlastSetting::whereKey($setting->getKey())->lockForUpdate()->first();
            $remaining = $setting->daily_limit - $this->usedToday();

            if (count($recipients) > $remaining) {
                throw new RuntimeException('Melebihi batas harian '.$setting->daily_limit.' email. Sisa hari ini: '.max(0, $remaining).'.');
            }

            return EmailBlast::create(['subject' => $subject, 'body' => $body, 'recipients' => $recipients, 'created_by' => $user?->getKey()]);
        });

        SendEmailBlast::dispatch($blast->getKey());

        return $blast;
    }

    /** Dijalankan job: kirim maksimal BATCH penerima yang belum diproses, lalu lanjut di job berikutnya. */
    public function sendBatch(string $blastId): bool
    {
        $blast = EmailBlast::find($blastId);

        if (! $blast || $blast->status === 'done') {
            return false;
        }

        $setting = EmailBlastSetting::current();
        $results = $blast->results ?? [];
        $pending = array_slice(array_values(array_diff($blast->recipients, array_keys($results))), 0, self::BATCH);
        $blast->forceFill(['status' => 'sending'])->save();
        $mailer = $pending ? $this->mailer($setting) : null;
        // Isi sama untuk semua penerima: dibuat sekali per putaran (tampilan HTML + versi teks biasa).
        $html = $pending ? $this->html($blast->subject, $blast->body, $setting->from_name ?: config('app.name')) : '';
        $text = self::plainText($blast->body);

        foreach ($pending as $email) {
            try {
                $mailer->html($html, function (Message $message) use ($setting, $blast, $email, $text) {
                    $message->from($setting->from_address, $setting->from_name ?: null)->to($email)->subject($blast->subject);
                    $message->getSymfonyMessage()->text($text);
                });
                $results[$email] = 'sent';
            } catch (Throwable $e) {
                $results[$email] = mb_substr($e->getMessage(), 0, 200);
            }

            // Disimpan per penerima: kalau worker mati di tengah, penerima yang sudah terkirim tidak dikirimi ulang.
            $blast->forceFill(['results' => $results])->save();
        }

        $done = count($results) >= count($blast->recipients);
        $sent = count(array_filter($results, fn ($r) => $r === 'sent'));
        $blast->forceFill([
            'sent_count' => $sent,
            'failed_count' => count($results) - $sent,
            'status' => $done ? 'done' : 'sending',
            'finished_at' => $done ? now() : null,
        ])->save();

        return ! $done;
    }

    /** Daftar email masuk terbaru (tanpa isi, supaya cepat & tidak menandai sudah dibaca). */
    public function inbox(int $page): array
    {
        $client = $this->imap();

        try {
            $folder = $client->getFolderByPath('INBOX');
            $total = $folder->messages()->all()->count();
            $messages = $folder->messages()->all()->setFetchBody(false)->setFetchOrderDesc()->limit(self::INBOX_PER_PAGE, $page)->get();

            return [
                'total' => $total,
                'messages' => $messages->map(fn (ImapMessage $m) => [
                    'uid' => $m->getUid(),
                    'from' => $this->sender($m),
                    'subject' => (string) $m->getSubject() ?: '(tanpa subjek)',
                    'date' => $m->getDate()?->toDate(),
                    'seen' => $m->getFlags()->has('seen'),
                // Pustaka memilih halaman terbaru, tapi isinya tetap urut lama -> baru: dibalik di sini.
                ])->sortByDesc('uid')->values()->all(),
            ];
        } finally {
            $client->disconnect();
        }
    }

    /** Satu email masuk lengkap (ditandai sudah dibaca, seperti di aplikasi email biasa). */
    public function message(int $uid): array
    {
        $client = $this->imap();

        try {
            $m = $client->getFolderByPath('INBOX')->query()->getMessageByUid($uid);

            return [
                'uid' => $uid,
                'from' => $this->sender($m),
                'to' => collect($m->getTo()?->toArray() ?? [])->map(fn ($a) => $a->mail)->implode(', '),
                'subject' => (string) $m->getSubject() ?: '(tanpa subjek)',
                'date' => $m->getDate()?->toDate(),
                'html' => $m->hasHTMLBody() ? $m->getHTMLBody() : null,
                'text' => $m->getTextBody(),
                'attachments' => $m->getAttachments()->map(fn ($a) => $a->getName())->filter()->values()->all(),
            ];
        } finally {
            $client->disconnect();
        }
    }

    /** Cek login SMTP & IMAP dengan pengaturan yang (akan) disimpan. Mengembalikan pesan error, null kalau berhasil. */
    public function test(EmailBlastSetting $setting): ?string
    {
        try {
            $transport = $this->mailer($setting)->getSymfonyTransport();
            $transport->start();
            $transport->stop();
        } catch (Throwable $e) {
            return 'SMTP gagal: '.mb_substr($e->getMessage(), 0, 200);
        }

        try {
            $this->imap($setting)->disconnect();
        } catch (Throwable $e) {
            return 'IMAP gagal: '.mb_substr($e->getMessage(), 0, 200);
        }

        return null;
    }

    private function mailer(EmailBlastSetting $setting): Mailer
    {
        return Mail::build([
            'transport' => 'smtp',
            'scheme' => $setting->encryption === 'ssl' ? 'smtps' : 'smtp',
            'host' => $setting->host,
            'port' => $setting->smtp_port,
            'username' => $setting->username,
            'password' => $setting->password,
            'timeout' => 15,
        ]);
    }

    private function imap(?EmailBlastSetting $setting = null): Client
    {
        $setting ??= EmailBlastSetting::current();

        if (! $setting->isConfigured()) {
            throw new RuntimeException('Akun email belum diatur. Isi dulu tab Pengaturan.');
        }

        return (new ClientManager(['options' => ['fetch_order' => 'desc']]))->make([
            'host' => $setting->host,
            'port' => $setting->imap_port,
            'encryption' => $setting->encryption,
            'validate_cert' => true,
            'username' => $setting->username,
            'password' => $setting->password,
            'protocol' => 'imap',
            'timeout' => 15,
        ])->connect();
    }

    /** Tampilan email (resources/views/mail/blast.blade.php). Dipakai juga untuk tombol Pratinjau. */
    public function html(string $subject, string $body, string $brand): string
    {
        [$blocks, $footer] = self::blocks($body);
        $first = collect($blocks)->firstWhere(0, 'text');

        return view('mail.blast', [
            'subject' => $subject, 'brand' => $brand, 'blocks' => $blocks, 'footer' => $footer, 'logo' => \App\Models\WebSetting::current()->logo_url,
            'preheader' => mb_substr(preg_replace('/\s+/', ' ', (string) ($first[1] ?? '')), 0, 120),
            'linkify' => fn (string $html) => $this->linkify($html),
        ])->render();
    }

    /**
     * Teks email -> blok tampilan. Penanda, masing-masing satu baris sendiri:
     *   # Judul besar
     *   [tombol: Teks tombol | https://alamat]
     *   [gambar: https://alamat-gambar.jpg]
     *   - Poin keunggulan   (baris berurutan diawali "- " atau "✓ " = daftar centang)
     * Baris kosong = paragraf baru. Bagian setelah baris "--" = catatan kecil di bawah (mis. link berhenti).
     *
     * @return array{0: array<int, array>, 1: string}
     */
    public static function blocks(string $body): array
    {
        // Flag /u wajib: tanpa itu \R ikut memotong byte 0x85 di tengah huruf UTF-8 (mis. emoji ✅ jadi "�").
        [$main, $footer] = array_pad(preg_split('/\R--\R/u', $body, 2), 2, '');
        $blocks = [];
        $paragraph = [];
        $list = [];
        $flush = function () use (&$blocks, &$paragraph, &$list) {
            if (trim(implode("\n", $paragraph)) !== '') {
                $blocks[] = ['text', trim(implode("\n", $paragraph))];
            }
            if ($list !== []) {
                $blocks[] = ['list', $list];
            }
            $paragraph = [];
            $list = [];
        };

        foreach (preg_split('/\R/u', $main) as $line) {
            $trim = trim($line);

            if (preg_match('/^(?:[-•*]|✓|✔|✅)\s+(.+)$/u', $trim, $m)) {
                if ($paragraph !== []) {
                    $items = $list;
                    $list = [];
                    $flush();
                    $list = $items;
                }
                $list[] = $m[1];

                continue;
            }

            if ($list !== []) {
                $flush();
            }

            if (preg_match('/^#\s+(.+)$/u', $trim, $m)) {
                $flush();
                $blocks[] = ['heading', $m[1]];
            } elseif (preg_match('/^\[tombol:\s*(.+?)\s*\|\s*(https?:\/\/[^\s\]]+)\s*\]$/iu', $trim, $m)) {
                $flush();
                $blocks[] = ['button', $m[1], $m[2]];
            } elseif (preg_match('/^\[gambar:\s*(https:\/\/[^\s\]]+)\s*\]$/iu', $trim, $m)) {
                $flush();
                $blocks[] = ['image', $m[1]];
            } elseif ($trim === '') {
                $flush();
            } else {
                $paragraph[] = $line;
            }
        }

        $flush();

        return [$blocks, trim($footer)];
    }

    /** Versi teks biasa (untuk aplikasi email yang tidak menampilkan HTML): penanda diubah jadi teks yang wajar. */
    public static function plainText(string $body): string
    {
        return preg_replace(['/^[ \t]*#[ \t]+(.+)$/mu', '/^[ \t]*\[tombol:[ \t]*(.+?)[ \t]*\|[ \t]*(\S+?)[ \t]*\][ \t]*$/imu', '/^[ \t]*\[gambar:[^\]\n]*\][ \t]*\R?/imu'], ['$1', '$1: $2', ''], $body);
    }

    /** Alamat http(s) di teks (sudah di-escape) jadi link yang bisa diklik. */
    private function linkify(string $html): string
    {
        return preg_replace('#https?://[^\s<]+#', '<a href="$0" target="_blank" rel="noopener">$0</a>', $html);
    }

    private function sender(ImapMessage $m): string
    {
        $from = $m->getFrom()?->first();

        return $from ? trim(($from->personal ? $from->personal.' ' : '').'<'.$from->mail.'>') : '-';
    }
}
