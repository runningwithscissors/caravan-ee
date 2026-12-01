<?php

namespace BisonDigital\Caravan\Commands;

use BisonDigital\Caravan\Bundle\BundleInvalid;
use BisonDigital\Caravan\Bundle\BundleReader;
use BisonDigital\Caravan\Plan\Plan;
use BisonDigital\Caravan\Plan\PlanConflict;
use BisonDigital\Caravan\Plan\Planner;
use ExpressionEngine\Cli\Cli;

/**
 * `caravan:plan <bundle>` — verify a bundle and write the editable mapping plan.
 *
 * Writes only the plan file. Never touches the EE database.
 */
class CommandPlan extends Cli
{
    public $name = 'Caravan: plan an import';
    public $signature = 'caravan:plan';
    public $description = 'Verifies a WordPress bundle (from Caravan for WordPress) and writes the editable mapping plan (caravan-plan.json). Writes nothing to ExpressionEngine.';
    public $summary = 'Verify a bundle and write its mapping plan.';
    public $usage = 'php eecli.php caravan:plan <bundle.zip|dir> [--plan=<path>] [--existing=reuse|fail]';

    public $commandOptions = [
        'plan:'     => 'Where to write the plan (default: next to the bundle, <bundle>.caravan-plan.json).',
        'existing:' => 'When an EE object with the planned short name already exists: reuse (default) or fail.',
    ];

    public function handle()
    {
        $path = (string) $this->getFirstUnnamedArgument(null, null, true);

        try {
            $bundle = BundleReader::open($path);
        } catch (BundleInvalid $e) {
            $this->error('Bundle rejected:');
            foreach ($e->problems() as $problem) {
                $this->write('  - ' . $problem);
            }
            exit(3);
        }

        Output::bundleSummary($this, $bundle);

        try {
            $plan = new Plan((new Planner($bundle, (string) $this->option('--existing', 'reuse')))->build());
            $plan->validate();
        } catch (PlanConflict $e) {
            $this->error('Cannot plan this import:');
            foreach ($e->problems() as $problem) {
                $this->write('  - ' . $problem);
            }
            exit(3);
        }

        $target = (string) $this->option('--plan', Plan::defaultPath($bundle->source()));
        $plan->save($target);

        $this->write('');
        Output::planSummary($this, $plan);
        $this->write('');
        foreach (\BisonDigital\Caravan\Plan\Warnings::for($plan) as $w) {
            $this->error('Warning: ' . $w);
        }
        $this->info('Plan written to ' . $target);
        $this->write('Review or edit it, then run: php system/ee/eecli.php caravan:import ' . $path . ' --plan=' . $target . ' --media-from=<wp-uploads-dir>');
    }
}
