<?php

namespace App\Http\Controllers\Superadmin\Tools;

use App\Http\Controllers\Controller;
use App\Models\Prospect;
use App\Models\SocialInboxSetting;
use App\Services\Agent\ProspectGreeter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Superadmin › Tools › Inbox › Antrean Sapa: agent menyapa prospek pilihan admin lewat WhatsApp Bizbos Official.
 * Aksi massal dipanggil juga dari Tools › Prospek (tombol di atas tabel).
 */
class GreetController extends Controller
{
    public function __construct(private readonly ProspectGreeter $greeter) {}

    public function index(): View
    {
        $setting = SocialInboxSetting::current();

        return view('superadmin.tools.inbox-greet', [
            'setting' => $setting,
            'plan' => $this->greeter->plan($setting),
            'sentToday' => $this->greeter->sentToday(),
            'device' => $this->greeter->officialDevice(),
            'inWindow' => $this->greeter->inWindow($setting),
            'counts' => Prospect::whereNotNull('wa_status')->selectRaw('wa_status, COUNT(*) AS total')->groupBy('wa_status')->pluck('total', 'wa_status'),
            'recent' => Prospect::whereNotNull('wa_status')->where('wa_status', '!=', 'queued')->latest('updated_at')->limit(30)->get(),
        ]);
    }

    public function settings(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'greet_enabled' => ['nullable', 'boolean'],
            'greet_daily' => ['required', 'integer', 'min:1', 'max:100'],
            'greet_start' => ['required', 'date_format:H:i'],
            'greet_end' => ['required', 'date_format:H:i', 'after:greet_start'],
            'greet_days' => ['required', 'array', 'min:1'],
            'greet_days.*' => ['integer', 'between:1,7'],
            'greet_followup_days' => ['required', 'integer', 'min:0', 'max:14'],
        ], [], [
            'greet_daily' => 'Sapaan per hari', 'greet_start' => 'Jam mulai', 'greet_end' => 'Jam selesai',
            'greet_days' => 'Hari menyapa', 'greet_followup_days' => 'Sapaan ulang',
        ]);

        SocialInboxSetting::current()->fill([
            'greet_enabled' => (bool) ($data['greet_enabled'] ?? false),
            'greet_daily' => $data['greet_daily'],
            'greet_start' => $data['greet_start'],
            'greet_end' => $data['greet_end'],
            'greet_days' => array_values(array_unique(array_map('intval', $data['greet_days']))),
            'greet_followup_days' => $data['greet_followup_days'],
            'updated_by' => $request->user()->getKey(),
        ])->save();

        return back()->with('success', 'Pengaturan sapa prospek disimpan.');
    }

    /** Aksi massal dari Tools › Prospek atau tab ini. */
    public function bulk(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'action' => ['required', Rule::in(['queue', 'priority', 'unqueue', 'exclude', 'include', 'manual'])],
            'ids' => ['required', 'array', 'max:500'],
            'ids.*' => ['uuid'],
        ], ['ids.required' => 'Centang dulu prospeknya.']);
        $ids = array_values(array_unique($data['ids']));

        $message = match ($data['action']) {
            'queue' => (function () use ($ids) {
                $result = $this->greeter->queue($ids);

                return $result['queued'].' prospek masuk antrean sapa.'
                    .($result['skipped'] ? ' '.$result['skipped'].' dilewati (bukan status Baru, sudah pernah disapa, atau "Jangan disapa").' : '');
            })(),
            'priority' => (function () use ($ids) {
                $result = $this->greeter->queue($ids, priority: true);

                return $result['queued'].' kenalan disapa paling dulu (antrean prioritas).'
                    .($result['skipped'] ? ' '.$result['skipped'].' dilewati (bukan status Baru, sudah pernah disapa, atau "Jangan disapa").' : '');
            })(),
            'unqueue' => $this->greeter->unqueue($ids).' prospek dikeluarkan dari antrean.',
            'exclude' => $this->greeter->exclude($ids).' prospek ditandai "Jangan disapa".',
            'include' => $this->greeter->exclude($ids, false).' prospek boleh disapa lagi.',
            'manual' => $this->greeter->markManual($ids).' prospek ditandai sudah disapa manual.',
        };

        return back()->with('success', $message);
    }

    /** Tempel daftar nomor yang dulu sudah dihubungi dari HP: prospek dengan nomor itu tidak akan disapa. */
    public function numbers(Request $request): RedirectResponse
    {
        $raw = $request->validate(['numbers' => ['required', 'string', 'max:100000']], [], ['numbers' => 'Daftar nomor'])['numbers'];
        $result = $this->greeter->markNumbers($raw);

        return back()->with('success', $result['numbers'].' nomor dibaca, '.$result['marked'].' prospek ditandai sudah pernah dihubungi.');
    }
}
