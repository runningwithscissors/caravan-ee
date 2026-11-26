<?php

namespace BisonDigital\Corral\Commands;

use ExpressionEngine\Cli\Cli;

/**
 * `corral:status` (built in a later step).
 */
class CommandStatus extends Cli
{
    public $name = 'Corral: status';
    public $signature = 'corral:status';
    public $description = 'Not built yet.';
    public $summary = 'Not built yet.';
    public $usage = 'php eecli.php corral:status';
    public $commandOptions = [];

    public function handle()
    {
        $this->fail('corral:status is not built yet.');
    }
}
