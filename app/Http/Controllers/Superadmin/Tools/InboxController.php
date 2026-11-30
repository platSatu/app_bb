<?php

namespace App\Http\Controllers\Superadmin\Tools;

use App\Http\Controllers\Controller;
use App\Models\Prospect;
use App\Models\SocialAccount;
use App\Models\SocialInboxSetting;
use App\Models\SocialThread;
use App\Models\WaChat;
use App\Models\WaDevice;
use App\Services\Social\Inbox\SocialAgent;
use App\Services\Social\Inbox\SocialInbox;
use App\Services\Social\SocialException;
use App\Services\Subscription\AppAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Throwable;

/**
 * Superadmin › Tools › Inbox: satu daftar untuk WhatsApp milik branch superadmin sendiri + DM/komentar sosmed resmi bizbos.
 * WhatsApp hanya dibaca (dibalas di Device & Inbox yang sudah ada); data WhatsApp tenant tidak pernah ikut tampil.
 */
class InboxController extends Controller
{
    private const LIST_LIMIT = 100;

    /** "Hari ini" menampilkan semua chat hari ini; batas ini hanya pengaman. */
    private const TODAY_LIMIT = 500;

    public const CHANNELS = ['all' => 'Semua', 'whatsapp' => 'WhatsApp', 'instagram' => 'Instagram', 'facebook' => 'Facebook', 'youtube' => 'YouTube'];

    public const PERIODS = ['today' => 'Hari ini', 'week' => '7 hari', 'all' => 'Semua tanggal'];

    public const FILTERS = ['open' => 'Belum selesai', 'unread' => 'Belum dibaca', 'human' => 'Butuh admin', 'done' => 'Selesai', 'all' => 'Semua'];

    public function __construct(private readonly SocialInbox $inbox, private readonly AppAccess $access) {}

    public function index(Request $request): View
    {
        $filters = $request->validate([
            'channel' => ['nullable', Rule::in(array_keys(self::CHANNELS))],
            'filter' => ['nullable', Rule::in(array_keys(self::FILTERS))],
            'q' => ['nullable', 'string', 'max:100'],
            'period' => ['nullable', Rule::in(array_keys(self::PERIODS))],
            'date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
        ], ['date.before_or_equal' => 'Tanggal tidak boleh melewati hari ini.']);
        $channel = $filters['channel'] ?? 'all';
        $filter = $filters['filter'] ?? 'open';
        $q = trim((string) ($filters['q'] ?? ''));
        // Bawaan "Hari ini"; pencarian tanpa pilihan periode menelusuri semua tanggal.
        // Tanggal tertentu (kalender) mengalahkan pilihan periode.
        $date = $filters['date'] ?? null;
        $period = $date ? 'date' : ($filters['period'] ?? ($q !== '' ? 'all' : 'today'));
        $since = match ($period) {
            'date' => \Carbon\Carbon::createFromFormat('Y-m-d', $date)->startOfDay(),
            'today' => now()->startOfDay(),
            'week' => now()->subDays(6)->startOfDay(),
            default => null,
        };
        $until = $period === 'date' ? $since->copy()->endOfDay() : null;
        $limit = in_array($period, ['today', 'date'], true) ? self::TODAY_LIMIT : self::LIST_LIMIT;

        $rows = collect()
            ->merge($channel === 'all' || $channel === 'whatsapp' ? $this->whatsappRows($request, $filter, $q, $since, $until, $limit) : [])
            ->merge($channel !== 'whatsapp' ? $this->socialRows($channel, $filter, $q, $since, $until, $limit) : [])
            ->sortByDesc('at')->take($limit)->values();

        return view('superadmin.tools.inbox', [
            'rows' => $rows,
            'channel' => $channel,
            'filter' => $filter,
            'q' => $q,
            'period' => $period,
            'date' => $date,
            'limit' => $limit,
            'setting' => SocialInboxSetting::current(),
            'accounts' => SocialAccount::orderBy('platform')->orderBy('name')->get(),
            'hasWhatsapp' => $this->access->ownerHas($request->user(), 'whatsapp'),
            'counts' => [
                'human' => SocialThread::where('needs_human', true)->where('status', 'open')->count(),
                'unread' => SocialThread::where('unread_count', '>', 0)->count(),
            ],
        ]);
    }

    public function show(SocialThread $thread): View
    {
        $thread->load('account');

        if ($thread->unread_count > 0) {
            $thread->forceFill(['unread_count' => 0])->save();
        }

        return view('superadmin.tools.inbox-thread', [
            'thread' => $thread,
            'messages' => $thread->messages()->with('sender:id,name')->orderByDesc('sent_at')->orderByDesc('created_at')->limit(100)->get()->reverse()->values(),
            'setting' => SocialInboxSetting::current(),
        ]);
    }

