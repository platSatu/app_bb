<?php

namespace App\Console\Commands;

use App\Models\Prospect;
use App\Models\SocialMessage;
use App\Models\SocialThread;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Throwable;

/**
 * Agent 3 · sumber inbound: orang yang DM Instagram / Facebook Page bizbos dicatat sebagai Prospek (status "Dihubungi").
 * HANYA MEMBACA Inbox lalu menambah/memperbarui baris prospek; tidak membalas, tidak mengubah percakapan, dan tidak
 * memasukkan ke Antrean Sapa (tidak ada nomor HP dan statusnya bukan "Baru"). Satu percakapan = satu prospek.
 */
class CaptureSocialLeads extends Command
{
    protected $signature = 'marketing:social-leads {--days=30 : Percakapan yang aktif dalam N hari terakhir}';

    protected $description = 'Catat pengirim DM Instagram & Facebook sebagai Prospek';

    private const PLATFORMS = ['instagram' => 'Instagram', 'facebook' => 'Facebook'];

    public function handle(): int
    {
        $created = 0;
        $updated = 0;
        $since = now()->subDays(max(1, (int) $this->option('days')));

        SocialThread::with('account:id,platform,name')
            ->where('kind', SocialThread::KIND_DM)
            ->whereNotNull('last_inbound_at')
            ->where('last_inbound_at', '>=', $since)
            ->whereHas('account', fn ($q) => $q->whereIn('platform', array_keys(self::PLATFORMS)))
            ->orderBy('last_inbound_at')
            ->chunkById(200, function ($threads) use (&$created, &$updated) {
                foreach ($threads as $thread) {
                    try {
                        $this->capture($thread) ? $created++ : $updated++;
                    } catch (Throwable $e) {
                        report($e);
                    }
                }
            });

        $this->info("Prospek dari DM: {$created} baru, {$updated} diperbarui.");

        return self::SUCCESS;
    }

    /** @return bool true = prospek baru */
    private function capture(SocialThread $thread): bool
    {
        $platform = (string) $thread->account->platform;
        $label = self::PLATFORMS[$platform];
        $handle = ltrim((string) $thread->contact_handle, '@');
        $name = Str::limit(trim((string) ($thread->contact_name ?: ($handle !== '' ? '@'.$handle : 'Pengguna '.$label))), 195, '');
        $firstInbound = SocialMessage::where('social_thread_id', $thread->getKey())->where('direction', 'in')->min('sent_at');
        $link = route('superadmin.tools.inbox.show', $thread);

        $prospect = Prospect::where('external_id', 'social:'.$thread->getKey())->first();

        // Sudah pernah dicatat lalu dihapus admin: jangan dibuat ulang.
        if (! $prospect && ! empty(($thread->meta ?? [])['prospect_captured_at'])) {
            return false;
        }

        if ($prospect) {
            // Nama dari platform bisa datang belakangan: ganti nama sementara saja, data yang diubah admin dibiarkan.
            if (str_starts_with((string) $prospect->name, 'Pengguna ') && ! str_starts_with($name, 'Pengguna ')) {
                $prospect->forceFill(['name' => $name])->save();
            }

            return false;
        }

        Prospect::create([
            'source' => $platform,
            'external_id' => 'social:'.$thread->getKey(),
            'name' => $name,
            'category' => 'DM '.$label,
            'segment' => 'DM sosmed',
            'website' => $platform === 'instagram' && $handle !== '' ? 'https://instagram.com/'.$handle : null,
            'status' => 'contacted',
            'contacted_at' => $firstInbound ?? $thread->last_inbound_at,
            'notes' => 'Menghubungi lebih dulu lewat DM '.$label.($handle !== '' ? ' (@'.$handle.')' : '').'. Percakapan: '.$link,
        ]);

        // Penanda kecil di percakapan (meta), supaya prospek yang dihapus admin tidak muncul lagi.
        $thread->forceFill(['meta' => array_merge($thread->meta ?? [], ['prospect_captured_at' => now()->toIso8601String()])])->saveQuietly();

        return true;
    }
}
