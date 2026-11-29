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

        // Contents: the report's ## sections, each given an id to link to (only when there are several).
        $toc = [];
        $html = preg_replace_callback('#<h2>(.*?)</h2>#s', function ($m) use (&$toc) {
            $id = 'cv-r-' . (count($toc) + 1);
            $toc[$id] = trim(strip_tags($m[1]));

            return '<h2 id="' . $id . '">' . $m[1] . '</h2>';
        }, $html);
        if (count($toc) < 4) {
            $toc = [];
        }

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
            'toc'   => $toc,
        ]);

        return $this;
    }
}
