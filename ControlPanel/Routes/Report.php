<?php

namespace BisonDigital\Caravan\ControlPanel\Routes;

use BisonDigital\Caravan\ControlPanel\Page;

/** The report of a finished job, with downloads. */
class Report extends Page
{
    protected $route_path = 'report';

    public function process($id = false)
    {
        $this->boot(lang('caravan_report'));
        $job = $this->job($id);
        $this->addBreadcrumb('report/' . $job->id(), lang('caravan_report'));

        $md = @file_get_contents($job->dir() . '/report.md');
        ee()->load->library('typography');
        $html = $md === false ? '' : ee()->typography->markdown($md);

        $files = [];
        foreach (['report.json', 'redirects.csv', 'redirects.nginx.conf', 'redirects.htaccess', 'plan.json', 'menus.json'] as $file) {
            if (is_file($job->dir() . '/' . $file)) {
                $files[$file] = $this->link('download/' . $job->id(), ['file' => $file]);
            }
        }

        $this->setBody('report', [
            'job'     => $job,
            'context' => $this->jobContext($job),
            'html'  => $html,
            'files' => $files,
        ]);

        return $this;
    }
}
