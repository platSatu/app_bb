<?php

namespace App\Jobs;

use App\Models\MarketingArticleDraft;
use App\Services\Marketing\ArticleWriter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Menulis satu draf artikel blog (riset web + menulis). Tidak diulang otomatis supaya biaya tidak dobel. */
class WriteArticleDraft implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(public string $draftId) {}

    public function handle(ArticleWriter $writer): void
    {
        $draft = MarketingArticleDraft::find($this->draftId);

        if ($draft && $draft->status === 'writing') {
            $writer->write($draft);
        }
    }
}
