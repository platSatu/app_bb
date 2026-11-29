<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Pertanyaan yang AI serahkan ke admin karena infonya belum ada di pengetahuan. */
class AiUnanswered extends Model
{
    use HasUuids;

    protected $table = 'ai_unanswered';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['resolved_at' => 'datetime'];
    }

    public function thread(): BelongsTo
    {
        return $this->belongsTo(SocialThread::class, 'social_thread_id');
    }

    public function waChat(): BelongsTo
    {
        return $this->belongsTo(WaChat::class, 'wa_chat_id');
    }

    public function note(): BelongsTo
    {
        return $this->belongsTo(AiKnowledgeNote::class, 'ai_knowledge_note_id');
    }
}
