<?php

namespace App\Services\Agent;

use App\Models\AiKnowledgeNote;
use App\Models\Package;
use App\Models\WebFaq;
use App\Models\WebFeature;
use App\Support\Apps;
use Illuminate\Support\Str;

/**
 * Basis Pengetahuan Agent Bizbos, dibaca ulang setiap kali agent menjawab (perubahan langsung berlaku):
 *  - paket aktif (harga, durasi, layanan, fitur) — sumber sama dengan halaman harga website;
 *  - daftar layanan bizbos;
 *  - FAQ & Fitur aktif dari menu Web;
 *  - catatan pengetahuan aktif dari admin.
 * Mode ringkas: kalau ada catatan aktif berjudul "Ringkasan bizbos…", catatan itulah yang dipakai sebagai pengganti FAQ & Fitur
 * (FAQ & Fitur di website tidak diubah), dan fitur tiap paket dibatasi beberapa poin utama. Hemat biaya & jawaban lebih fokus.
 * Hanya membaca; tidak mengubah data apa pun.
 */
class BizbosKnowledge
{
    /** Batas panjang total (karakter) supaya biaya AI per balasan tetap kecil. */
    public const MAX_CHARS = 40000;

    /** Judul catatan ringkasan (awalan). Ada yang aktif = mode ringkas. */
    public const SUMMARY_PREFIX = 'Ringkasan bizbos';

    /** Mode ringkas: jumlah poin fitur per paket. */
    private const COMPACT_FEATURES = 4;

    private bool $compact = false;

    /** @return array{text: string, counts: array<string, int>, truncated: bool} */
    public function build(): array
    {
        $packages = Package::active()->with('category:id,name')->orderBy('price')->get();
        $notes = AiKnowledgeNote::active()->orderBy('sort_order')->orderBy('title')->get(['title', 'content']);
        $this->compact = $notes->contains(fn ($note) => Str::startsWith((string) $note->title, self::SUMMARY_PREFIX));
        $faqs = $this->compact ? collect() : WebFaq::where('status', 'active')->orderBy('sort_order')->orderBy('created_at')->get(['name', 'descriptions']);
        $features = $this->compact ? collect() : WebFeature::where('status', 'active')->orderBy('sort_order')->orderBy('created_at')->get(['name', 'description']);

        $sections = [
            '# Layanan bizbos (app.bizbos.id)' => collect(Apps::LIST)->map(fn ($app) => '- '.$app['label'].': '.$app['hint'])->implode("\n"),
            '# Paket & harga yang berlaku' => $packages->map(fn (Package $package) => $this->package($package))->implode("\n\n"),
            '# Catatan dari admin bizbos' => $notes->map(fn ($note) => '## '.self::plain($note->title)."\n".self::plain($note->content))->implode("\n\n"),
            '# Pertanyaan yang sering ditanyakan (FAQ)' => $faqs->map(fn ($faq) => 'T: '.self::plain($faq->name)."\nJ: ".self::plain($faq->descriptions))->implode("\n\n"),
            '# Fitur' => $features->map(fn ($feature) => '- '.self::plain($feature->name).': '.self::plain($feature->description))->implode("\n"),
        ];

        $text = collect($sections)->filter(fn ($body) => trim($body) !== '')
            ->map(fn ($body, $title) => $title."\n".$body)->implode("\n\n");

        $truncated = mb_strlen($text) > self::MAX_CHARS;

        return [
            'text' => $truncated ? mb_substr($text, 0, self::MAX_CHARS)."\n[...dipotong]" : $text,
            'counts' => ['packages' => $packages->count(), 'notes' => $notes->count(), 'faqs' => $faqs->count(), 'features' => $features->count()],
            'truncated' => $truncated,
        ];
    }

    private function package(Package $package): string
    {
        $lines = [
            '## '.self::plain($package->name).($package->is_trial ? ' (paket coba / trial)' : ''),
            '- Harga: '.($package->price > 0 ? 'Rp'.number_format($package->price, 0, ',', '.') : 'Gratis').' / '.$package->durationLabel(),
        ];

        if ($package->category?->name) {
            $lines[] = '- Kategori: '.self::plain($package->category->name);
        }

        if ($apps = $package->appLabels()) {
            $lines[] = '- Layanan: '.implode(', ', $apps);
        }

        $packageFeatures = $package->features();

        foreach ($this->compact ? array_slice($packageFeatures, 0, self::COMPACT_FEATURES) : $packageFeatures as $feature) {
            $lines[] = '- '.self::plain($feature);
        }

        return implode("\n", $lines);
    }

    /** Teks polos tanpa HTML (FAQ & Fitur bisa berisi HTML dari editor). */
    private static function plain(?string $value): string
    {
        $text = html_entity_decode(strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>', '</li>'], "\n", (string) $value)), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(preg_replace("/[ \t]+/", ' ', preg_replace("/\n{3,}/", "\n\n", $text)));
    }

    /** Ringkas untuk ditampilkan di halaman pengaturan. */
    public static function preview(string $text, int $limit = 600): string
    {
        return Str::limit($text, $limit);
    }
}
