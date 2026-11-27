<?php

namespace BisonDigital\Caravan\Import;

use BisonDigital\Caravan\Bundle\BundleReader;
use BisonDigital\Caravan\Plan\Plan;

/**
 * Runs a job (whole or one slice) under the import lock with a fresh Context. Shared by the
 * CLI runner and the control panel.
 */
final class JobRunner
{
    public const LOCKED = 'locked';

    /**
     * @param callable(string $phase, int $done, ?int $total): void $progress
     * @param callable(string): void                               $log
     * @return string 'finished', 'paused', or self::LOCKED when another process holds the lock.
     * @throws \Throwable The job is marked failed first.
     */
    public static function run(ImportJob $job, BundleReader $bundle, Plan $plan, ?float $budget, callable $progress, callable $log, ?Context &$ctx = null): string
    {
        Runtime::prepare();
        $lock = new Lock();
        if (! $lock->acquire()) {
            return self::LOCKED;
        }
        try {
            $options = $job->options();
            $ctx = new Context($bundle, $plan, new Report(), (int) (ee()->config->item('site_id') ?: 1), $options['media_from'] ?? null, ! empty($options['dry_run']), $log);
            $job->attach($ctx);
            $finished = $job->run($progress, $budget);
        } finally {
            $lock->release();
        }

        return $finished ? 'finished' : 'paused';
    }

    /**
     * Reopen a job's bundle and plan (resume, CP slices).
     *
     * @return array{0: BundleReader, 1: Plan}
     */
    public static function open(ImportJob $job): array
    {
        return [BundleReader::open($job->bundlePath()), Plan::load($job->planPath())];
    }
}
