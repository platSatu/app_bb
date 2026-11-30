<?php

namespace App\Jobs;

use App\Models\MarketingStudy;
use App\Services\Marketing\StudyAgent;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Satu riset SEO / kompetitor (pencarian web bisa beberapa menit). Tidak diulang otomatis supaya biaya tidak dobel. */
class RunMarketingStudy implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(public string $studyId) {}

    public function handle(StudyAgent $agent): void
    {
        $study = MarketingStudy::find($this->studyId);

        if ($study && $study->status === 'running') {
            $agent->run($study);
        }
    }
}
