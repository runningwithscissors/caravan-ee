<?php

namespace BisonDigital\Corral\Commands;

use BisonDigital\Corral\Bundle\BundleInvalid;
use BisonDigital\Corral\Bundle\BundleReader;
use ExpressionEngine\Cli\Cli;

/**
 * `corral:plan <bundle>` — verify a bundle and write the editable mapping plan.
 *
 * Writes only the plan file. Never touches the EE database.
 */
class CommandPlan extends Cli
{
    public $name = 'Corral: plan an import';
    public $signature = 'corral:plan';
    public $description = 'Verifies a Caravan bundle and writes the editable mapping plan (corral-plan.json). Writes nothing to ExpressionEngine.';
    public $summary = 'Verify a bundle and write its mapping plan.';
    public $usage = 'php eecli.php corral:plan <bundle.zip|dir> [--plan=<path>] [--existing=reuse|fail]';

    public $commandOptions = [
        'plan:'     => 'Where to write the plan (default: next to the bundle, <bundle>.corral-plan.json).',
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
    }
}
