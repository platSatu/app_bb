<?php

namespace App\Http\Controllers\Superadmin\Tools;

use App\Http\Controllers\Controller;
use App\Models\AiKnowledgeNote;
use App\Models\AiProvider;
use App\Models\AiUnanswered;
use App\Models\SocialInboxSetting;
use App\Services\Agent\BizbosBrain;
use App\Models\User;
use App\Models\UserBranch;
use App\Models\WaDevice;
use App\Models\WaMessage;
use App\Services\Agent\BizbosKnowledge;
use App\Services\Agent\WhatsAppAgent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Throwable;

/**
 * Superadmin › Tools › Inbox › Agent Bizbos: pengaturan agent, basis pengetahuan, uji coba, dan pertanyaan belum terjawab.
 * Tidak mengubah penyedia aktif di Settings › AI (agent bisa memakai penyedia sendiri).
 */
class AgentController extends Controller
{
    public function __construct(private readonly BizbosBrain $brain) {}

    public function index(BizbosKnowledge $knowledge): View
    {
        $built = $knowledge->build();

        return view('superadmin.tools.inbox-agent', [
            'setting' => SocialInboxSetting::current(),
            'providers' => AiProvider::orderByDesc('is_active')->orderBy('name')->get(['id', 'name', 'driver', 'model', 'is_active']),
            'activeProvider' => AiProvider::active(),
            'knowledge' => $built,
            'notes' => AiKnowledgeNote::orderBy('sort_order')->orderBy('title')->get(),
            'officialDevices' => $this->officialDevices(),
            'unanswered' => AiUnanswered::with(['thread.account', 'waChat'])->where('status', 'open')->latest('updated_at')->limit(50)->get(),
        ]);
    }

