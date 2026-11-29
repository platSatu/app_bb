<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Catatan pengetahuan Agent Bizbos per topik (mis. "Cara daftar"). Hanya yang aktif dibaca AI. */
class AiKnowledgeNote extends Model
{
    use HasUuids;

    public const MAX_TITLE = 150;

    public const MAX_CONTENT = 4000;

    protected $fillable = ['title', 'content', 'is_active', 'sort_order'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'sort_order' => 'integer'];
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }
}
