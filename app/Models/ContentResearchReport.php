<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Satu laporan Riset Mingguan. Sumber di findings sudah dicocokkan dengan hasil pencarian yang benar-benar dibuka. */
class ContentResearchReport extends Model
{
    use HasUuids;

    public const KINDS = [
        'kebutuhan' => ['Kebutuhan', 'bg-primary-subtle text-primary', 'ri-lightbulb-flash-line'],
        'pertanyaan' => ['Pertanyaan pelanggan', 'bg-warning-subtle text-warning-emphasis', 'ri-question-answer-line'],
        'tren' => ['Tren konten', 'bg-info-subtle text-info-emphasis', 'ri-fire-line'],
        'momen' => ['Momen', 'bg-success-subtle text-success', 'ri-calendar-event-line'],
    ];

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'findings' => 'array', 'ideas' => 'array', 'sources' => 'array', 'internal' => 'array', 'used_ideas' => 'array',
            'searches' => 'integer', 'finished_at' => 'datetime',
        ];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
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
