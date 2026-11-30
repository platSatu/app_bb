<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Riset Agent 2: kata kunci SEO (type seo) atau banding kompetitor (type competitor). Sumber sudah diverifikasi. */
class MarketingStudy extends Model
{
    use HasUuids;

    public const TYPE_SEO = 'seo';

    public const TYPE_COMPETITOR = 'competitor';

    public const INTENTS = [
        'informasi' => ['Cari info', 'bg-info-subtle text-info-emphasis'],
        'komersial' => ['Bandingkan / beli', 'bg-success-subtle text-success'],
        'navigasi' => ['Cari merek', 'bg-secondary-subtle text-secondary-emphasis'],
    ];

    public const INTEREST = [
        'tinggi' => ['Minat tinggi', 'bg-success'],
        'sedang' => ['Minat sedang', 'bg-warning text-dark'],
        'rendah' => ['Minat rendah', 'bg-secondary'],
    ];

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['items' => 'array', 'extra' => 'array', 'sources' => 'array', 'searches' => 'integer', 'finished_at' => 'datetime'];
    }

    public function drafts(): HasMany
    {
        return $this->hasMany(MarketingArticleDraft::class, 'study_id');
    }

    public function isRunning(): bool
    {
        // Lebih dari 20 menit masih "running" = job berhenti di tengah jalan; dianggap gagal di tampilan.
        return $this->status === 'running' && $this->created_at?->gt(now()->subMinutes(20));
    }

    public function sourceTitle(string $url): string
    {
        $source = collect((array) $this->sources)->firstWhere('url', $url);

        return (string) (($source['title'] ?? '') ?: parse_url($url, PHP_URL_HOST) ?: $url);
    }
}
