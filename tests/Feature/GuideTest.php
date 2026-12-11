<?php

use App\Models\User;
use App\Models\WebArticle;
use App\Models\WebCategoryArticle;

/*
| Panduan & Tutorial: artikel kategori "Panduan" tampil di dalam aplikasi (pengguna login),
| urut sesuai nomor di judul, dan tidak ikut tampil di website publik (API artikel).
*/

beforeEach(function () {
    $guide = WebCategoryArticle::create(['name' => 'Panduan', 'slug' => WebCategoryArticle::GUIDE_SLUG, 'status' => 'active']);
    $tips = WebCategoryArticle::create(['name' => 'Tips', 'slug' => 'tips', 'status' => 'active']);
    $make = fn ($category, string $title, string $slug) => WebArticle::create([
        'web_category_article_id' => $category->id, 'title' => $title, 'slug' => $slug,
        'description' => "## Langkah\n\n1. Buka menu **Jadwal**\n\n<script>alert(1)</script>", 'images' => 'web/images/articles/contoh.jpg',
        'status' => 'active', 'date_publish' => now(),
    ]);

    $make($guide, '10. Progres & raport', 'progres-raport');
    $make($guide, '2. Membuat jadwal rutin', 'membuat-jadwal-rutin');
    $make($guide, '1. Daftar akun', 'daftar-akun');
    $make($tips, 'Tips menagih SPP', 'tips-menagih-spp');
});

it('menampilkan panduan untuk pengguna login, urut sesuai nomor', function () {
    $this->actingAs(User::factory()->create())->get(route('guides.index'))
        ->assertOk()
        ->assertSeeInOrder(['1. Daftar akun', '2. Membuat jadwal rutin', '10. Progres &amp; raport'], false)
        ->assertDontSee('Tips menagih SPP');
});

it('isi panduan dirender dari Markdown dengan HTML mentah di-escape', function () {
    $this->actingAs(User::factory()->create())->get(route('guides.show', 'membuat-jadwal-rutin'))
        ->assertOk()
        ->assertSee('<strong>Jadwal</strong>', false)
        ->assertDontSee('<script>alert(1)</script>', false)
        ->assertSee('1. Daftar akun')            // sebelumnya
        ->assertSee('10. Progres &amp; raport', false); // berikutnya
});

it('artikel biasa tidak bisa dibuka lewat Panduan, dan tamu diarahkan ke login', function () {
    $this->actingAs(User::factory()->create())->get(route('guides.show', 'tips-menagih-spp'))->assertNotFound();
    auth()->logout();
    $this->get(route('guides.index'))->assertRedirect(route('login'));
});

it('panduan tidak tampil di API artikel website', function () {
    config(['services.frontend.key' => 'test-key']);
    $headers = ['X-API-KEY' => 'test-key'];

    $slugs = collect($this->getJson('/api/frontend/articles', $headers)->json('data'))->pluck('slug');
    expect($slugs->all())->toBe(['tips-menagih-spp']);

    $this->getJson('/api/frontend/articles/daftar-akun', $headers)->assertNotFound();
});
