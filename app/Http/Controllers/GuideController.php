<?php

namespace App\Http\Controllers;

use App\Models\WebArticle;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * Menu Panduan & Tutorial (dropdown profil): tutorial untuk pengguna yang sudah login.
 * Isinya ditulis di Superadmin › Web › Artikel dengan kategori "Panduan" (WebCategoryArticle::GUIDE_SLUG),
 * tidak tampil di website publik. Urutan mengikuti nomor di judul ("1. …", "2. …").
 */
class GuideController extends Controller
{
    public function index(Request $request): View
    {
        $search = mb_substr(trim((string) $request->query('q', '')), 0, 100);

        $guides = $this->guides()
            ->when($search !== '', fn (Collection $all) => $all->filter(fn (WebArticle $g) => Str::contains(
                Str::lower($g->title.' '.strip_tags((string) $g->description)), Str::lower($search))))
            ->values();

        return view('guides.index', ['guides' => $guides, 'search' => $search]);
    }

    public function show(string $slug): View
    {
        $guides = $this->guides();
        $index = $guides->search(fn (WebArticle $g) => $g->slug === $slug);
        abort_if($index === false, 404);

        $guide = $guides[$index];

        return view('guides.show', [
            'guide' => $guide,
            // Isi ditulis dalam Markdown; HTML mentah di-escape supaya aman.
            'body' => Str::markdown((string) $guide->description, ['html_input' => 'escape', 'allow_unsafe_links' => false]),
            'previous' => $guides[$index - 1] ?? null,
            'next' => $guides[$index + 1] ?? null,
        ]);
    }

    /** @return Collection<int, WebArticle> panduan aktif, urut alami sesuai nomor di judul. */
    private function guides(): Collection
    {
        return WebArticle::guides()
            ->get(['id', 'title', 'slug', 'description', 'images', 'date_publish'])
            ->sortBy('title', SORT_NATURAL | SORT_FLAG_CASE)
            ->values();
    }
}
