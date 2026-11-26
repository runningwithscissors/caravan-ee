<?php

namespace BisonDigital\Corral\Commands;

use BisonDigital\Corral\Bundle\BundleInvalid;
use BisonDigital\Corral\Bundle\BundleReader;
use BisonDigital\Corral\Import\Context;
use BisonDigital\Corral\Import\Lock;
use BisonDigital\Corral\Import\Report;
use BisonDigital\Corral\Import\StructureApplier;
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
    public $description = 'Imports a Caravan bundle into ExpressionEngine according to its plan. Re-running updates in place.';
    public $summary = 'Import a bundle.';
    public $usage = 'php eecli.php corral:import <bundle.zip|dir> [--plan=<path>] [--media-from=<dir>] [--batch-size=100] [--only=structure|members|categories|media|entries] [--dry-run] [--debug]';
    public $commandOptions = [
        'plan:'       => 'Plan file (default: <bundle>.corral-plan.json if it exists, otherwise the default plan).',
        'media-from:' => 'A copy of the WordPress uploads directory, readable from this server.',
        'batch-size:' => 'Records per batch (default 100).',
        'only:'       => 'Run one phase group: structure, members, categories, media or entries.',
        'dry-run'     => 'Validate every record against the plan; write nothing.',
        'debug'       => 'Print memory use per batch.',
    ];

    public function handle()
    {
        $path = (string) $this->getFirstUnnamedArgument(null, null, true);

        try {
            $bundle = BundleReader::open($path);
            $planPath = (string) $this->option('--plan', Plan::defaultPath($bundle->source()));
            $plan = is_file($planPath) ? Plan::load($planPath) : new Plan((new Planner($bundle))->build());
            $plan->validate();
        } catch (BundleInvalid | PlanConflict $e) {
            $this->error('Cannot import:');
            foreach ($e->problems() as $problem) {
                $this->write('  - ' . $problem);
            }
            exit(3);
        }
        if ($plan->sourceSite() !== $bundle->sourceSite()) {
            $this->fail(sprintf('The plan is for %s but the bundle is from %s.', $plan->sourceSite(), $bundle->sourceSite()));
        }

        $lock = new Lock();
        if (! $lock->acquire()) {
            $this->fail('Another Corral import or undo is running (connection ' . $lock->holder() . '). Wait for it to finish.');
        }

        $ctx = new Context($bundle, $plan, new Report(), (int) (ee()->config->item('site_id') ?: 1), $this->option('--media-from'), (bool) $this->option('--dry-run', false), fn (string $m) => $this->write($m));
        try {
            (new StructureApplier($ctx))->apply();
        } finally {
            $lock->release();
        }

        $counts = $ctx->report->counts('structure');
        $this->info('Structure: ' . ($counts ? json_encode($counts) : 'already in place, nothing changed'));
    }
}