    public function reply(Request $request, SocialThread $thread): RedirectResponse
    {
        $limit = $thread->kind === SocialThread::KIND_DM ? SocialInbox::MAX_DM : SocialInbox::MAX_COMMENT;
        $data = $request->validate(['text' => ['required', 'string', 'max:'.$limit]], [], ['text' => 'Balasan']);

        try {
            $this->inbox->reply($thread->load('account'), $data['text'], $request->user(), 'admin');
        } catch (SocialException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Balasan terkirim. Percakapan ini sekarang dipegang admin (AI berhenti).');
    }

    /** Draf AI untuk diperiksa admin sebelum dikirim. */
    public function draft(SocialThread $thread, SocialAgent $agent): JsonResponse
    {
        if (! SocialInboxSetting::current()->aiEnabled()) {
            return response()->json(['message' => 'Aktifkan AI (mode Draf atau Otomatis) di Tools › Inbox › Agent Bizbos dulu.'], 422);
        }

        try {
            $text = $agent->draft($thread->load('account'));
        } catch (Throwable $e) {
            report($e);

            return response()->json(['message' => 'AI belum bisa membuat draf: '.mb_substr($e->getMessage(), 0, 200)], 422);
        }

        return $text === null
            ? response()->json(['message' => 'AI menyarankan admin yang menjawab percakapan ini.'], 422)
            : response()->json(['text' => $text]);
    }

    public function update(Request $request, SocialThread $thread): RedirectResponse
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in(['open', 'done'])],
            'handler' => ['nullable', Rule::in(['ai', 'admin'])],
        ]);

        $changes = array_filter($data);

        // Diserahkan ke AI / ditandai selesai = tanda "butuh admin" sudah ditangani.
        if (($changes['handler'] ?? null) === 'ai' || ($changes['status'] ?? null) === 'done') {
            $changes['needs_human'] = false;
        }

        $thread->forceFill($changes)->save();

        return back()->with('success', match (true) {
            ($changes['handler'] ?? null) === 'ai' => 'Percakapan diserahkan ke AI. AI hanya membalas pesan baru kalau mode Otomatis aktif.',
            ($changes['handler'] ?? null) === 'admin' => 'Percakapan dipegang admin. AI tidak akan membalas.',
            ($changes['status'] ?? null) === 'done' => 'Percakapan ditandai selesai.',
            default => 'Percakapan dibuka lagi.',
        });
    }

    /** Daftarkan Page (dan Instagram yang terhubung) ke webhook app Meta. */
    public function subscribe(SocialAccount $account): RedirectResponse
    {
        try {
            $this->inbox->subscribePage($account);
        } catch (SocialException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Webhook aktif untuk '.$account->name.'. Pesan & komentar baru akan masuk ke Inbox.');
    }

    public function syncYoutube(SocialAccount $account): RedirectResponse
    {
        abort_unless($account->platform === 'youtube', 404);

        try {
            $new = $this->inbox->pollYoutube($account);
        } catch (SocialException $e) {
            if ($e->expired) {
                $account->markExpired($e->getMessage());
            }

            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', $new.' komentar YouTube baru diambil.');
    }

    /** Chat WhatsApp di device milik branch superadmin sendiri (paket WhatsApp aktif). Grup tidak ditampilkan. */
    private function whatsappRows(Request $request, string $filter, string $q, ?\Carbon\CarbonInterface $since, ?\Carbon\CarbonInterface $until, int $limit): Collection
    {
        if (in_array($filter, ['done', 'human'], true)) {
            return collect(); // status selesai / butuh admin WhatsApp diatur di Device & Inbox
        }

        $branchIds = $this->access->ownerBranchIds($request->user(), 'whatsapp');

        if ($branchIds === []) {
            return collect();
        }

        $devices = WaDevice::whereIn('branch_id', $branchIds)->pluck('name', 'id');

        $chats = WaChat::whereIn('device_id', $devices->keys())->where('is_group', false)->whereNotNull('last_message_at')
            ->when($since, fn ($query) => $query->where('last_message_at', '>=', $since))
            ->when($until, fn ($query) => $query->where('last_message_at', '<=', $until))
            ->when($filter === 'unread', fn ($query) => $query->where('unread_count', '>', 0))
            ->when($q !== '', fn ($query) => $query->where(fn ($w) => $w->where('name', 'like', '%'.addcslashes($q, '%_\\').'%')
                ->orWhere('phone', 'like', '%'.addcslashes(preg_replace('/\D/', '', $q) ?: $q, '%_\\').'%')))
            ->orderByDesc('last_message_at')->limit($limit)->get();

        // Chat dengan prospek yang disapa agent: label "Prospek" + tahapnya.
        $prospects = Prospect::whereIn('wa_chat_id', $chats->modelKeys())->get(['id', 'name', 'wa_chat_id', 'wa_status'])->keyBy('wa_chat_id');

        // WhatsApp kadang mencatat sapaan ke nomor baru di chat berkode (@lid, tanpa nomor) dan balasannya di chat +62.
        // Chat berkode itu diberi nama prospeknya; kalau chat balasannya juga tampil, cukup satu baris (yang +62).
        $greeter = app(\App\Services\Agent\ProspectGreeter::class);
        $isLid = fn (WaChat $chat) => ! $chat->phone || str_ends_with((string) $chat->chat_jid, '@lid');
        $greetingOf = $chats->filter($isLid)
            ->mapWithKeys(fn (WaChat $chat) => [$chat->getKey() => $greeter->prospectIdForGreetingChat($chat->getKey())])->filter();
        $greetedProspects = $greetingOf->isEmpty() ? collect() : Prospect::whereIn('id', $greetingOf->values())->get(['id', 'name', 'wa_chat_id', 'wa_status'])->keyBy('id');
        $chats = $chats->reject(function (WaChat $chat) use ($greetingOf, $greetedProspects, $chats) {
            $prospect = $greetedProspects->get($greetingOf->get($chat->getKey()));

            return $prospect && $prospect->wa_chat_id && $prospect->wa_chat_id !== $chat->getKey() && $chats->contains(fn ($c) => $c->getKey() === $prospect->wa_chat_id);
        })->values();

        return $chats->map(fn (WaChat $chat) => [
                'channel' => 'whatsapp',
                'label' => 'WhatsApp',
                'icon' => 'ri-whatsapp-line',
                'color' => '#25D366',
                'kind' => ($prospect = $prospects->get($chat->getKey()) ?? $greetedProspects->get($greetingOf->get($chat->getKey())))
                    ? 'Prospek · '.str_replace('WA: ', '', (string) $prospect->waLabel()) : 'Chat',
                'name' => ($greeted = $greetedProspects->get($greetingOf->get($chat->getKey()))) ? $greeted->name : $chat->displayName(),
                'account' => (string) ($devices[$chat->device_id] ?? ''),
                'preview' => (string) $chat->last_message_preview,
                'at' => $chat->last_message_at,
                'unread' => (int) $chat->unread_count,
                'human' => false,
                'handler' => null,
                'status' => null,
                'url' => route('whatsapp.inbox.show', $chat->device_id),
            ]);
    }

    private function socialRows(string $channel, string $filter, string $q, ?\Carbon\CarbonInterface $since, ?\Carbon\CarbonInterface $until, int $limit): Collection
    {
        return SocialThread::with('account')
            ->when($channel !== 'all', fn ($query) => $query->whereHas('account', fn ($a) => $a->where('platform', $channel)))
            ->when($filter === 'open', fn ($query) => $query->where('status', 'open'))
            ->when($filter === 'done', fn ($query) => $query->where('status', 'done'))
            ->when($filter === 'unread', fn ($query) => $query->where('unread_count', '>', 0))
            ->when($filter === 'human', fn ($query) => $query->where('needs_human', true)->where('status', 'open'))
            ->when($q !== '', fn ($query) => $query->where(fn ($w) => $w->where('contact_name', 'like', '%'.addcslashes($q, '%_\\').'%')
                ->orWhere('contact_handle', 'like', '%'.addcslashes(ltrim($q, '@'), '%_\\').'%')
                ->orWhere('last_preview', 'like', '%'.addcslashes($q, '%_\\').'%')))
            ->whereNotNull('last_message_at')
            ->when($since, fn ($query) => $query->where('last_message_at', '>=', $since))
            ->when($until, fn ($query) => $query->where('last_message_at', '<=', $until))
            ->orderByDesc('last_message_at')->limit($limit)->get()
            ->filter(fn (SocialThread $thread) => $thread->account !== null)
            ->map(fn (SocialThread $thread) => [
                'channel' => $thread->account->platform,
                'label' => $thread->account->platformLabel(),
                'icon' => $thread->account->platformIcon(),
                'color' => $thread->account->platformColor(),
                'kind' => $thread->kindLabel(),
                'name' => $thread->displayName(),
                'account' => $thread->account->name,
                'preview' => (string) $thread->last_preview,
                'at' => $thread->last_message_at,
                'unread' => $thread->unread_count,
                'human' => $thread->needs_human,
                'handler' => $thread->handler,
                'status' => $thread->status,
                'url' => route('superadmin.tools.inbox.show', $thread),
            ]);
    }
}
