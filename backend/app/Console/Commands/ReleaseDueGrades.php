<?php

namespace App\Console\Commands;

use App\Services\Grading\GradingMidtermService;
use App\Services\Grading\GradingWorkflowService;
use Illuminate\Console\Command;

class ReleaseDueGrades extends Command
{
    protected $signature = 'grading:release-due';

    protected $description = 'Publish approved grade sheets whose release schedule is due';

    public function handle(GradingWorkflowService $workflow, GradingMidtermService $midterms): int
    {
        $count = $workflow->processDue();
        $this->info("Processed {$count} due grade release schedule(s).");
        $this->info('Published '.$midterms->processDue().' scheduled Midterm grade sheet(s).');

        return self::SUCCESS;
    }
}
