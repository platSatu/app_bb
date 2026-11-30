<?php

namespace App\Http\Controllers\Superadmin\Tools;

use App\Http\Controllers\Controller;
use App\Models\MarketingArticleDraft;
use App\Models\MarketingStudy;
use App\Models\WebCategoryArticle;
use App\Services\Marketing\ArticleWriter;
use App\Services\Marketing\StudyAgent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use RuntimeException;

/**
 * Superadmin › Tools › Konten Harian › SEO & Kompetitor (Agent 2b & 2c).
 * Semua hasil hanya usulan: kata kunci -> draf artikel (ditinjau, disalin ke Website › Artikel sebagai nonaktif);
 * banding kompetitor -> boleh disimpan sebagai catatan pengetahuan Agent Bizbos.
 */
class SeoController extends Controller
{
    public function __construct(private readonly StudyAgent $studies, private readonly ArticleWriter $writer) {}

    public function index(Request $request): View
    {
        $seo = MarketingStudy::where('type', MarketingStudy::TYPE_SEO)->latest()->limit(8)->get();
        $competitor = MarketingStudy::where('type', MarketingStudy::TYPE_COMPETITOR)->latest()->limit(8)->get();
        $drafts = MarketingArticleDraft::latest()->limit(30)->get();
        $pick = fn ($list, $key) => ($request->query($key) ? $list->firstWhere('id', $request->query($key)) : null)
            ?? $list->first(fn ($s) => $s->status === 'ready') ?? $list->first();

        return view('superadmin.tools.content-seo', [
            'seoList' => $seo,
            'competitorList' => $competitor,
            'seoStudy' => $pick($seo, 'seo'),
            'competitorStudy' => $pick($competitor, 'competitor'),
            'drafts' => $drafts,
            'draft' => $request->query('draft') ? $drafts->firstWhere('id', $request->query('draft')) : null,
            'categories' => WebCategoryArticle::orderBy('name')->get(['id', 'name']),
            'running' => $seo->contains(fn ($s) => $s->isRunning()) || $competitor->contains(fn ($s) => $s->isRunning())
                || $drafts->contains(fn ($d) => $d->isWriting()),
            'draftedKeywords' => $drafts->pluck('keyword')->flip(),
        ]);
    }

    public function status(): JsonResponse
    {
        $running = MarketingStudy::where('status', 'running')->where('created_at', '>', now()->subMinutes(20))->exists()
            || MarketingArticleDraft::where('status', 'writing')->where('created_at', '>', now()->subMinutes(20))->exists();

        return response()->json(['running' => $running]);
    }

    public function run(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'type' => ['required', Rule::in([MarketingStudy::TYPE_SEO, MarketingStudy::TYPE_COMPETITOR])],
            'input' => ['nullable', 'string', 'max:500'],
        ], [], ['input' => $request->input('type') === MarketingStudy::TYPE_SEO ? 'Fokus' : 'Nama aplikasi']);

        try {
            $this->studies->start($data['type'], $data['input'] ?? null, $request->user());
        } catch (RuntimeException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->route('superadmin.tools.content.seo.index')
            ->with('success', ($data['type'] === MarketingStudy::TYPE_SEO ? 'Agent mulai mencari kata kunci.' : 'Agent mulai membandingkan aplikasi lain.')
                .' Biasanya 2–5 menit; halaman ini memperbarui sendiri.');
    }

    public function write(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'keyword' => ['required', 'string', 'min:3', 'max:150'],
            'title' => ['nullable', 'string', 'max:200'],
            'study_id' => ['nullable', 'uuid', Rule::exists('marketing_studies', 'id')->where('type', MarketingStudy::TYPE_SEO)],
        ], [], ['keyword' => 'Kata kunci']);

        try {
            $this->writer->start($data['keyword'], isset($data['study_id']) ? MarketingStudy::find($data['study_id']) : null, $request->user(), $data['title'] ?? null);
        } catch (RuntimeException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->route('superadmin.tools.content.seo.index', ['_fragment' => 'drafts'])
            ->with('success', 'Agent mulai menulis artikel "'.$data['keyword'].'". Biasanya 3–6 menit.');
    }

    public function export(Request $request, MarketingArticleDraft $draft): RedirectResponse
    {
        $data = $request->validate(['category_id' => ['required', 'uuid', 'exists:web_category_articles,id']], ['category_id.required' => 'Pilih kategori artikel dulu.']);

        try {
            $article = $this->writer->export($draft, WebCategoryArticle::findOrFail($data['category_id']), $request->user());
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('superadmin.web.articles.edit', $article->getKey())
            ->with('success', 'Draf disalin sebagai artikel NONAKTIF. Tambahkan gambar, periksa isinya, lalu ubah status ke Aktif untuk menayangkan.');
    }

    public function destroyDraft(MarketingArticleDraft $draft): RedirectResponse
    {
        abort_if($draft->isWriting(), 422, 'Artikel masih ditulis.');

        $draft->delete();

        return back()->with('success', 'Draf dihapus. Artikel yang sudah disalin ke Website tidak ikut terhapus.');
    }

    public function knowledge(Request $request, MarketingStudy $study): RedirectResponse
    {
        try {
            $this->studies->saveToKnowledge($study, $request->user());
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Disimpan ke pengetahuan Agent Bizbos ("Perbandingan dengan aplikasi lain"). Bisa diubah di Tools › Inbox › Agent Bizbos.');
    }
}
