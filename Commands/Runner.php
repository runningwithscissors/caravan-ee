<?php

namespace BisonDigital\Caravan\Commands;

use BisonDigital\Caravan\Bundle\BundleInvalid;
use BisonDigital\Caravan\Bundle\BundleReader;
use BisonDigital\Caravan\Import\ImportJob;
use BisonDigital\Caravan\Import\JobRunner;
use BisonDigital\Caravan\Import\Lock;
use BisonDigital\Caravan\Plan\Plan;
use ExpressionEngine\Cli\Cli;

/**
 * Runs a job under the lock with console progress. Shared by import and resume.
 */
final class Runner
{
    public static function run(Cli $cli, ImportJob $job, BundleReader $bundle, Plan $plan, bool $debug, ?float $slice = null): void
    {
        $cli->write("Job {$job->id()}");
        $last = '';
        $ctx = null;
        try {
            $result = JobRunner::run($job, $bundle, $plan, $slice, function (string $phase, int $done, ?int $total) use ($cli, $debug, &$last) {
                $line = sprintf('  %-24s %s', $phase, $total ? "{$done}/{$total}" : 'done');
                if ($debug) {
                    $line .= sprintf('   memory %.1f MB, peak %.1f MB', memory_get_usage() / 1048576, memory_get_peak_usage() / 1048576);
                }
                if ($debug || $phase !== $last || ($total && $done >= $total)) {
                    $cli->write($line);
                }
                $last = $phase;
            }, fn (string $m) => $cli->write($m), $ctx);
        } catch (\Throwable $e) {
            $cli->error('Import failed: ' . $e->getMessage());
            $cli->write('The job was kept. Fix the cause, then resume with: php system/ee/eecli.php caravan:resume ' . $job->id());
            if ($debug) {
                $cli->write($e->getTraceAsString());
            }
            exit(1);
        }

        if ($result === JobRunner::LOCKED) {
            $cli->fail('Another Caravan import or undo is running (database connection ' . (new Lock())->holder() . '). Wait for it to finish, then run: php system/ee/eecli.php caravan:resume ' . $job->id());
        }
        if ($result === 'paused') {
            $cli->info(sprintf('Slice done; the job is paused at %s. Continue with: php system/ee/eecli.php caravan:resume %s', $job->currentPhase(), $job->id()));
            exit(0);
        }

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
