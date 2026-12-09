<?php

namespace App\Services\Ai;

use App\Models\AiProvider;
use App\Models\WaAiBot;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Satu pintu ke penyedia AI, kunci API hanya di server.
 * complete(): satu prompt, jawaban JSON (fitur AI platform). chat(): percakapan, jawaban teks biasa (AI Bot WhatsApp).
 */
class AiClient
{
    /** Model pengganti untuk satu pemanggilan (mis. dipilih di Asisten AI); null = model milik penyedia. */
    private ?string $model = null;

    /** Pemakaian token dari panggilan chatCached() terakhir (usage Anthropic), untuk catatan biaya agent. */
    public array $lastUsage = [];

    public function __construct(private readonly AiProvider|WaAiBot $provider)
    {
    }

    /** Salinan klien yang memakai model lain dari penyedia yang sama (kunci & alamat tetap). */
    public function withModel(?string $model): self
    {
        $clone = clone $this;
        $clone->model = filled($model) ? $model : null;

        return $clone;
    }

    public function modelId(): string
    {
        return $this->model ?? $this->provider->model;
    }

    /**
     * Claude Haiku 5.5 / Sonnet 5.5 berpikir dulu secara bawaan (adaptive thinking). Pemikiran itu ikut dihitung
     * ke max_tokens dan ditagih sebagai output, sehingga balasan pendek bisa habis untuk berpikir lalu kosong.
     * Untuk chat dan teks singkat kita matikan; hanya untuk Anthropic langsung (Classai belum tentu mendukung).
     *
     * @return array<string, mixed>
     */
    private function thinkingOptions(): array
    {
        if ($this->provider->driver !== 'anthropic') {
            return [];
        }

        $model = strtolower($this->modelId());

        return match (true) {
            str_starts_with($model, 'claude-haiku-5') => ['thinking' => ['type' => 'disabled']],
            str_starts_with($model, 'claude-sonnet-5') => ['thinking' => ['type' => 'between_tools']],
            default => [],
        };
    }

    public static function make(): self
    {
        $provider = AiProvider::active();

        if (! $provider) {
            throw new RuntimeException('Fitur AI belum diaktifkan oleh admin. Silakan isi konten secara manual dulu ya.');
        }

        return new self($provider);
    }

    public function complete(string $system, string $prompt, int $maxTokens = 2000): string
    {
        $text = $this->send($system, [['role' => 'user', 'content' => $prompt]], $maxTokens, true, 60);

        if (trim($text) === '') {
            throw new RuntimeException('AI tidak memberikan jawaban. Coba ubah deskripsinya lalu ulangi.');
        }

        return $text;
    }

    /** @param  array<int, array{role: 'user'|'assistant', content: string}>  $messages */
    public function chat(string $system, array $messages, int $maxTokens = 400): string
    {
        $text = trim($this->send($system, $messages, $maxTokens, false, 30));

        if ($text === '') {
            throw new RuntimeException('AI tidak memberikan jawaban.');
        }

        return $text;
    }

    /**
     * Percakapan dengan system prompt dua bagian (dipakai Agent Bizbos):
     * $stable = bagian yang sama di setiap balasan (persona + basis pengetahuan), $dynamic = aturan untuk pesan ini.
     * Anthropic resmi: $stable ditandai cache_control (prompt caching), jadi balasan berikutnya jauh lebih murah.
     * Penyedia lain: digabung jadi satu system prompt lewat chat() seperti biasa. complete()/chat() tidak berubah.
     *
     * @param  array<int, array{role: 'user'|'assistant', content: string}>  $messages
     */
    public function chatCached(string $stable, string $dynamic, array $messages, int $maxTokens = 400): string
    {
        if ($this->provider->driver !== 'anthropic') {
            return $this->chat(trim($stable."\n\n".$dynamic), $messages, $maxTokens);
        }

        try {
            $response = Http::timeout(30)->withHeaders([
                'x-api-key' => $this->provider->api_key,
                'anthropic-version' => '2023-06-01',
            ])->post($this->provider->baseUrl().'/messages', [
                'model' => $this->modelId(),
                'max_tokens' => $maxTokens,
                'system' => array_values(array_filter([
                    // Cache 1 jam: chat WhatsApp sering berjarak > 5 menit, cache 5 menit keburu habis lalu ditulis ulang (lebih mahal).
                    ['type' => 'text', 'text' => $stable, 'cache_control' => ['type' => 'ephemeral', 'ttl' => '1h']],
                    trim($dynamic) !== '' ? ['type' => 'text', 'text' => $dynamic] : null,
                ])),
                'messages' => $messages,
            ] + $this->thinkingOptions());
        } catch (Throwable $e) {
            report($e);

            throw new RuntimeException('Layanan AI sedang tidak bisa dihubungi. Coba lagi sebentar lagi.');
        }

        $this->lastUsage = (array) $response->json('usage', []);
        $text = trim($this->text($response, 'anthropic'));

        if ($text === '') {
            throw new RuntimeException('AI tidak memberikan jawaban.');
        }

        return $text;
    }

