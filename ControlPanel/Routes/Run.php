<?php

namespace BisonDigital\Corral\ControlPanel\Routes;

use BisonDigital\Corral\ControlPanel\Page;

/**
 * The run screen: the browser drives the import in 10-second slices (Slice route) and
 * shows progress. Closing the tab simply stops the calls; the job is then `paused` and
 * can be resumed here or with corral:resume.
 */
class Run extends Page
{
    protected $route_path = 'run';

    public function process($id = false)
    {
        $this->boot(lang('corral_run_title'));
        $job = $this->job($id);
        $this->addBreadcrumb('run/' . $job->id(), lang('corral_run_title'));
        ee()->cp->load_package_js('corral');

        $this->setBody('run', [
            'job'       => $job,
            'status'    => $job->displayStatus(),
            'phases'    => $job->state()['phases'] ?? [],
            'index'     => (int) ($job->state()['phase_index'] ?? 0),
            'sliceUrl'  => $this->link('slice/' . $job->id()),
            'reportUrl' => $this->link('report/' . $job->id()),
            'listUrl'   => $this->link(''),
            'strings'   => [
                'running'  => lang('corral_running'),
                'paused'   => lang('corral_status_paused'),
                'finished' => lang('corral_finished'),
                'failed'   => lang('corral_failed'),
                'locked'   => lang('corral_locked_elsewhere'),
                'network'  => lang('corral_network_error'),
            ],
        ]);

        return $this;
    }
}
