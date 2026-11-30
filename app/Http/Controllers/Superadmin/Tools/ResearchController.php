<?php

namespace App\Http\Controllers\Superadmin\Tools;

use App\Http\Controllers\Controller;
use App\Models\AiProvider;
use App\Models\ContentResearchReport;
use App\Models\ContentResearchSetting;
use App\Services\Marketing\ContentAgent;
use App\Services\Marketing\ResearchAgent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use RuntimeException;

/**
 * Superadmin › Tools › Konten Harian › Riset (Agent 2 · Riset Mingguan).
 * Laporan riset -> admin memilih ide -> rencana Konten Harian dibuat seperti biasa (draf, perlu disetujui).
 */
class ResearchController extends Controller
{
    public function __construct(private readonly ResearchAgent $research) {}

    public function index(Request $request): View
    {
        $reports = ContentResearchReport::latest()->limit(12)->get();
        $selected = $request->query('report') ? $reports->firstWhere('id', $request->query('report')) : null;

        return view('superadmin.tools.content-research', [
            'setting' => ContentResearchSetting::current(),
            'providers' => AiProvider::where('driver', 'anthropic')->orderByDesc('is_active')->orderBy('name')->get(['id', 'name', 'model', 'is_active']),
            'reports' => $reports,
            'report' => $selected ?? $reports->first(fn ($r) => $r->status === 'ready') ?? $reports->first(),
            'running' => $reports->first(fn ($r) => $r->isRunning()),
        ]);
    }

    public function run(Request $request): RedirectResponse
    {
        try {
            $this->research->start($request->user());
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('superadmin.tools.content.research.index')
            ->with('success', 'Agent mulai riset. Biasanya 2–5 menit; halaman ini memperbarui sendiri.');
    }

    public function status(): JsonResponse
    {
        $report = ContentResearchReport::latest()->first();

        return response()->json(['running' => (bool) $report?->isRunning(), 'status' => $report?->status, 'id' => $report?->id]);
    }

    public function settings(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'weekly_enabled' => ['nullable', 'boolean'],
            'weekday' => ['required', 'integer', 'between:1,7'],
            'run_at' => ['required', 'date_format:H:i'],
            'focus' => ['nullable', 'string', 'max:2000'],
            'max_searches' => ['required', 'integer', 'between:3,15'],
            'ai_provider_id' => ['nullable', 'uuid', Rule::exists('ai_providers', 'id')->where('driver', 'anthropic')],
            'ai_model' => ['nullable', 'string', 'regex:'.AiProvider::MODEL_PATTERN],
        ], [], ['focus' => 'Fokus riset', 'max_searches' => 'Jumlah pencarian', 'ai_provider_id' => 'Penyedia AI', 'ai_model' => 'Model', 'run_at' => 'Jam']);

        ContentResearchSetting::current()->fill([
            'weekly_enabled' => (bool) ($data['weekly_enabled'] ?? false),
            'weekday' => $data['weekday'],
            'run_at' => $data['run_at'],
            'focus' => filled($data['focus'] ?? null) ? trim($data['focus']) : ContentResearchSetting::DEFAULT_FOCUS,
            'max_searches' => $data['max_searches'],
            'ai_provider_id' => $data['ai_provider_id'] ?? null,
            'ai_model' => filled($data['ai_model'] ?? null) ? $data['ai_model'] : null,
            'updated_by' => $request->user()->getKey(),
        ])->save();

        return back()->with('success', 'Pengaturan riset disimpan.');
    }

    /** Ide terpilih -> rencana Konten Harian (draf, alur persetujuan tetap sama). */
    public function plan(Request $request, ContentResearchReport $report, ContentAgent $content): RedirectResponse
    {
        abort_unless($report->status === 'ready', 404);

        $data = $request->validate([
            'ideas' => ['required', 'array', 'min:1', 'max:10'],
            'ideas.*' => ['integer', 'min:0', 'max:20'],
            'start_date' => ['required', 'date', 'after_or_equal:today', 'before:'.now()->addYear()->toDateString()],
            'per_day' => ['required', 'integer', 'between:1,'.ContentAgent::MAX_PER_DAY],
        ], ['ideas.required' => 'Pilih minimal satu ide dulu.']);

        $ideas = array_values(array_unique(array_map('intval', $data['ideas'])));
        $perDay = (int) $data['per_day'];
        $days = max(1, (int) ceil(count($ideas) / $perDay));

        try {
            $count = $content->startPlan(Carbon::parse($data['start_date']), $days, $perDay, $request->user(), $this->research->brief($report, $ideas));
        } catch (RuntimeException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        $report->forceFill(['used_ideas' => array_values(array_unique(array_merge((array) $report->used_ideas, $ideas)))])->save();

        return redirect()->route('superadmin.tools.content.index')
            ->with('success', "Agent Konten sedang membuat {$count} draf dari ide riset. Periksa dan setujui seperti biasa.");
    }
}
