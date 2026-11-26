<?php

namespace BisonDigital\Corral\Commands;

use ExpressionEngine\Cli\Cli;

/**
 * `corral:resume` (built in a later step).
 */
class CommandResume extends Cli
{
    public $name = 'Corral: resume';
    public $signature = 'corral:resume';
    public $description = 'Not built yet.';
    public $summary = 'Not built yet.';
    public $usage = 'php eecli.php corral:resume';
    public $commandOptions = [];

    public function handle()
    {
        $this->fail('corral:resume is not built yet.');
    }
}
