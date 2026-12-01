<?php

namespace BisonDigital\Caravan\Commands;

use BisonDigital\Caravan\Import\ImportJob;
use BisonDigital\Caravan\Plan\Plan;
use BisonDigital\Caravan\Plan\PlanConflict;
use BisonDigital\Caravan\Plan\Planner;
use ExpressionEngine\Cli\Cli;

/**
 * `caravan:import <bundle>` — import a bundle according to its plan.
 */
class CommandImport extends Cli
{
    public $name = 'Caravan: import a bundle';
    public $signature = 'caravan:import';
    public $description = 'Imports a WordPress bundle (from Caravan for WordPress) into ExpressionEngine according to its plan. Re-running updates in place; an interrupted run continues with caravan:resume.';
    public $summary = 'Import a bundle.';
    public $usage = 'php eecli.php caravan:import <bundle.zip|dir> [--plan=<path>] [--media-from=<dir>] [--batch-size=100] [--only=structure|members|categories|media|entries|seo|redirects] [--dry-run] [--slice=<seconds>] [--debug]';
    public $commandOptions = [
        'plan:'       => 'Plan file (default: <bundle>.caravan-plan.json if it exists, otherwise the default plan).',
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
            $report = (new \BisonDigital\Caravan\Import\DryRun($bundle, $plan, $mediaFrom === null ? null : (string) $mediaFrom))->run();
            $this->info('Dry run: nothing was written.');
            foreach (\BisonDigital\Caravan\Import\Summary::lines($report->toArray()['counts']) as $line) {
                $this->write('  ' . $line);
            }
            foreach ($report->previews() as $label => $lines) {
                $this->write('  ' . $label . ':');
                foreach ($lines as $line) {
                    $this->write('    ' . $line);
                }
            }
            foreach (\BisonDigital\Caravan\Plan\Warnings::for($plan) as $w) {
                $this->error('Warning: ' . $w);
            }
            foreach (\BisonDigital\Caravan\Import\Summary::notes($report->notes()) as $line) {
                $this->write('  ' . $line);
            }
            exit(0);
        }

        $holder = (new \BisonDigital\Caravan\Import\Lock())->holder();
        if ($holder !== null) {
            $this->fail("Another Caravan import or undo is running (database connection {$holder}). Wait for it to finish.");
        }

        foreach (\BisonDigital\Caravan\Plan\Warnings::for($plan) as $w) {
            $this->error('Warning: ' . $w);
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
