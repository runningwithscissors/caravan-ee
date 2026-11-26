<?php

namespace BisonDigital\Corral\Commands;

use BisonDigital\Corral\Bundle\BundleInvalid;
use BisonDigital\Corral\Bundle\BundleReader;
use BisonDigital\Corral\Import\Context;
use BisonDigital\Corral\Import\ImportJob;
use BisonDigital\Corral\Import\Lock;
use BisonDigital\Corral\Import\Report;
use BisonDigital\Corral\Plan\Plan;
use ExpressionEngine\Cli\Cli;

/**
 * Runs a job under the lock with console progress. Shared by import and resume.
 */
final class Runner
{
    public static function run(Cli $cli, ImportJob $job, BundleReader $bundle, Plan $plan, bool $debug): void
    {
        $lock = new Lock();
        if (! $lock->acquire()) {
            $cli->fail('Another Corral import or undo is running (database connection ' . $lock->holder() . '). Wait for it to finish, then run: php system/ee/eecli.php corral:resume ' . $job->id());
        }

        $options = $job->options();
        $ctx = new Context($bundle, $plan, new Report(), (int) (ee()->config->item('site_id') ?: 1), $options['media_from'] ?? null, ! empty($options['dry_run']), fn (string $m) => $cli->write($m));
        $job->attach($ctx);

        $cli->write("Job {$job->id()}");
        $last = '';
        try {
            $job->run(function (string $phase, int $done, ?int $total) use ($cli, $debug, &$last) {
                $line = sprintf('  %-24s %s', $phase, $total ? "{$done}/{$total}" : 'done');
                if ($debug) {
                    $line .= sprintf('   memory %.1f MB, peak %.1f MB', memory_get_usage() / 1048576, memory_get_peak_usage() / 1048576);
                }
                if ($debug || $phase !== $last || ($total && $done >= $total)) {
                    $cli->write($line);
                }
                $last = $phase;
            });
        } catch (\Throwable $e) {
            $lock->release();
            $cli->error('Import failed: ' . $e->getMessage());
            $cli->write('The job was kept. Fix the cause, then resume with: php system/ee/eecli.php corral:resume ' . $job->id());
            if ($debug) {
                $cli->write($e->getTraceAsString());
            }
            exit(1);
        }
        $lock->release();

        $cli->info('Import finished.');
        foreach ($ctx->report->toArray()['counts'] as $phase => $counts) {
            $cli->write(sprintf('  %-12s %s', $phase, json_encode($counts)));
        }
        $cli->write('Report:    ' . $job->dir() . '/report.md (and report.json)');
        $cli->write('Redirects: ' . $job->dir() . '/redirects.csv');
    }

    public static function openBundle(Cli $cli, string $path): BundleReader
    {
        try {
            return BundleReader::open($path);
        } catch (BundleInvalid $e) {
            $cli->error('Bundle rejected:');
            foreach ($e->problems() as $problem) {
                $cli->write('  - ' . $problem);
            }
            exit(3);
        }
    }
}
