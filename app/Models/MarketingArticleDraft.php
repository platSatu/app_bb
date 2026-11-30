<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Draf artikel blog dari kata kunci SEO. Belum tayang sampai admin menyalinnya ke Website › Artikel dan mengaktifkannya. */
class MarketingArticleDraft extends Model
{
    use HasUuids;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['sources' => 'array', 'searches' => 'integer', 'finished_at' => 'datetime'];
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(MarketingStudy::class, 'study_id');
    }

    public function article(): BelongsTo
    {
        return $this->belongsTo(WebArticle::class, 'web_article_id');
    }

    public function isWriting(): bool
    {
        return $this->status === 'writing' && $this->created_at?->gt(now()->subMinutes(20));
    }

    public function wordCount(): int
    {
        return str_word_count(strip_tags((string) $this->body));
    }
}
