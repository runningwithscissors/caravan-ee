<?php

namespace BisonDigital\Caravan\ControlPanel\Routes;

use BisonDigital\Caravan\ControlPanel\Page;
use BisonDigital\Caravan\Import\ImportJob;

/** Imports: every job, newest first, with its status and next action. */
class Index extends Page
{
    protected $route_path = 'index';

    public function process($id = false)
    {
        $this->boot(lang('caravan_nav_imports'));

        $table = ee('CP/Table', ['sortable' => false, 'autosort' => false]);
        $table->setColumns(['caravan_col_started', 'caravan_col_by', 'caravan_col_source', 'caravan_col_status', 'caravan_col_phase', 'caravan_col_actions' => ['encode' => false]]);
        $table->setNoResultsText('caravan_no_imports', 'caravan_nav_new', $this->link('start'));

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
                $actions[] = '<a class="button button--small button--default" href="' . $this->link('plan/' . $job->id()) . '">' . lang('caravan_review_plan') . '</a>';
            }
            if (in_array($status, ['planned', 'paused', 'failed'], true)) {
                $actions[] = '<a class="button button--small button--primary" href="' . $this->link('run/' . $job->id()) . '">' . lang($status === 'planned' ? 'caravan_run' : 'caravan_resume') . '</a>';
            }
            if ($status === 'running') {
                $actions[] = '<a class="button button--small button--default" href="' . $this->link('run/' . $job->id()) . '">' . lang('caravan_watch') . '</a>';
            }
            if ($status === 'finished') {
                $actions[] = '<a class="button button--small button--default" href="' . $this->link('report/' . $job->id()) . '">' . lang('caravan_report') . '</a>';
            }
            $s = $job->state();
            $rows[] = [
                ee()->localize->human_time((int) $row['created_at']),
                $by ? $members[$by] : lang('caravan_cli'),
                $row['source_site'],
                lang('caravan_status_' . $status),
                $status === 'finished' ? '—' : $job->currentPhase() . (! empty($s['done']) ? ' (' . (int) $s['done'] . ')' : ''),
                implode(' ', $actions),
            ];
        }
        $table->setData($rows);

        $this->setBody('index', [
            'table'  => $table->viewData(ee('CP/URL')->make('addons/settings/caravan/')),
            'newUrl' => $this->link('start'),
        ]);

        return $this;
    }
}