    /**
     * Riset dengan pencarian web resmi Claude (server tool web_search). Hanya penyedia Anthropic.
     * Mengembalikan teks jawaban + daftar hasil pencarian yang BENAR-BENAR dibuka (untuk memverifikasi sumber)
     * + kutipan (citations). Jeda panjang (stop_reason pause_turn) dilanjutkan otomatis, maks 4 kali.
     *
     * @param  array{city?: string, region?: string, country?: string, timezone?: string}  $location
     * @return array{text: string, results: list<array{url: string, title: string, page_age: ?string}>, citations: list<array{url: string, title: string, cited_text: string}>, searches: int}
     */
    public function research(string $system, string $prompt, int $maxTokens = 4000, int $maxSearches = 8, array $location = []): array
    {
        if ($this->provider->driver !== 'anthropic') {
            throw new RuntimeException('Riset web butuh penyedia Anthropic (Claude langsung). Pilih di pengaturan riset.');
        }

        $tool = ['type' => 'web_search_20250305', 'name' => 'web_search', 'max_uses' => max(1, min(20, $maxSearches))]
            + ($location !== [] ? ['user_location' => ['type' => 'approximate'] + $location] : []);
        $messages = [['role' => 'user', 'content' => $prompt]];
        $text = '';
        $results = [];
        $citations = [];
        $searches = 0;

        for ($turn = 0; $turn < 5; $turn++) {
            try {
                $response = Http::timeout(240)->withHeaders([
                    'x-api-key' => $this->provider->api_key,
                    'anthropic-version' => '2023-06-01',
                ])->post($this->provider->baseUrl().'/messages', [
                    'model' => $this->modelId(),
                    'max_tokens' => $maxTokens,
                    'system' => $system,
                    'messages' => $messages,
                    'tools' => [$tool],
                ]);
            } catch (Throwable $e) {
                report($e);

                throw new RuntimeException('Layanan AI sedang tidak bisa dihubungi. Coba lagi sebentar lagi.');
            }

            if (! $response->successful()) {
                $this->text($response, 'anthropic'); // melempar RuntimeException dengan pesan yang ramah
            }

            $content = (array) $response->json('content', []);

            foreach ($content as $block) {
                $type = $block['type'] ?? '';

                if ($type === 'server_tool_use') {
                    $searches++;
                } elseif ($type === 'web_search_tool_result' && array_is_list((array) ($block['content'] ?? null))) {
                    foreach ((array) $block['content'] as $item) {
                        if (($item['type'] ?? '') === 'web_search_result' && is_string($item['url'] ?? null)) {
                            $results[$item['url']] = ['url' => $item['url'], 'title' => (string) ($item['title'] ?? ''), 'page_age' => $item['page_age'] ?? null];
                        }
                    }
                } elseif ($type === 'text') {
                    $text .= (string) ($block['text'] ?? '');

                    foreach ((array) ($block['citations'] ?? []) as $citation) {
                        if (is_string($citation['url'] ?? null)) {
                            $citations[] = ['url' => $citation['url'], 'title' => (string) ($citation['title'] ?? ''), 'cited_text' => (string) ($citation['cited_text'] ?? '')];
                        }
                    }
                }
            }

            if ($response->json('stop_reason') !== 'pause_turn') {
                break;
            }

            // Lanjutkan giliran yang dijeda: kirim balik isi asisten apa adanya (termasuk encrypted_content).
            $messages[] = ['role' => 'assistant', 'content' => $content];
        }

        if (trim($text) === '') {
            throw new RuntimeException('AI tidak memberikan hasil riset.');
        }

        return ['text' => $text, 'results' => array_values($results), 'citations' => $citations, 'searches' => $searches];
    }