    public function settings(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'ai_mode' => ['required', Rule::in(array_keys(SocialInboxSetting::AI_MODES))],
            'ai_platforms' => ['nullable', 'array'],
            'ai_platforms.*' => [Rule::in(SocialInboxSetting::AI_PLATFORMS)],
            'persona_name' => ['nullable', 'string', 'max:60'],
            'ai_provider_id' => ['nullable', 'uuid', Rule::exists('ai_providers', 'id')],
            'ai_model' => ['nullable', 'string', 'regex:'.AiProvider::MODEL_PATTERN],
            'comment_prices' => ['nullable', 'boolean'],
            'wa_enabled' => ['nullable', 'boolean'],
            'ai_instructions' => ['nullable', 'string', 'max:5000'],
            'ai_max_per_hour' => ['required', 'integer', 'min:1', 'max:200'],
            'notify_wa' => ['nullable', 'string', 'regex:/^[0-9+\-\s]{9,20}$/'],
        ], [], [
            'persona_name' => 'Nama agent', 'ai_provider_id' => 'Penyedia AI', 'ai_model' => 'Model',
            'ai_instructions' => 'Arahan gaya', 'ai_max_per_hour' => 'Batas balasan AI per jam', 'notify_wa' => 'Nomor WA untuk kabar',
        ]);

        SocialInboxSetting::current()->fill([
            'ai_mode' => $data['ai_mode'],
            'ai_platforms' => array_values(array_unique($data['ai_platforms'] ?? [])),
            'persona_name' => trim((string) ($data['persona_name'] ?? '')) ?: SocialInboxSetting::DEFAULT_PERSONA,
            'ai_provider_id' => $data['ai_provider_id'] ?? null,
            'ai_model' => filled($data['ai_model'] ?? null) ? $data['ai_model'] : null,
            'comment_prices' => (bool) ($data['comment_prices'] ?? false),
            'wa_enabled' => (bool) ($data['wa_enabled'] ?? false),
            'ai_instructions' => filled($data['ai_instructions'] ?? null) ? trim($data['ai_instructions']) : SocialInboxSetting::DEFAULT_INSTRUCTIONS,
            'ai_max_per_hour' => $data['ai_max_per_hour'],
            'notify_wa' => \App\Models\User::normalizePhone($data['notify_wa'] ?? null) ?: null,
            'updated_by' => $request->user()->getKey(),
        ])->save();

        return back()->with('success', 'Pengaturan Agent Bizbos disimpan.');
    }

    /** "Coba tanya AI": jawaban seperti ke pelanggan, tidak dikirim ke mana pun. */
    public function test(Request $request): JsonResponse
    {
        $question = $request->validate(['question' => ['required', 'string', 'max:1000']])['question'];

        try {
            $result = $this->brain->answer([['role' => 'user', 'content' => $question]], ['channel' => 'uji coba', 'kind' => 'test']);
        } catch (Throwable $e) {
            report($e);

            return response()->json(['message' => mb_substr($e->getMessage(), 0, 300)], 422);
        }

        return response()->json($result['handoff']
            ? ['handoff' => true, 'text' => ($result['text'] ? $result['text']."\n\n" : '').'(Lalu diserahkan ke admin: infonya belum ada di basis pengetahuan, atau topiknya perlu manusia.)']
            : ['handoff' => false, 'text' => $result['text'].($result['confirm'] ? "\n\n(Dicatat di Belum terjawab untuk dikonfirmasi admin: ".$result['confirm'].')' : '')]);
    }

    public function storeNote(Request $request): RedirectResponse
    {
        $data = $this->noteData($request);
        $unansweredId = $request->validate(['unanswered_id' => ['nullable', 'uuid']])['unanswered_id'] ?? null;

        $note = (new AiKnowledgeNote())->fill($data)->forceFill([
            'source' => $unansweredId ? 'suggested' : 'manual',
            'created_by' => $request->user()->getKey(),
            'updated_by' => $request->user()->getKey(),
        ]);
        $note->save();

        if ($unansweredId) {
            AiUnanswered::whereKey($unansweredId)->where('status', 'open')->update([
                'status' => 'resolved', 'ai_knowledge_note_id' => $note->getKey(),
                'resolved_by' => $request->user()->getKey(), 'resolved_at' => now(),
            ]);
        }

        return back()->with('success', 'Catatan "'.$note->title.'" disimpan. Agent langsung memakainya di balasan berikutnya.');
    }

    public function updateNote(Request $request, AiKnowledgeNote $note): RedirectResponse
    {
        $note->fill($this->noteData($request))->forceFill(['updated_by' => $request->user()->getKey()])->save();

        return back()->with('success', 'Catatan "'.$note->title.'" diperbarui.');
    }

    public function destroyNote(AiKnowledgeNote $note): RedirectResponse
    {
        $title = $note->title;
        $note->delete();

        return back()->with('success', 'Catatan "'.$title.'" dihapus.');
    }

    /** Draf catatan dari pertanyaan belum terjawab + balasan admin terakhir di percakapan itu. */
    public function suggest(AiUnanswered $unanswered): JsonResponse
    {
        $answer = $unanswered->thread?->messages()->where('direction', 'out')->where('via', 'admin')->where('status', 'sent')
            ->where('sent_at', '>=', $unanswered->created_at)->orderByDesc('sent_at')->value('text')
            // WhatsApp: balasan terakhir dari nomor Bizbos setelah pertanyaan, selain pesan serah-terima agent.
            ?? ($unanswered->wa_chat_id ? WaMessage::where('chat_id', $unanswered->wa_chat_id)->where('from_me', true)->where('type', 'text')
                ->where('sent_at', '>=', $unanswered->created_at)->where('body', '!=', WhatsAppAgent::HANDOFF_TEXT)
                ->orderByDesc('sent_at')->value('body') : null);

        return response()->json($this->brain->suggestNote($unanswered->question, $answer) + ['has_answer' => filled($answer)]);
    }

    public function ignore(Request $request, AiUnanswered $unanswered): RedirectResponse
    {
        $unanswered->forceFill(['status' => 'ignored', 'resolved_by' => $request->user()->getKey(), 'resolved_at' => now()])->save();

        return back()->with('success', 'Pertanyaan diabaikan.');
    }

    /** Device WhatsApp di branch milik superadmin (nomor Bizbos Official) untuk info di halaman. */
    private function officialDevices(): \Illuminate\Support\Collection
    {
        $branchIds = UserBranch::whereHas('user', fn ($q) => $q->where('user_type', User::TYPE_SUPERADMIN))->pluck('id');

        return WaDevice::whereIn('branch_id', $branchIds)->get();
    }

    private function noteData(Request $request): array
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:'.AiKnowledgeNote::MAX_TITLE],
            'content' => ['required', 'string', 'max:'.AiKnowledgeNote::MAX_CONTENT],
            'is_active' => ['nullable', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:9999'],
        ], [], ['title' => 'Judul', 'content' => 'Isi catatan']);

        return [
            'title' => trim($data['title']),
            'content' => trim($data['content']),
            'is_active' => (bool) ($data['is_active'] ?? false),
            'sort_order' => (int) ($data['sort_order'] ?? 0),
        ];
    }
}
