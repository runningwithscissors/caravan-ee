<?php

namespace BisonDigital\Caravan\ControlPanel\Routes;

use BisonDigital\Caravan\ControlPanel\Page;
use BisonDigital\Caravan\Import\ImportJob;
use BisonDigital\Caravan\Import\JobRunner;

/**
 * AJAX (POST, CSRF-checked by EE, Super Admin): run one 10-second slice of a job and
 * return its progress as JSON.
 */
class Slice extends Page
{
    protected $route_path = 'slice';

    public const BUDGET = 10.0;

    public function process($id = false)
    {
        ob_start(); // A notice printed by any code below must not corrupt the JSON (json() discards it).
        ee()->lang->loadfile('caravan');
        self::requireAdmin();
        if (! ee('Request')->isPost()) {
            self::json(['status' => 'error', 'message' => 'POST required'], 405);
        }
        $job = ImportJob::load((string) $id);
        if (! $job) {
            self::json(['status' => 'error', 'message' => lang('caravan_job_not_found')], 404);
        }
        \BisonDigital\Caravan\Import\Context::bootCli();
        @set_time_limit(60);

        $result = $job->finished() ? 'finished' : null;
        $error = null;
        $last = null; // [phase, done, total] from the runner's last progress call
        if ($result === null) {
            try {
                [$bundle, $plan] = JobRunner::open($job);
                $result = JobRunner::run($job, $bundle, $plan, self::BUDGET, static function (string $phase, int $done, ?int $total) use (&$last) {
                    $last = [$phase, $done, $total];
                }, static function () {
                });
            } catch (\Throwable $e) {
                $result = 'failed';
                $error = $e->getMessage();
            }
        }

        $job = ImportJob::load($job->id());
        $s = $job->state();
        self::json([
            // A failure before the job could mark itself (e.g. the bundle can't be opened) is still a failure.
            'status'      => $result === JobRunner::LOCKED ? 'locked' : ($result === 'failed' ? 'failed' : $job->displayStatus()),
            'phase'       => $job->currentPhase(),
            'phase_index' => (int) ($s['phase_index'] ?? 0),
            'phases'      => $s['phases'] ?? [],
            'done'        => (int) ($s['done'] ?? 0),
            // Records in the current phase, when the phase reads a bundle file (null otherwise).
            'total'       => $last !== null && $last[0] === $job->currentPhase() ? $last[2] : null,
            'error'       => $error !== null ? mb_substr(strip_tags($error), 0, 500) : ($s['error'] ?? null),
            'counts'      => $s['report']['counts'] ?? [],
            'summary'     => \BisonDigital\Caravan\Import\Summary::lines($s['report']['counts'] ?? []),
        ]);
    }
}