    private function send(string $system, array $messages, int $maxTokens, bool $json, int $timeout): string
    {
        $driver = $this->provider->driver;

        try {
            $response = match ($driver) {
                // Kunci lewat header, bukan query string, supaya tidak ikut tercatat di log URL.
                'gemini' => Http::timeout($timeout)->withHeaders(['x-goog-api-key' => $this->provider->api_key])->post($this->provider->baseUrl().'/models/'.$this->modelId().':generateContent', [
                    'systemInstruction' => ['parts' => [['text' => $system]]],
                    'contents' => array_map(fn ($m) => ['role' => $m['role'] === 'assistant' ? 'model' : 'user', 'parts' => [['text' => $m['content']]]], $messages),
                    'generationConfig' => array_filter(['responseMimeType' => $json ? 'application/json' : null, 'maxOutputTokens' => $maxTokens]),
                ]),
                // classai: Classai Router menerima format Anthropic Messages yang sama (x-api-key juga diterima).
                'anthropic', 'classai' => Http::timeout($timeout)->withHeaders([
                    'x-api-key' => $this->provider->api_key,
                    'anthropic-version' => '2023-06-01',
                ])->post($this->provider->baseUrl().'/messages', [
                    'model' => $this->modelId(),
                    'max_tokens' => $maxTokens,
                    'system' => $system,
                    'messages' => $messages,
                ] + $this->thinkingOptions()),
                // openai, deepseek, openrouter: format chat completions yang sama.
                default => Http::timeout($timeout)->withToken($this->provider->api_key)->post($this->provider->baseUrl().'/chat/completions', array_filter([
                    'model' => $this->modelId(),
                    'max_tokens' => $maxTokens,
                    'response_format' => $json ? ['type' => 'json_object'] : null,
                    'messages' => [['role' => 'system', 'content' => $system], ...$messages],
                ])),
            };
        } catch (Throwable $e) {
            report($e);

            throw new RuntimeException('Layanan AI sedang tidak bisa dihubungi. Coba lagi sebentar lagi.');
        }

        return $this->text($response, $driver);
    }

    private function text(Response $response, string $driver): string
    {
        if ($response->failed()) {
            report(new RuntimeException('AI '.$driver.' HTTP '.$response->status().': '.mb_substr($response->body(), 0, 500)));

            throw new RuntimeException(self::errorMessage($response->status()));
        }

        $text = match ($driver) {
            'gemini' => $response->json('candidates.0.content.parts.0.text'),
            // Model Claude baru bisa mengawali jawaban dengan blok non-teks (mis. thinking),
            // jadi gabungkan semua blok bertipe text, bukan hanya blok pertama.
            'anthropic', 'classai' => collect((array) $response->json('content', []))
                ->filter(fn ($block) => is_array($block) && ($block['type'] ?? 'text') === 'text' && is_string($block['text'] ?? null))
                ->pluck('text')
                ->implode("\n"),
            default => $response->json('choices.0.message.content'),
        };

        if (! is_string($text) || trim($text) === '') {
            report(new RuntimeException('AI '.$driver.' jawaban kosong: stop_reason='.(string) $response->json('stop_reason')
                .' blok='.collect((array) $response->json('content', []))->pluck('type')->implode(',')));

            return '';
        }

        return $text;
    }

    /** Pesan untuk user dari kode HTTP penyedia (tanpa isi balasan mentah, yang bisa memuat detail internal). */
    public static function errorMessage(int $status): string
    {
        return match ($status) {
            401 => 'API key AI ditolak penyedia. Periksa kembali API key-nya.',
            402 => 'Saldo atau paket di penyedia AI sudah habis. Isi ulang dulu, lalu coba lagi.',
            403 => 'API key AI ditolak penyedia atau tidak diizinkan memakai model ini.',
            404 => 'Model AI tidak ditemukan atau sedang tidak aktif. Pilih model lain.',
            429 => 'Kuota atau batas pemakaian AI di penyedia sudah habis.',
            default => 'Layanan AI sedang bermasalah (kode '.$status.'). Coba lagi sebentar lagi.',
        };
    }
}
