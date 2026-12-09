<?php

use App\Services\Agent\BizbosBrain;
use App\Services\Agent\BizbosKnowledge;
use App\Services\Ai\AiClient;

/** Biaya Agent 1: token tiap balasan dijumlah per hari supaya bisa dipantau di panel Agent. */
it('menjumlah token balasan agent per hari', function () {
    $client = Mockery::mock(AiClient::class);
    $client->shouldReceive('chatCached')->andReturn('Iya Kak, kami memberikan solusi untuk mengelola tempat kursus.');
    $client->lastUsage = ['input_tokens' => 120, 'cache_creation_input_tokens' => 0, 'cache_read_input_tokens' => 7000, 'output_tokens' => 40];
    $brain = Mockery::mock(BizbosBrain::class, [app(BizbosKnowledge::class)])->makePartial();
    $brain->shouldReceive('client')->andReturn($client);

    $brain->answer([['role' => 'user', 'content' => 'ini aplikasi apa ya?']], ['channel' => 'WhatsApp', 'kind' => 'dm']);
    $brain->answer([['role' => 'user', 'content' => 'bisa untuk les musik?']], ['channel' => 'WhatsApp', 'kind' => 'dm']);

    expect(BizbosBrain::usageOn())->toBe(['calls' => 2, 'input' => 240, 'cache_write' => 0, 'cache_read' => 14000, 'output' => 80]);
});
