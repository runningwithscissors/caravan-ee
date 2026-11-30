<?php

namespace BisonDigital\Caravan\ControlPanel\Routes;

use BisonDigital\Caravan\ControlPanel\Page;

/**
 * The run screen: the browser drives the import in 10-second slices (Slice route) and
 * shows progress. Closing the tab simply stops the calls; the job is then `paused` and
 * can be resumed here or with caravan:resume.
 */
class Run extends Page
{
    protected $route_path = 'run';

    public function process($id = false)
    {
        $this->boot(lang('caravan_run_title'));
        $job = $this->job($id);
        $this->addBreadcrumb('run/' . $job->id(), lang('caravan_run_title'));
        ee()->cp->load_package_js('caravan');

        $phases = $job->state()['phases'] ?? [];
        $badges = [];
        foreach (Page::BADGES as $status => [$tone, $icon]) {
            $badges[$status] = [$tone, $icon, lang('caravan_status_' . $status)];
        }
        $this->setBody('run', [
            'job'       => $job,
            'labels'    => array_map([\BisonDigital\Caravan\Import\Summary::class, 'phaseLabel'], $phases),
            'summary'   => \BisonDigital\Caravan\Import\Summary::lines($job->state()['report']['counts'] ?? []),
            'error'     => (string) ($job->state()['error'] ?? ''),
            'context'   => $this->jobContext($job),
            'status'    => $job->displayStatus(),
            'phases'    => $phases,
            'weights'   => \BisonDigital\Caravan\Import\ImportJob::weights($phases, (array) ($job->state()['counts'] ?? [])),
            'index'     => (int) ($job->state()['phase_index'] ?? 0),
            'sliceUrl'  => $this->link('slice/' . $job->id()),
            'reportUrl' => $this->link('report/' . $job->id()),
            'listUrl'   => $this->link(''),
            'strings'   => [
                'running'  => lang('caravan_running'),
                'paused'   => lang('caravan_status_paused'),
                'finished' => lang('caravan_finished'),
                'failed'   => lang('caravan_status_failed'),
                'resume'   => lang('caravan_resume'),
                'failed_in' => lang('caravan_failed_in'),
                'of'       => lang('caravan_of'),
                'st_done'  => lang('caravan_phase_done'),
                'st_current' => lang('caravan_phase_current'),
                'st_pending' => lang('caravan_phase_pending'),
                'st_failed' => lang('caravan_phase_failed'),
                'badges'   => $badges,
                'locked'   => lang('caravan_locked_elsewhere'),
                'network'  => lang('caravan_network_error'),
            ],
        ]);

        return $this;
    }
}
