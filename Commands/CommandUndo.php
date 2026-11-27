<?php

namespace BisonDigital\Caravan\Commands;

use BisonDigital\Caravan\Import\IdentityMap;
use BisonDigital\Caravan\Import\Lock;
use BisonDigital\Caravan\Import\Undo;
use ExpressionEngine\Cli\Cli;

/**
 * `caravan:undo` — remove everything Caravan imported from a source site.
 */
class CommandUndo extends Cli
{
    public $name = 'Caravan: undo an import';
    public $signature = 'caravan:undo';
    public $description = 'Deletes every entry, file, category, member, channel, field, field group, category group, status and upload destination Caravan created for a source site. Objects it only reused are kept. Without --force, shows what would be deleted.';
    public $summary = 'Remove everything an import created.';
    public $usage = 'php eecli.php caravan:undo [--source=<site url>] [--force]';
    public $commandOptions = [
        'source:' => 'Source site (manifest.site.home). Required when more than one source has been imported.',
        'force'   => 'Actually delete. Without it, nothing is changed.',
    ];

    public function handle()
    {
        $sources = array_column(ee()->db->distinct()->select('source_site')->get(CARAVAN_TABLE_PREFIX . 'ids')->result_array(), 'source_site');
        $source = (string) $this->option('--source', count($sources) === 1 ? $sources[0] : '');
        if ($source === '') {
            $this->write($sources ? 'Several sources have been imported; pass --source=<one of>: ' . implode(', ', $sources) : 'Nothing has been imported.');
            exit($sources ? 3 : 0);
        }

        $undo = new Undo(new IdentityMap($source));
        $summary = $undo->summary();
        if (! $summary) {
            $this->write("Nothing recorded for {$source}.");
            exit(0);
        }
        $rows = [];
        foreach ($summary as $kind => $n) {
            $rows[] = [$kind, $n['delete'], $n['keep']];
        }
        $this->write("Imported from {$source}:");
        $this->table(['Kind', 'Delete', 'Keep (reused, not created)'], $rows);

        if (! $this->option('--force', false)) {
            $this->write('Dry run: nothing deleted. Re-run with --force to delete.');
            exit(0);
        }

        $lock = new Lock();
        if (! $lock->acquire()) {
            $this->fail('Another Caravan import or undo is running (connection ' . $lock->holder() . '). Try again when it finishes.');
        }
        try {
            $undo->run(fn (string $m) => $this->write('  ' . $m));
        } finally {
            $lock->release();
        }
        $this->info('Undo complete.');
    }
}
