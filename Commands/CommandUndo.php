<?php

namespace BisonDigital\Corral\Commands;

use ExpressionEngine\Cli\Cli;

/**
 * `corral:undo` (built in a later step).
 */
class CommandUndo extends Cli
{
    public $name = 'Corral: undo';
    public $signature = 'corral:undo';
    public $description = 'Not built yet.';
    public $summary = 'Not built yet.';
    public $usage = 'php eecli.php corral:undo';
    public $commandOptions = [];

    public function handle()
    {
        $this->fail('corral:undo is not built yet.');
    }
}
