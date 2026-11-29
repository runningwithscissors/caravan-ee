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

        $this->setBody('run', [
            'job'       => $job,
            'context'   => $this->jobContext($job),
            'status'    => $job->displayStatus(),
            'phases'    => $job->state()['phases'] ?? [],
            'index'     => (int) ($job->state()['phase_index'] ?? 0),
            'sliceUrl'  => $this->link('slice/' . $job->id()),
            'reportUrl' => $this->link('report/' . $job->id()),
            'listUrl'   => $this->link(''),
            'strings'   => [
                'running'  => lang('caravan_running'),
                'paused'   => lang('caravan_status_paused'),
                'finished' => lang('caravan_finished'),
                'failed'   => lang('caravan_failed'),
                'locked'   => lang('caravan_locked_elsewhere'),
                'network'  => lang('caravan_network_error'),
            ],
        ]);

        return $this;
    }
}
