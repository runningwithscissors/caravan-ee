<?php

namespace BisonDigital\Caravan\Commands;

use BisonDigital\Caravan\Import\ImportJob;
use BisonDigital\Caravan\Plan\Plan;
use ExpressionEngine\Cli\Cli;

/**
 * `caravan:resume <job_id>` — continue a failed or interrupted import where it stopped.
 */
class CommandResume extends Cli
{
    public $name = 'Caravan: resume an import';
    public $signature = 'caravan:resume';
    public $description = 'Continues a failed or interrupted import from its last committed batch, with the same plan and options.';
    public $summary = 'Resume an interrupted import.';
    public $usage = 'php eecli.php caravan:resume <job_id> [--slice=<seconds>] [--debug]';
    public $commandOptions = [
        'slice:'      => 'Run one slice of at most this many seconds, then pause (resume continues).',
        'debug' => 'Print memory use per batch, and stack traces on failure.',
    ];

    public function handle()
    {
        $id = (string) $this->getFirstUnnamedArgument(null, null, true);
        $job = ImportJob::load($id);
        if (! $job) {
            $this->fail("No import job {$id}. List jobs with: php system/ee/eecli.php caravan:status");
        }
        if ($job->finished()) {
            $this->info('That import already finished.');
            exit(0);
        }

        $bundle = Runner::openBundle($this, $job->bundlePath());
        $plan = Plan::load($job->planPath());
        $this->write(sprintf('Resuming at %s.', $job->currentPhase()));
        $slice = $this->option('--slice');
        Runner::run($this, $job, $bundle, $plan, (bool) $this->option('--debug', false), $slice === null ? null : max(1.0, (float) $slice));
    }
}
