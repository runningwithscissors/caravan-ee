<?php

namespace BisonDigital\Corral\Commands;

use BisonDigital\Corral\Import\ImportJob;
use BisonDigital\Corral\Plan\Plan;
use BisonDigital\Corral\Plan\PlanConflict;
use BisonDigital\Corral\Plan\Planner;
use ExpressionEngine\Cli\Cli;

/**
 * `corral:import <bundle>` — import a bundle according to its plan.
 */
class CommandImport extends Cli
{
    public $name = 'Corral: import a bundle';
    public $signature = 'corral:import';
    public $description = 'Imports a Caravan bundle into ExpressionEngine according to its plan. Re-running updates in place; an interrupted run continues with corral:resume.';
    public $summary = 'Import a bundle.';
    public $usage = 'php eecli.php corral:import <bundle.zip|dir> [--plan=<path>] [--media-from=<dir>] [--batch-size=100] [--only=structure|members|categories|media|entries|seo|redirects] [--dry-run] [--slice=<seconds>] [--debug]';
    public $commandOptions = [
        'plan:'       => 'Plan file (default: <bundle>.corral-plan.json if it exists, otherwise the default plan).',
        'media-from:' => 'A copy of the WordPress uploads directory, readable from this server.',
        'batch-size:' => 'Records per batch (default 100).',
        'only:'       => 'Run one phase group: structure, members, categories, media, entries, seo or redirects.',
        'dry-run'     => 'Validate every record against the plan; write nothing.',
        'slice:'      => 'Run one slice of at most this many seconds, then pause (resume continues).',
        'debug'       => 'Print memory use per batch, and stack traces on failure.',
    ];

    public function handle()
    {
        $path = (string) $this->getFirstUnnamedArgument(null, null, true);
        $bundle = Runner::openBundle($this, $path);

        try {
            $planPath = (string) $this->option('--plan', Plan::defaultPath($bundle->source()));
            $plan = is_file($planPath) ? Plan::load($planPath) : new Plan((new Planner($bundle))->build());
            $plan->validate();
        } catch (PlanConflict $e) {
            $this->error('The plan is not valid:');
            foreach ($e->problems() as $problem) {
                $this->write('  - ' . $problem);
            }
            exit(3);
        }
        if ($plan->sourceSite() !== $bundle->sourceSite()) {
            $this->fail(sprintf('The plan is for %s but the bundle is from %s.', $plan->sourceSite(), $bundle->sourceSite()));
        }

        $mediaFrom = $this->option('--media-from');
        if ($mediaFrom !== null && ! is_dir((string) $mediaFrom)) {
            $this->fail("--media-from {$mediaFrom} is not a directory readable from this server.");
        }
        $only = $this->option('--only');
        if ($mediaFrom === null && in_array($only, [null, 'media'], true)) {
            $this->error('No --media-from: files will not be imported, and file fields will stay empty.');
        }

        if ($this->option('--dry-run', false)) {
            $report = (new \BisonDigital\Corral\Import\DryRun($bundle, $plan, $mediaFrom === null ? null : (string) $mediaFrom))->run();
            $this->info('Dry run: nothing was written.');
            foreach ($report->toArray()['counts'] as $phase => $counts) {
                $this->write(sprintf('  %-12s %s', $phase, json_encode($counts)));
            }
            foreach ($report->notes() as $topic => $items) {
                $this->write(sprintf('  %s: %d (%s)', $topic, array_sum($items), implode(', ', array_slice(array_keys($items), 0, 4)) . (count($items) > 4 ? ', …' : '')));
            }
            exit(0);
        }

        $holder = (new \BisonDigital\Corral\Import\Lock())->holder();
        if ($holder !== null) {
            $this->fail("Another Corral import or undo is running (database connection {$holder}). Wait for it to finish.");
        }

        try {
            $job = ImportJob::create($bundle, $plan, [
                'batch_size' => max(1, (int) $this->option('--batch-size', 100)),
                'media_from' => $mediaFrom === null ? null : rtrim((string) $mediaFrom, '/'),
                'only'       => $only,
                'dry_run'    => (bool) $this->option('--dry-run', false),
                'started_by' => 0,
            ]);
        } catch (\InvalidArgumentException $e) {
            $this->fail($e->getMessage());
        }

        $slice = $this->option('--slice');
        Runner::run($this, $job, $bundle, $plan, (bool) $this->option('--debug', false), $slice === null ? null : max(1.0, (float) $slice));
    }
}
