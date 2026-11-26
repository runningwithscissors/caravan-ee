<?php

namespace BisonDigital\Corral\Commands;

use ExpressionEngine\Cli\Cli;

/**
 * `corral:import` (built in a later step).
 */
class CommandImport extends Cli
{
    public $name = 'Corral: import';
    public $signature = 'corral:import';
    public $description = 'Not built yet.';
    public $summary = 'Not built yet.';
    public $usage = 'php eecli.php corral:import';
    public $commandOptions = [];

    public function handle()
    {
        $this->fail('corral:import is not built yet.');
    }
}
