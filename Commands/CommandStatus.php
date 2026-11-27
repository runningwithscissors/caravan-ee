<?php

namespace BisonDigital\Caravan\Commands;

use BisonDigital\Caravan\Import\ImportJob;
use ExpressionEngine\Cli\Cli;

/**
 * `caravan:status [<job_id>]` — list import jobs, or show one.
 */
class CommandStatus extends Cli
{
    public $name = 'Caravan: import status';
    public $signature = 'caravan:status';
    public $description = 'Lists import jobs, or shows one job\'s phase, progress and error.';
    public $summary = 'Show import jobs.';
    public $usage = 'php eecli.php caravan:status [<job_id>]';
    public $commandOptions = [];

    public function handle()
    {
        $id = (string) $this->getFirstUnnamedArgument();
        if ($id !== '') {
            $job = ImportJob::load($id);
            if (! $job) {
                $this->fail("No import job {$id}.");
            }
            $s = $job->state();
            $this->write("Job {$id}: {$job->displayStatus()} at {$job->currentPhase()} (offset {$s['offset']})");
            if (! empty($s['error'])) {
                $this->error($s['error']);
                $this->write('Resume with: php system/ee/eecli.php caravan:resume ' . $id);
            }
            foreach (($s['report']['counts'] ?? []) as $phase => $counts) {
                $this->write(sprintf('  %-12s %s', $phase, json_encode($counts)));
            }
            exit(0);
        }

        $rows = [];
        foreach (ImportJob::all() as $row) {
            $rows[] = [$row['job_id'], ImportJob::load($row['job_id'])->displayStatus(), $row['phase'], date('Y-m-d H:i', (int) $row['created_at']), $row['error'] ? mb_substr($row['error'], 0, 50) : ''];
        }
        if (! $rows) {
            $this->write('No import jobs.');
            exit(0);
        }
        $this->table(['Job', 'Status', 'Phase', 'Started', 'Error'], $rows);
    }
}
