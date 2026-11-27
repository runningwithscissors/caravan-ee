<?php

namespace BisonDigital\Corral\ControlPanel\Routes;

use BisonDigital\Corral\ControlPanel\Page;
use BisonDigital\Corral\Import\ImportJob;

/** Imports: every job, newest first, with its status and next action. */
class Index extends Page
{
    protected $route_path = 'index';

    public function process($id = false)
    {
        $this->boot(lang('corral_nav_imports'));

        $table = ee('CP/Table', ['sortable' => false, 'autosort' => false]);
        $table->setColumns(['corral_col_started', 'corral_col_by', 'corral_col_source', 'corral_col_status', 'corral_col_phase', 'corral_col_actions' => ['encode' => false]]);
        $table->setNoResultsText('corral_no_imports', 'corral_nav_new', $this->link('start'));

        $members = [];
        $rows = [];
        foreach (ImportJob::all() as $row) {
            $job = ImportJob::load($row['job_id']);
            if (! $job) {
                continue;
            }
            $by = $job->startedBy();
            if ($by && ! isset($members[$by])) {
                $members[$by] = (string) (ee('Model')->get('Member', $by)->fields('screen_name')->first()->screen_name ?? '#' . $by);
            }
            $status = $job->displayStatus();
            $actions = [];
            if ($status === 'planned') {
                $actions[] = '<a class="button button--small button--default" href="' . $this->link('plan/' . $job->id()) . '">' . lang('corral_review_plan') . '</a>';
            }
            if (in_array($status, ['planned', 'paused', 'failed'], true)) {
                $actions[] = '<a class="button button--small button--primary" href="' . $this->link('run/' . $job->id()) . '">' . lang($status === 'planned' ? 'corral_run' : 'corral_resume') . '</a>';
            }
            if ($status === 'running') {
                $actions[] = '<a class="button button--small button--default" href="' . $this->link('run/' . $job->id()) . '">' . lang('corral_watch') . '</a>';
            }
            if ($status === 'finished') {
                $actions[] = '<a class="button button--small button--default" href="' . $this->link('report/' . $job->id()) . '">' . lang('corral_report') . '</a>';
            }
            $s = $job->state();
            $rows[] = [
                ee()->localize->human_time((int) $row['created_at']),
                $by ? $members[$by] : lang('corral_cli'),
                $row['source_site'],
                lang('corral_status_' . $status),
                $status === 'finished' ? '—' : $job->currentPhase() . (! empty($s['done']) ? ' (' . (int) $s['done'] . ')' : ''),
                implode(' ', $actions),
            ];
        }
        $table->setData($rows);

        $this->setBody('index', [
            'table'  => $table->viewData(ee('CP/URL')->make('addons/settings/corral/')),
            'newUrl' => $this->link('start'),
        ]);

        return $this;
    }
}
