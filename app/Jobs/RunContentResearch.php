<?php

namespace App\Jobs;

use App\Models\ContentResearchReport;
use App\Services\Marketing\ResearchAgent;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Satu putaran Riset Mingguan (pencarian web bisa beberapa menit). Tidak diulang otomatis supaya biaya tidak dobel. */
class RunContentResearch implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(public string $reportId) {}

    public function handle(ResearchAgent $agent): void
    {
        $report = ContentResearchReport::find($this->reportId);

        if ($report && $report->status === 'running') {
            $agent->run($report);
        }
    }
}
